<?php
/*
 * CulturaETS — RUNTS official dataset downloader (ARCHITECTURE.md §7).
 * Downloads only from the official RUNTS source; records source URL, publication date,
 * retrieved_at and a SHA-256 checksum. On download failure the previous current dataset is
 * preserved (never wiped, no invented data). No hosted/fake API.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtStorage.php');

class CtRuntsDownloader
{
    /** Official RUNTS host (REFERENCE_SOURCES.md). */
    const OFFICIAL_HOST = 'servizi.lavoro.gov.it';

    /**
     * Fetch the official RUNTS dataset. Official host only.
     *
     * @param  string        $url            Official dataset URL
     * @param  string|null   $publicationDate 'Y-m-d' (parsed from the official page in real flow)
     * @param  callable|null $transport       transport(string $url): array{status:int,body:?string}
     * @return array{ok:bool,error:?string,dataset_id:int,checksum:?string,duplicate:bool}
     */
    public static function fetch($url, $publicationDate = null, $transport = null)
    {
        if (!self::isOfficial($url)) {
            return self::err('not_official');
        }

        $resp = self::download($url, $transport);
        if (empty($resp['status']) || (int) $resp['status'] !== 200 || !isset($resp['body']) || $resp['body'] === '') {
            // Failure: keep the previous current dataset untouched.
            return self::err('download_failed');
        }

        $body = $resp['body'];
        $checksum = hash('sha256', $body);

        // Identical to the current dataset: no new version, current preserved.
        $cur = self::current();
        if ($cur && $cur['checksum'] === $checksum) {
            return array('ok' => true, 'error' => null, 'dataset_id' => (int) $cur['id'], 'checksum' => $checksum, 'duplicate' => true);
        }

        // Store the raw file (non-web storage).
        $dir = CtStorage::root() . '/runts';
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $path = $dir . '/' . $checksum . '.dataset';
        if (@file_put_contents($path, $body) === false) {
            return self::err('store_failed');
        }

        $db = CtDb::conn();
        mysqli_begin_transaction($db);
        try {
            mysqli_query($db, "UPDATE ct_runts_datasets SET status='superseded' WHERE status='current'");
            $pd = $publicationDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $publicationDate) ? $publicationDate : null;
            $stmt = mysqli_prepare($db, "INSERT INTO `ct_runts_datasets` (`source_url`,`publication_date`,`retrieved_at`,`checksum`,`stored_path`,`status`,`created_at`) VALUES (?,?,NOW(),?,?, 'current', NOW())");
            mysqli_stmt_bind_param($stmt, 'ssss', $url, $pd, $checksum, $path);
            mysqli_stmt_execute($stmt);
            $id = (int) mysqli_insert_id($db);
            mysqli_commit($db);
            return array('ok' => true, 'error' => null, 'dataset_id' => $id, 'checksum' => $checksum, 'duplicate' => false);
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return self::err('db_failed');
        }
    }

    /**
     * Current RUNTS dataset (metadata), or null.
     *
     * @return array|null
     */
    public static function current()
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT id, source_url, publication_date, retrieved_at, checksum, stored_path, status FROM ct_runts_datasets WHERE status='current' ORDER BY id DESC LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * All datasets (history), newest first.
     *
     * @return array<int,array>
     */
    public static function datasets()
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT id, checksum, publication_date, status, created_at FROM ct_runts_datasets ORDER BY id DESC");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @param  string $url
     * @return bool
     */
    public static function isOfficial($url)
    {
        $host = parse_url((string) $url, PHP_URL_HOST);
        if (!$host) {
            return false;
        }
        $host = strtolower($host);
        return $host === self::OFFICIAL_HOST || substr($host, -(strlen(self::OFFICIAL_HOST) + 1)) === '.' . self::OFFICIAL_HOST;
    }

    /**
     * @param  string        $url
     * @param  callable|null $transport
     * @return array
     */
    private static function download($url, $transport)
    {
        if (is_callable($transport)) {
            return call_user_func($transport, $url);
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 120);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false) {
            return array('status' => 0, 'body' => null);
        }
        return array('status' => $status, 'body' => $body);
    }

    /**
     * @param  string $code
     * @return array
     */
    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'dataset_id' => 0, 'checksum' => null, 'duplicate' => false);
    }
}
