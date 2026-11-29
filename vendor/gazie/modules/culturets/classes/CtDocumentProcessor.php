<?php
/*
 * CulturaETS — document processing job. Runs text-layer extraction first; OCR is invoked
 * ONLY when the deterministic rule says a document needs it (digital PDFs bypass OCR).
 * Status progression: processing -> (text_extracted -> ready) | (ocr -> ready|failed).
 * Failures are retryable up to a limit. Results are stored tenant/document/version scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtTextExtraction.php');
require_once(__DIR__ . '/CtOcrProvider.php');

class CtDocumentProcessor
{
    const MAX_OCR_ATTEMPTS = 3;

    /**
     * Process a document version end to end.
     *
     * @param  int                        $orgId
     * @param  int                        $versionId
     * @param  CtOcrProviderInterface|null $ocr Injected OCR provider (defaults to local service)
     * @return array{ok:bool,error:?string,status:string,ocr_used:bool,attempts:int}
     */
    public static function process($orgId, $versionId, $ocr = null)
    {
        $orgId = (int) $orgId;
        $versionId = (int) $versionId;
        $ver = self::version($orgId, $versionId);
        if (!$ver) {
            return self::res(false, 'not_found', 'failed', false, 0);
        }

        self::setStatus($versionId, 'processing');

        // 1) Text-layer extraction (deterministic OCR decision).
        $ext = CtTextExtraction::process($orgId, $versionId);
        if (!$ext['needs_ocr']) {
            self::setStatus($versionId, 'ready');
            return self::res(true, null, 'ready', false, (int) $ver['ocr_attempts']);
        }

        // 2) OCR fallback (only when needed).
        return self::runOcr($orgId, $versionId, $ocr);
    }

    /**
     * Retry OCR for a version previously left in 'failed' (up to MAX_OCR_ATTEMPTS).
     *
     * @param  int                         $orgId
     * @param  int                         $versionId
     * @param  CtOcrProviderInterface|null $ocr
     * @return array
     */
    public static function retry($orgId, $versionId, $ocr = null)
    {
        $ver = self::version((int) $orgId, (int) $versionId);
        if (!$ver) {
            return self::res(false, 'not_found', 'failed', false, 0);
        }
        if ($ver['processing_status'] !== 'failed') {
            return self::res(false, 'not_failed', $ver['processing_status'], false, (int) $ver['ocr_attempts']);
        }
        if ((int) $ver['ocr_attempts'] >= self::MAX_OCR_ATTEMPTS) {
            return self::res(false, 'max_attempts', 'failed', false, (int) $ver['ocr_attempts']);
        }
        return self::runOcr((int) $orgId, (int) $versionId, $ocr);
    }

    /**
     * Run the OCR step: call the provider, store per-page OCR text, update status/attempts.
     *
     * @param  int                         $orgId
     * @param  int                         $versionId
     * @param  CtOcrProviderInterface|null $ocr
     * @return array
     */
    private static function runOcr($orgId, $versionId, $ocr)
    {
        $ver = self::version($orgId, $versionId);
        self::setStatus($versionId, 'ocr');
        self::bumpAttempts($versionId);
        $attempts = (int) $ver['ocr_attempts'] + 1;

        if ($ocr === null) {
            $ocr = new CtLocalOcrProvider();
        }
        $bytes = @file_get_contents($ver['stored_path']);
        if ($bytes === false) {
            self::setStatus($versionId, 'failed');
            return self::res(false, 'no_file', 'failed', false, $attempts);
        }

        $r = $ocr->ocrImage($bytes);
        if (empty($r['ok'])) {
            self::setStatus($versionId, 'failed');
            return self::res(false, isset($r['error']) ? $r['error'] : 'ocr_failed', 'failed', false, $attempts);
        }

        self::storeOcrPages($orgId, $versionId, isset($r['pages']) ? $r['pages'] : array());
        self::setStatus($versionId, 'ready');
        return self::res(true, null, 'ready', true, $attempts);
    }

    /**
     * Replace the version's page text with OCR output (tenant/version scoped).
     *
     * @param  int   $orgId
     * @param  int   $versionId
     * @param  array $pages
     * @return void
     */
    private static function storeOcrPages($orgId, $versionId, array $pages)
    {
        $db = CtDb::conn();
        mysqli_query($db, "DELETE FROM ct_document_text WHERE version_id = " . (int) $versionId);
        $n = 0;
        $total = 0;
        foreach ($pages as $p) {
            $n++;
            $text = isset($p['text']) ? (string) $p['text'] : '';
            $cc = strlen($text);
            $total += $cc;
            $ins = mysqli_prepare($db, "INSERT INTO `ct_document_text` (`org_id`,`version_id`,`page_no`,`char_count`,`text`,`created_at`) VALUES (?,?,?,?,?,NOW())");
            $pageNo = isset($p['page']) ? (int) $p['page'] : $n;
            mysqli_stmt_bind_param($ins, 'iiiis', $orgId, $versionId, $pageNo, $cc, $text);
            mysqli_stmt_execute($ins);
        }
        $upd = mysqli_prepare($db, "UPDATE `ct_document_versions` SET text_chars = ? WHERE id = ?");
        mysqli_stmt_bind_param($upd, 'ii', $total, $versionId);
        mysqli_stmt_execute($upd);
    }

    /**
     * @param  int $orgId
     * @param  int $versionId
     * @return array|null
     */
    private static function version($orgId, $versionId)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT id, org_id, stored_path, processing_status, ocr_attempts FROM `ct_document_versions` WHERE id = ? AND org_id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $versionId, $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @param  int    $versionId
     * @param  string $status
     * @return void
     */
    private static function setStatus($versionId, $status)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "UPDATE `ct_document_versions` SET processing_status = ? WHERE id = ?");
        $versionId = (int) $versionId;
        mysqli_stmt_bind_param($stmt, 'si', $status, $versionId);
        mysqli_stmt_execute($stmt);
    }

    /**
     * @param  int $versionId
     * @return void
     */
    private static function bumpAttempts($versionId)
    {
        $db = CtDb::conn();
        mysqli_query($db, "UPDATE ct_document_versions SET ocr_attempts = ocr_attempts + 1 WHERE id = " . (int) $versionId);
    }

    /**
     * @return array
     */
    private static function res($ok, $error, $status, $ocrUsed, $attempts)
    {
        return array('ok' => (bool) $ok, 'error' => $error, 'status' => $status, 'ocr_used' => (bool) $ocrUsed, 'attempts' => (int) $attempts);
    }
}
