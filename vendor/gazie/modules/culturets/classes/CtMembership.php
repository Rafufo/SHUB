<?php
/*
 * CulturaETS — organization membership. A membership binds a GAzie user to an organization
 * with a preset role. The registrant becomes Owner; an organization may have many users.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtRoles.php');

class CtMembership
{
    const ROLE_OWNER = 'OWNER';

    /**
     * Add (or return existing) a membership. Invalid roles fall back to READ_ONLY.
     *
     * @param  int    $orgId
     * @param  string $userName GAzie user_name
     * @param  string $role     Preset role code
     * @param  int    $active   1 active, 0 disabled
     * @return int              Membership id, or 0 on failure
     */
    public static function add($orgId, $userName, $role = 'READ_ONLY', $active = 1)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        if ($orgId <= 0 || $userName === '') {
            return 0;
        }
        if (!CtRoles::isValid($role)) {
            $role = 'READ_ONLY';
        }
        $existing = self::find($orgId, $userName);
        if ($existing !== null) {
            return (int) $existing['id'];
        }
        $active = $active ? 1 : 0;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_organization_users` (`org_id`, `gazie_user_name`, `role`, `active`, `created_at`) VALUES (?, ?, ?, ?, NOW())");
        mysqli_stmt_bind_param($stmt, 'issi', $orgId, $userName, $role, $active);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
    }

    /**
     * Make the registrant the Owner of the organization.
     *
     * @param  int    $orgId
     * @param  string $userName
     * @return int
     */
    public static function addOwner($orgId, $userName)
    {
        return self::add($orgId, $userName, self::ROLE_OWNER, 1);
    }

    /**
     * Find a membership (org + user).
     *
     * @param  int    $orgId
     * @param  string $userName
     * @return array|null
     */
    public static function find($orgId, $userName)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, org_id, gazie_user_name, role, active FROM `ct_organization_users` WHERE org_id = ? AND gazie_user_name = ?");
        mysqli_stmt_bind_param($stmt, 'is', $orgId, $userName);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * List members of an organization.
     *
     * @param  int  $orgId
     * @param  bool $activeOnly
     * @return array<int,array>
     */
    public static function members($orgId, $activeOnly = false)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sql = "SELECT id, org_id, gazie_user_name, role, active FROM `ct_organization_users` WHERE org_id = ?";
        if ($activeOnly) {
            $sql .= " AND active = 1";
        }
        $sql .= " ORDER BY id";
        $stmt = mysqli_prepare($db, $sql);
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
     * Is this user the (an) active Owner of the organization?
     *
     * @param  int    $orgId
     * @param  string $userName
     * @return bool
     */
    public static function isOwner($orgId, $userName)
    {
        $m = self::find($orgId, $userName);
        return $m !== null && (int) $m['active'] === 1 && $m['role'] === self::ROLE_OWNER;
    }

    /**
     * Enable/disable a member (disabled users do not count towards slots).
     *
     * @param  int    $orgId
     * @param  string $userName
     * @param  int    $active
     * @return bool
     */
    public static function setActive($orgId, $userName, $active)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $active = $active ? 1 : 0;
        $stmt = mysqli_prepare($db, "UPDATE `ct_organization_users` SET active = ? WHERE org_id = ? AND gazie_user_name = ?");
        mysqli_stmt_bind_param($stmt, 'iis', $active, $orgId, $userName);
        return (bool) mysqli_stmt_execute($stmt);
    }
}
