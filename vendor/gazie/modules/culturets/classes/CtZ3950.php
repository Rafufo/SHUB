<?php
/*
 * CulturaETS — Z39.50 client adapter / SBN search (LIBRARY_SPEC.md).
 * Searches an external bibliographic service (e.g. SBN) by ISBN/title/author through an injectable
 * transport (real Z39.50 needs a configured server + the yaz extension). Timeouts and errors are
 * surfaced explicitly; the raw response is retained; NO fake/placeholder records are ever produced
 * when a search fails. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtZ3950
{
    const QUERY_TYPES = array('ISBN', 'TITLE', 'AUTHOR');
    const DEFAULT_TIMEOUT = 10;

    /**
     * Perform a search. The transport is transport(string $type, string $value, int $timeout): array
     * returning ['status'=>'ok'|'timeout'|'error', 'records'=>array, 'raw'=>string].
     *
     * @param  int           $orgId
     * @param  string        $type
     * @param  string        $value
     * @param  callable|null $transport
     * @param  array         $opts  endpoint, timeout
     * @return array{ok:bool,error:?string,status:string,records:array,raw:?string,search_id:int}
     */
    public static function search($orgId, $type, $value, $transport = null, array $opts = array())
    {
        $orgId = (int) $orgId;
        $type = strtoupper((string) $type);
        if (!in_array($type, self::QUERY_TYPES, true)) {
            return self::fail($orgId, $type, (string) $value, $opts, 'invalid_query_type');
        }
        $value = trim((string) $value);
        if ($value === '') {
            return self::fail($orgId, $type, $value, $opts, 'empty_query');
        }
        if (!is_callable($transport)) {
            // No configured Z39.50 transport: report explicitly, never fabricate results.
            return self::fail($orgId, $type, $value, $opts, 'no_transport');
        }
        $timeout = isset($opts['timeout']) ? (int) $opts['timeout'] : self::DEFAULT_TIMEOUT;
        $resp = call_user_func($transport, $type, $value, $timeout);
        $status = is_array($resp) && isset($resp['status']) ? (string) $resp['status'] : 'error';
        $raw = is_array($resp) && isset($resp['raw']) ? (string) $resp['raw'] : null;

        if ($status !== 'ok') {
            // timeout / error: retain the attempt + raw (if any), NO records fabricated.
            $err = in_array($status, array('timeout', 'error'), true) ? $status : 'error';
            $id = self::store($orgId, $type, $value, $opts, $err, 0, $raw, $err);
            return array('ok' => false, 'error' => $err, 'status' => $err, 'records' => array(), 'raw' => $raw, 'search_id' => $id);
        }

        $records = (is_array($resp) && isset($resp['records']) && is_array($resp['records'])) ? array_values($resp['records']) : array();
        $id = self::store($orgId, $type, $value, $opts, 'ok', count($records), $raw, null);
        return array('ok' => true, 'error' => null, 'status' => 'ok', 'records' => $records, 'raw' => $raw, 'search_id' => $id);
    }

    /**
     * Retrieve the retained raw response of a stored search.
     *
     * @return array|null
     */
    public static function getSearch($orgId, $searchId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $searchId = (int) $searchId;
        $stmt = mysqli_prepare($db, "SELECT id, query_type, query_value, status, result_count, raw_response, error FROM ct_z3950_searches WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $searchId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    // ---- helpers ------------------------------------------------------

    private static function store($orgId, $type, $value, array $opts, $status, $count, $raw, $error)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $endpoint = isset($opts['endpoint']) && $opts['endpoint'] !== '' ? (string) $opts['endpoint'] : null;
        $count = (int) $count;
        // types: org_id(i) query_type(s) query_value(s) endpoint(s) status(s) result_count(i) raw(s) error(s)
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_z3950_searches` (`org_id`,`query_type`,`query_value`,`endpoint`,`status`,`result_count`,`raw_response`,`error`,`created_at`) VALUES (?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'issssiss', $orgId, $type, $value, $endpoint, $status, $count, $raw, $error);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
    }

    private static function fail($orgId, $type, $value, array $opts, $error)
    {
        $id = self::store($orgId, $type !== '' ? $type : 'NA', $value !== '' ? $value : 'NA', $opts, $error, 0, null, $error);
        return array('ok' => false, 'error' => $error, 'status' => $error, 'records' => array(), 'raw' => null, 'search_id' => $id);
    }
}
