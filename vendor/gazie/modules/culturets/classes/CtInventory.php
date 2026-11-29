<?php
/*
 * CulturaETS — inventory locations + movement history (MUSEUM_SPEC.md).
 * Movements are APPEND-ONLY (immutable history): the current location of a catalog record is
 * DERIVED from the latest movement, never stored as a mutable field. A move auto-sets its
 * from-location to the derived current location, keeping the chain consistent. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtInventory
{
    const MOVEMENT_TYPES = array('INTERNAL', 'LOAN_OUT', 'RETURN', 'CONSERVATION', 'EXHIBITION');

    /**
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createLocation($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ($name === '') {
            return self::err('missing_name');
        }
        $kind = isset($data['kind']) && $data['kind'] !== '' ? strtoupper((string) $data['kind']) : 'STORAGE';
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_locations` (`org_id`,`name`,`kind`,`created_at`) VALUES (?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iss', $orgId, $name, $kind);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Record a movement of a catalog record to a location (append-only).
     *
     * @param  int   $orgId
     * @param  int   $recordId
     * @param  int   $toLocationId
     * @param  array $data  moved_at, movement_type, reason, operator
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function move($orgId, $recordId, $toLocationId, array $data = array())
    {
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $toLocationId = (int) $toLocationId;
        if (!self::recordExists($orgId, $recordId)) {
            return self::err('record_not_found');
        }
        if (!self::locationExists($orgId, $toLocationId)) {
            return self::err('location_not_found');
        }
        $movedAt = self::date($data, 'moved_at');
        if ($movedAt === false) {
            return self::err('invalid_date');
        }
        if ($movedAt === null) {
            $movedAt = date('Y-m-d');
        }
        $type = isset($data['movement_type']) ? strtoupper((string) $data['movement_type']) : 'INTERNAL';
        if (!in_array($type, self::MOVEMENT_TYPES, true)) {
            return self::err('invalid_movement_type');
        }
        $from = self::currentLocation($orgId, $recordId); // derived
        if ($from !== null && $from === $toLocationId) {
            return self::err('already_at_location');
        }
        $reason = isset($data['reason']) && $data['reason'] !== '' ? (string) $data['reason'] : null;
        $operator = isset($data['operator']) && $data['operator'] !== '' ? (string) $data['operator'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_movements` (`org_id`,`record_id`,`from_location_id`,`to_location_id`,`movement_type`,`moved_at`,`reason`,`operator`,`created_at`) VALUES (?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiiissss', $orgId, $recordId, $from, $toLocationId, $type, $movedAt, $reason, $operator);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Current location of a record (derived from the latest movement), or null.
     *
     * @return int|null  location id
     */
    public static function currentLocation($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT to_location_id FROM ct_movements WHERE org_id=$orgId AND record_id=$recordId ORDER BY moved_at DESC, id DESC LIMIT 1"));
        return $row ? (int) $row[0] : null;
    }

    /**
     * Movement history (chronological, oldest first).
     *
     * @return array<int,array>
     */
    public static function history($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $res = mysqli_query($db, "SELECT id, from_location_id, to_location_id, movement_type, moved_at, reason, operator FROM ct_movements WHERE org_id=$orgId AND record_id=$recordId ORDER BY moved_at, id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Records currently located in a given location (derived).
     *
     * @return array<int,int> record ids
     */
    public static function recordsAtLocation($orgId, $locationId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $locationId = (int) $locationId;
        // For each record, the latest movement (max id per record) must point to this location.
        $res = mysqli_query($db, "SELECT m.record_id
            FROM ct_movements m
            JOIN (SELECT record_id, MAX(id) AS mx FROM ct_movements WHERE org_id=$orgId GROUP BY record_id) last
              ON last.record_id = m.record_id AND last.mx = m.id
            WHERE m.org_id=$orgId AND m.to_location_id=$locationId
            ORDER BY m.record_id");
        $out = array();
        while ($res && ($r = mysqli_fetch_row($res))) {
            $out[] = (int) $r[0];
        }
        return $out;
    }

    private static function recordExists($orgId, $recordId)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_catalog_records WHERE org_id=" . (int) $orgId . " AND id=" . (int) $recordId . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }

    private static function locationExists($orgId, $id)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_locations WHERE org_id=" . (int) $orgId . " AND id=" . (int) $id . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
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
