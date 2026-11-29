<?php
/*
 * CulturaETS — legal representative (onboarding Step B), stored history-ready:
 * each appointment is an immutable row (append-only); "current" is the most recent by
 * effective date. This underpins the future "who represented the entity on date X".
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtOnboarding.php');

class CtRepresentative
{
    /**
     * Validate + add a representative and advance the RAPPRESENTANTE onboarding step.
     *
     * @param  int   $orgId
     * @param  array $in full_name, role, effective_date (Y-m-d)
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function submitStep($orgId, array $in)
    {
        $orgId = (int) $orgId;
        $name = isset($in['full_name']) ? trim((string) $in['full_name']) : '';
        $role = isset($in['role']) ? trim((string) $in['role']) : '';
        $eff = isset($in['effective_date']) ? trim((string) $in['effective_date']) : '';

        if ($orgId <= 0) {
            return array('ok' => false, 'error' => 'invalid_organization', 'id' => 0);
        }
        if ($name === '') {
            return array('ok' => false, 'error' => 'missing_name', 'id' => 0);
        }
        if ($role === '') {
            return array('ok' => false, 'error' => 'missing_role', 'id' => 0);
        }
        if (!self::isValidDate($eff)) {
            return array('ok' => false, 'error' => 'invalid_date', 'id' => 0);
        }

        $id = self::add($orgId, $name, $role, $eff);
        if ($id <= 0) {
            return array('ok' => false, 'error' => 'failed', 'id' => 0);
        }
        CtOnboarding::saveStep($orgId, 'RAPPRESENTANTE', array('full_name' => $name, 'role' => $role, 'effective_date' => $eff));
        return array('ok' => true, 'error' => null, 'id' => $id);
    }

    /**
     * Append a representative record (history-ready).
     *
     * @param  int    $orgId
     * @param  string $fullName
     * @param  string $role
     * @param  string $effectiveDate Y-m-d
     * @return int
     */
    public static function add($orgId, $fullName, $role, $effectiveDate)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_representatives` (`org_id`,`full_name`,`role`,`effective_date`,`created_at`) VALUES (?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'isss', $orgId, $fullName, $role, $effectiveDate);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
    }

    /**
     * Current representative = most recent by effective date (tenant-scoped).
     *
     * @param  int $orgId
     * @return array|null
     */
    public static function current($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, org_id, full_name, role, effective_date FROM `ct_representatives` WHERE org_id = ? ORDER BY effective_date DESC, id DESC LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Full history for an organization (append-only).
     *
     * @param  int $orgId
     * @return array<int,array>
     */
    public static function history($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, full_name, role, effective_date FROM `ct_representatives` WHERE org_id = ? ORDER BY effective_date ASC, id ASC");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @param  string $d Y-m-d
     * @return bool
     */
    private static function isValidDate($d)
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            return false;
        }
        $parts = explode('-', $d);
        return checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0]);
    }
}
