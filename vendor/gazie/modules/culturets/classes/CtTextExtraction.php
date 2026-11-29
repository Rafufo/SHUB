<?php
/*
 * CulturaETS — PDF text-layer extraction + deterministic OCR-needed decision.
 * Extracts text from PDF content streams (inflating FlateDecode streams via zlib), per page,
 * with no external binary. A digital PDF with a text layer extracts text and needs no OCR;
 * an image-only / empty-text PDF yields (almost) no text and is flagged needs_ocr.
 * The quality rule is a pure, deterministic function of the extracted character count.
 */
require_once(__DIR__ . '/CtDb.php');

class CtTextExtraction
{
    /** Minimum extracted characters for a document to be considered "has text layer". */
    const MIN_CHARS = 16;

    /**
     * Process a document version: extract text, store per-page, set the OCR-needed flag.
     *
     * @param  int $orgId
     * @param  int $versionId
     * @return array{ok:bool,error:?string,pages:int,total_chars:int,needs_ocr:bool}
     */
    public static function process($orgId, $versionId)
    {
        $orgId = (int) $orgId;
        $versionId = (int) $versionId;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT stored_path FROM `ct_document_versions` WHERE id = ? AND org_id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $versionId, $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row || !is_file($row['stored_path'])) {
            return array('ok' => false, 'error' => 'not_found', 'pages' => 0, 'total_chars' => 0, 'needs_ocr' => true);
        }

        $result = self::extractPdf($row['stored_path']);

        // Store per-page text (idempotent: clear previous extraction for this version).
        mysqli_query($db, "DELETE FROM ct_document_text WHERE version_id = " . $versionId);
        $pageNo = 0;
        foreach ($result['pages'] as $text) {
            $pageNo++;
            $cc = strlen($text);
            $ins = mysqli_prepare($db, "INSERT INTO `ct_document_text` (`org_id`,`version_id`,`page_no`,`char_count`,`text`,`created_at`) VALUES (?,?,?,?,?,NOW())");
            mysqli_stmt_bind_param($ins, 'iiiis', $orgId, $versionId, $pageNo, $cc, $text);
            mysqli_stmt_execute($ins);
        }

        $needsOcr = $result['needs_ocr'] ? 1 : 0;
        $status = $result['needs_ocr'] ? 'needs_ocr' : 'text_extracted';
        $upd = mysqli_prepare($db, "UPDATE `ct_document_versions` SET needs_ocr = ?, text_chars = ?, processing_status = ? WHERE id = ?");
        mysqli_stmt_bind_param($upd, 'iisi', $needsOcr, $result['total_chars'], $status, $versionId);
        mysqli_stmt_execute($upd);

        return array('ok' => true, 'error' => null, 'pages' => $pageNo, 'total_chars' => $result['total_chars'], 'needs_ocr' => (bool) $result['needs_ocr']);
    }

    /**
     * Extract per-page text from a PDF file. Pure function (no side effects).
     *
     * @param  string $path
     * @return array{pages:string[],total_chars:int,needs_ocr:bool}
     */
    public static function extractPdf($path)
    {
        $raw = (string) file_get_contents($path);
        $pages = array();

        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $m)) {
            foreach ($m[1] as $stream) {
                $content = self::maybeInflate($stream);
                $pages[] = self::extractTextFromContent($content);
            }
        }

        $total = 0;
        foreach ($pages as $t) {
            $total += strlen($t);
        }

        return array(
            'pages' => $pages,
            'total_chars' => $total,
            'needs_ocr' => self::needsOcr($total),
        );
    }

    /**
     * Deterministic quality rule: too little extracted text => OCR needed.
     *
     * @param  int $totalChars
     * @return bool
     */
    public static function needsOcr($totalChars)
    {
        return (int) $totalChars < self::MIN_CHARS;
    }

    /**
     * Inflate a FlateDecode stream if compressed; otherwise return it unchanged.
     *
     * @param  string $stream
     * @return string
     */
    private static function maybeInflate($stream)
    {
        $try = @gzuncompress($stream);
        if ($try !== false) {
            return $try;
        }
        $try = @gzinflate($stream);
        if ($try !== false) {
            return $try;
        }
        return $stream;
    }

    /**
     * Extract visible text from a PDF content stream: parenthesized literals inside BT..ET,
     * used by Tj/TJ text-show operators.
     *
     * @param  string $content
     * @return string
     */
    private static function extractTextFromContent($content)
    {
        $out = array();
        if (preg_match_all('/BT(.*?)ET/s', $content, $blocks)) {
            foreach ($blocks[1] as $block) {
                if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)/s', $block, $lits)) {
                    foreach ($lits[0] as $lit) {
                        $out[] = self::unescapePdfString(substr($lit, 1, -1));
                    }
                }
            }
        }
        return trim(implode(' ', $out));
    }

    /**
     * Unescape a PDF literal string.
     *
     * @param  string $s
     * @return string
     */
    private static function unescapePdfString($s)
    {
        $repl = array('\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\(' => '(', '\\)' => ')', '\\\\' => '\\');
        return strtr($s, $repl);
    }
}
