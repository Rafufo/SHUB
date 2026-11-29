<?php
/*
 * CulturaETS — library holdings/copies (LIBRARY_SPEC.md).
 * A holding (physical copy) is separate from the bibliographic record: many copies per record.
 * Inventory numbers are unique per organization. Each copy carries a location and a status.
 * Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtHolding
{
    const STATUSES = array('AVAILABLE', 'ON_LOAN', 'IN_REPAIR', 'LOST', 'WITHDRAWN');

    /**
     * @param  array $data  inventory_no(required), location, status, acquisition_date, notes
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function addCopy($orgId, $recordId, array $data)
    {
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        if (!self::recordExists($orgId, $recordId)) {
            return self::err('record_not_found');
        }
        $inv = isset($data['inventory_no']) ? trim((string) $data['inventory_no']) : '';
        if ($inv === '') {
            return self::err('missing_inventory_no');
        }
        $status = isset($data['status']) ? strtoupper((string) $data['status']) : 'AVAILABLE';
        if (!in_array($status, self::STATUSES, true)) {
            return self::err('invalid_status');
        }
        $acq = self::date($data, 'acquisition_date');
        if ($acq === false) {
            return self::err('invalid_date');
        }
        $location = self::s($data, 'location');
        $notes = self::s($data, 'notes');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_holdings` (`org_id`,`record_id`,`inventory_no`,`location`,`status`,`acquisition_date`,`notes`,`created_at`) VALUES (?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iisssss', $orgId, $recordId, $inv, $location, $status, $acq, $notes);
        if (!mysqli_stmt_execute($stmt)) {
            // unique key on (org_id, inventory_no)
            return self::err('duplicate_inventory');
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
        if (!self::find($orgId, $id)) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE ct_holdings SET status=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * @return bool
     */
    public static function setLocation($orgId, $id, $location)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $loc = (string) $location;
        $stmt = mysqli_prepare($db, "UPDATE ct_holdings SET location=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $loc, $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0;
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, record_id, inventory_no, location, status, acquisition_date FROM ct_holdings WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return array|null
     */
    public static function byInventory($orgId, $inventoryNo)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $inv = mysqli_real_escape_string($db, (string) $inventoryNo);
        $res = mysqli_query($db, "SELECT id, record_id, inventory_no, status FROM ct_holdings WHERE org_id=$orgId AND inventory_no='$inv' LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return array<int,array>
     */
    public static function copiesForRecord($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $res = mysqli_query($db, "SELECT id, inventory_no, location, status FROM ct_holdings WHERE org_id=$orgId AND record_id=$recordId ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return int
     */
    public static function availableCount($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_holdings WHERE org_id=$orgId AND record_id=$recordId AND status='AVAILABLE'"));
        return $row ? (int) $row[0] : 0;
    }

    private static function recordExists($orgId, $recordId)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_biblio_records WHERE org_id=" . (int) $orgId . " AND id=" . (int) $recordId . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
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
