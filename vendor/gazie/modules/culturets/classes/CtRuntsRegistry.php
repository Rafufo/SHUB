<?php
/*
 * CulturaETS — RUNTS local registry (ARCHITECTURE.md §7, AI_OCR_RUNTS.md).
 * Parses the official RUNTS dataset (xlsx or CSV), validates the required columns,
 * imports rows into a staging table and atomically promotes staging -> current registry
 * (indexed by codice fiscale). On bad format / missing required columns the job fails
 * explicitly and the previous current registry is preserved (no invented data).
 * No Registro Imprese scraping; input is only the official dataset already downloaded.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtRuntsDownloader.php');

class CtRuntsRegistry
{
    /** Required logical columns (must be present in the dataset header). */
    private static $required = array('codice_fiscale', 'denominazione');

    /** Header aliases (normalized) -> logical column. */
    private static $aliases = array(
        'codice_fiscale' => 'codice_fiscale',
        'codicefiscale' => 'codice_fiscale',
        'codice fiscale' => 'codice_fiscale',
        'cf' => 'codice_fiscale',
        'denominazione' => 'denominazione',
        'denominazione ente' => 'denominazione',
        'denom' => 'denominazione',
        'sezione' => 'sezione',
        'numero_repertorio' => 'numero_repertorio',
        'numero repertorio' => 'numero_repertorio',
        'repertorio' => 'numero_repertorio',
        'n repertorio' => 'numero_repertorio',
        'data_iscrizione' => 'data_iscrizione',
        'data iscrizione' => 'data_iscrizione',
        'iscrizione' => 'data_iscrizione',
    );

    /**
     * Parse + validate + stage + atomically promote a dataset file into the current registry.
     *
     * @param  string      $path     absolute path to the dataset file (xlsx or CSV)
     * @param  string|null $checksum dataset checksum (metadata; defaults to the file sha256)
     * @return array{ok:bool,error:?string,rows:int}
     */
    public static function import($path, $checksum = null)
    {
        if (!is_file($path)) {
            return self::err('dataset_missing');
        }
        $rows = self::parse($path);
        if ($rows === null) {
            return self::err('bad_format'); // unreadable/unsupported container
        }
        if (empty($rows)) {
            return self::err('empty_dataset');
        }
        $header = self::mapHeader($rows[0]);
        if ($header === null) {
            return self::err('bad_schema'); // required columns missing
        }
        if ($checksum === null) {
            $checksum = hash_file('sha256', $path);
        }

        $records = array();
        $n = count($rows);
        for ($i = 1; $i < $n; $i++) {
            $r = $rows[$i];
            $cf = self::normCf(self::col($r, $header, 'codice_fiscale'));
            if ($cf === '') {
                continue; // skip rows without a CF (nothing to index)
            }
            $records[] = array(
                'codice_fiscale' => $cf,
                'denominazione' => self::col($r, $header, 'denominazione'),
                'sezione' => self::col($r, $header, 'sezione'),
                'numero_repertorio' => self::col($r, $header, 'numero_repertorio'),
                'data_iscrizione' => self::col($r, $header, 'data_iscrizione'),
            );
        }
        if (empty($records)) {
            return self::err('no_valid_rows');
        }

        return self::promote($records, $checksum);
    }

    /**
     * Convenience: import the current downloaded dataset (from CtRuntsDownloader).
     *
     * @return array{ok:bool,error:?string,rows:int}
     */
    public static function importCurrentDataset()
    {
        $cur = CtRuntsDownloader::current();
        if (!$cur || empty($cur['stored_path'])) {
            return self::err('no_current_dataset');
        }
        return self::import($cur['stored_path'], isset($cur['checksum']) ? $cur['checksum'] : null);
    }

    /**
     * Stage records then atomically replace the current registry with staging content.
     * The previous registry is untouched unless the whole promotion commits.
     *
     * @param  array<int,array> $records
     * @param  string           $checksum
     * @return array{ok:bool,error:?string,rows:int}
     */
    private static function promote(array $records, $checksum)
    {
        $db = CtDb::conn();
        mysqli_begin_transaction($db);
        try {
            mysqli_query($db, "DELETE FROM ct_runts_staging");
            $ins = mysqli_prepare($db, "INSERT INTO `ct_runts_staging` (`codice_fiscale`,`denominazione`,`sezione`,`numero_repertorio`,`data_iscrizione`,`dataset_checksum`) VALUES (?,?,?,?,?,?)");
            foreach ($records as $rec) {
                mysqli_stmt_bind_param(
                    $ins,
                    'ssssss',
                    $rec['codice_fiscale'],
                    $rec['denominazione'],
                    $rec['sezione'],
                    $rec['numero_repertorio'],
                    $rec['data_iscrizione'],
                    $checksum
                );
                if (!mysqli_stmt_execute($ins)) {
                    throw new \RuntimeException('staging_insert_failed');
                }
            }
            // Atomic promotion: replace current registry with staged content.
            mysqli_query($db, "DELETE FROM ct_runts_registry");
            if (!mysqli_query($db, "INSERT INTO `ct_runts_registry` (`codice_fiscale`,`denominazione`,`sezione`,`numero_repertorio`,`data_iscrizione`,`dataset_checksum`,`imported_at`) SELECT `codice_fiscale`,`denominazione`,`sezione`,`numero_repertorio`,`data_iscrizione`,`dataset_checksum`, NOW() FROM `ct_runts_staging`")) {
                throw new \RuntimeException('promote_failed');
            }
            mysqli_query($db, "DELETE FROM ct_runts_staging");
            mysqli_commit($db);
            return array('ok' => true, 'error' => null, 'rows' => count($records));
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return self::err('promote_failed');
        }
    }

    /**
     * Lookup enti in the current registry by codice fiscale.
     *
     * @param  string $cf
     * @return array<int,array>
     */
    public static function lookup($cf)
    {
        $cf = self::normCf($cf);
        if ($cf === '') {
            return array();
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT codice_fiscale, denominazione, sezione, numero_repertorio, data_iscrizione, dataset_checksum FROM `ct_runts_registry` WHERE codice_fiscale = ? ORDER BY id");
        mysqli_stmt_bind_param($stmt, 's', $cf);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return int number of rows in the current registry
     */
    public static function count()
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT COUNT(*) FROM ct_runts_registry");
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }

    // --- parsing ---------------------------------------------------------

    /**
     * Parse a dataset file into a matrix of rows (each an array of string cells).
     * Detects xlsx (zip container) vs CSV. Returns null if the container is unreadable.
     *
     * @param  string $path
     * @return array<int,array<int,string>>|null
     */
    private static function parse($path)
    {
        if (self::isXlsx($path)) {
            return self::parseXlsx($path);
        }
        return self::parseCsv($path);
    }

    /**
     * @param  string $path
     * @return bool
     */
    private static function isXlsx($path)
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return false;
        }
        $sig = fread($fh, 2);
        fclose($fh);
        return $sig === 'PK'; // ZIP local file header magic
    }

    /**
     * Parse a minimal xlsx (first worksheet), supporting inline strings and sharedStrings.
     *
     * @param  string $path
     * @return array<int,array<int,string>>|null
     */
    private static function parseXlsx($path)
    {
        if (!class_exists('ZipArchive')) {
            return null;
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        if ($sheetXml === false) {
            // fall back to the first worksheet referenced in the archive
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (strpos($name, 'xl/worksheets/') === 0 && substr($name, -4) === '.xml') {
                    $sheetXml = $zip->getFromName($name);
                    break;
                }
            }
        }
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        if ($sheetXml === false || $sheetXml === null) {
            return null;
        }
        $shared = ($sharedXml !== false && $sharedXml !== null) ? self::sharedStrings($sharedXml) : array();
        return self::sheetRows($sheetXml, $shared);
    }

    /**
     * @param  string $xml
     * @return array<int,string>
     */
    private static function sharedStrings($xml)
    {
        $out = array();
        $doc = new DOMDocument();
        if (!@$doc->loadXML($xml)) {
            return $out;
        }
        foreach ($doc->getElementsByTagName('si') as $si) {
            // concatenate all <t> descendants (handles rich-text runs)
            $text = '';
            foreach ($si->getElementsByTagName('t') as $t) {
                $text .= $t->textContent;
            }
            $out[] = $text;
        }
        return $out;
    }

    /**
     * @param  string           $xml
     * @param  array<int,string> $shared
     * @return array<int,array<int,string>>|null
     */
    private static function sheetRows($xml, array $shared)
    {
        $doc = new DOMDocument();
        if (!@$doc->loadXML($xml)) {
            return null;
        }
        $rows = array();
        foreach ($doc->getElementsByTagName('row') as $row) {
            $cells = array();
            $maxIdx = -1;
            foreach ($row->getElementsByTagName('c') as $c) {
                $idx = self::colIndex($c->getAttribute('r'));
                $type = $c->getAttribute('t');
                $val = '';
                if ($type === 'inlineStr') {
                    foreach ($c->getElementsByTagName('t') as $t) {
                        $val .= $t->textContent;
                    }
                } else {
                    $vNodes = $c->getElementsByTagName('v');
                    if ($vNodes->length > 0) {
                        $raw = $vNodes->item(0)->textContent;
                        $val = ($type === 's') ? (isset($shared[(int) $raw]) ? $shared[(int) $raw] : '') : $raw;
                    }
                }
                if ($idx < 0) {
                    $idx = $maxIdx + 1;
                }
                $cells[$idx] = $val;
                if ($idx > $maxIdx) {
                    $maxIdx = $idx;
                }
            }
            // densify (fill gaps with '')
            $dense = array();
            for ($i = 0; $i <= $maxIdx; $i++) {
                $dense[] = isset($cells[$i]) ? $cells[$i] : '';
            }
            $rows[] = $dense;
        }
        return $rows;
    }

    /**
     * Column letters from an A1 cell ref -> zero-based index. Empty ref -> -1.
     *
     * @param  string $ref
     * @return int
     */
    private static function colIndex($ref)
    {
        if (!preg_match('/^([A-Za-z]+)/', (string) $ref, $m)) {
            return -1;
        }
        $letters = strtoupper($m[1]);
        $n = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $n = $n * 26 + (ord($letters[$i]) - 64);
        }
        return $n - 1;
    }

    /**
     * @param  string $path
     * @return array<int,array<int,string>>|null
     */
    private static function parseCsv($path)
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return null;
        }
        $rows = array();
        // Sniff delimiter from the first non-empty line.
        $first = '';
        while (($line = fgets($fh)) !== false) {
            if (trim($line) !== '') {
                $first = $line;
                break;
            }
        }
        $delim = (substr_count($first, ';') >= substr_count($first, ',')) ? ';' : ',';
        rewind($fh);
        while (($cells = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            if ($cells === array(null) || (count($cells) === 1 && trim((string) $cells[0]) === '')) {
                continue; // blank line
            }
            $rows[] = array_map(static function ($c) {
                return $c === null ? '' : (string) $c;
            }, $cells);
        }
        fclose($fh);
        return $rows;
    }

    // --- header / cells --------------------------------------------------

    /**
     * Map header cells to logical columns. Returns [logical => index] or null if a
     * required column is missing.
     *
     * @param  array<int,string> $headerRow
     * @return array<string,int>|null
     */
    private static function mapHeader(array $headerRow)
    {
        $map = array();
        foreach ($headerRow as $i => $cell) {
            $key = self::normHeader($cell);
            if ($key !== '' && isset(self::$aliases[$key]) && !isset($map[self::$aliases[$key]])) {
                $map[self::$aliases[$key]] = $i;
            }
        }
        foreach (self::$required as $req) {
            if (!isset($map[$req])) {
                return null;
            }
        }
        return $map;
    }

    /**
     * @param  array<int,string>   $row
     * @param  array<string,int>   $header
     * @param  string              $logical
     * @return string|null
     */
    private static function col(array $row, array $header, $logical)
    {
        if (!isset($header[$logical])) {
            return null;
        }
        $i = $header[$logical];
        if (!isset($row[$i])) {
            return null;
        }
        $v = trim((string) $row[$i]);
        return $v === '' ? null : $v;
    }

    /**
     * @param  string $s
     * @return string
     */
    private static function normHeader($s)
    {
        $s = strtolower(trim((string) $s));
        $s = str_replace(array('_', '-', '.'), ' ', $s);
        $s = preg_replace('/\s+/', ' ', $s);
        return trim($s);
    }

    /**
     * @param  string|null $cf
     * @return string
     */
    private static function normCf($cf)
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $cf));
    }

    /**
     * @param  string $code
     * @return array
     */
    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'rows' => 0);
    }
}
