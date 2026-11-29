<?php
/*
 * CulturaETS — conservation/restoration records (MUSEUM_SPEC.md).
 * Records condition (before/after), treatment, provider, dates, cost and a document, following a
 * PLANNED -> IN_PROGRESS -> COMPLETED workflow. Multiple interventions per catalog record form its
 * conservation history. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtConservation
{
    const STATUSES = array('PLANNED', 'IN_PROGRESS', 'COMPLETED', 'CANCELLED');

    /**
     * @param  int   $orgId
     * @param  int   $recordId
     * @param  array $data  condition_before, treatment, provider, start_date, end_date, cost, document_version_id
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function create($orgId, $recordId, array $data)
    {
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        if (!self::recordExists($orgId, $recordId)) {
            return self::err('record_not_found');
        }
        $start = self::date($data, 'start_date');
        $end = self::date($data, 'end_date');
        if ($start === false || $end === false) {
            return self::err('invalid_date');
        }
        if ($start !== null && $end !== null && $end < $start) {
            return self::err('invalid_period');
        }
        $cost = self::money($data, 'cost');
        if ($cost === false) {
            return self::err('invalid_cost');
        }
        $condBefore = self::s($data, 'condition_before');
        $treatment = self::s($data, 'treatment');
        $provider = self::s($data, 'provider');
        $doc = self::intOrNull($data, 'document_version_id');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_conservation_records` (`org_id`,`record_id`,`condition_before`,`treatment`,`provider`,`start_date`,`end_date`,`cost`,`document_version_id`,`status`,`created_at`) VALUES (?,?,?,?,?,?,?,?,?, 'PLANNED', NOW())");
        mysqli_stmt_bind_param($stmt, 'iisssssdi', $orgId, $recordId, $condBefore, $treatment, $provider, $start, $end, $cost, $doc);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * @return array{ok:bool,error:?string}
     */
    public static function setStatus($orgId, $id, $status)
    {
        $status = strtoupper((string) $status);
        if (!in_array($status, self::STATUSES, true)) {
            return array('ok' => false, 'error' => 'invalid_status');
        }
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $allowed = array(
            'PLANNED' => array('IN_PROGRESS', 'CANCELLED'),
            'IN_PROGRESS' => array('COMPLETED', 'CANCELLED'),
            'COMPLETED' => array(),
            'CANCELLED' => array(),
        );
        if ($status !== $cur['status'] && !in_array($status, $allowed[$cur['status']], true)) {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "UPDATE ct_conservation_records SET status=? WHERE org_id=? AND id=?");
        $orgId = (int) $orgId;
        $id = (int) $id;
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Complete an intervention: sets COMPLETED, end_date and the after-condition.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function complete($orgId, $id, $endDate = null, $conditionAfter = null)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($cur['status'] !== 'IN_PROGRESS' && $cur['status'] !== 'PLANNED') {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $end = ($endDate === null || $endDate === '') ? date('Y-m-d') : self::date(array('d' => $endDate), 'd');
        if ($end === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        if ($cur['start_date'] !== null && $end < $cur['start_date']) {
            return array('ok' => false, 'error' => 'invalid_period');
        }
        $after = ($conditionAfter !== null && $conditionAfter !== '') ? (string) $conditionAfter : null;
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE ct_conservation_records SET status='COMPLETED', end_date=?, condition_after=COALESCE(?, condition_after) WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ssii', $end, $after, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Conservation history for a catalog record (newest first).
     *
     * @return array<int,array>
     */
    public static function historyForRecord($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $res = mysqli_query($db, "SELECT id, provider, treatment, start_date, end_date, cost, status, condition_before, condition_after FROM ct_conservation_records WHERE org_id=$orgId AND record_id=$recordId ORDER BY start_date DESC, id DESC");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, record_id, condition_before, condition_after, treatment, provider, start_date, end_date, cost, document_version_id, status FROM ct_conservation_records WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    private static function recordExists($orgId, $recordId)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_catalog_records WHERE org_id=" . (int) $orgId . " AND id=" . (int) $recordId . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }

    private static function money(array $data, $key)
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return null;
        }
        if (!is_numeric($data[$key]) || (float) $data[$key] < 0) {
            return false;
        }
        return (float) $data[$key];
    }

    private static function intOrNull(array $data, $key)
    {
        return (isset($data[$key]) && $data[$key] !== '' && $data[$key] !== null) ? (int) $data[$key] : null;
    }

    private static function s(array $data, $key)
    {
        return (isset($data[$key]) && $data[$key] !== '') ? (string) $data[$key] : null;
    }

    private static function date(array $data, $key)
    {
        if (!isset($data[$key]) || trim((string) $data[$key]) === '') {
            return null;
        }
        $v = trim((string) $data[$key]);
        $d = DateTime::createFromFormat('Y-m-d', $v);
        return ($d && $d->format('Y-m-d') === $v) ? $v : false;
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
