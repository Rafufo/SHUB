<?php
/*
 * CulturaETS — audit log for sensitive operations (ARCHITECTURE.md §13).
 * Records who did what to which entity, with before/after and source.
 */
require_once(__DIR__ . '/CtDb.php');

class CtAudit
{
    /**
     * @param  int         $orgId
     * @param  string|null $actor
     * @param  string      $action
     * @param  string|null $entityType
     * @param  string|int|null $entityId
     * @param  mixed       $before
     * @param  mixed       $after
     * @param  string      $source
     * @return int audit id
     */
    public static function log($orgId, $actor, $action, $entityType = null, $entityId = null, $before = null, $after = null, $source = 'app')
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $eid = $entityId !== null ? (string) $entityId : null;
        $b = $before !== null ? (is_string($before) ? $before : json_encode($before)) : null;
        $a = $after !== null ? (is_string($after) ? $after : json_encode($after)) : null;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_audit_log` (`org_id`,`actor`,`action`,`entity_type`,`entity_id`,`before_json`,`after_json`,`source`,`created_at`) VALUES (?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'isssssss', $orgId, $actor, $action, $entityType, $eid, $b, $a, $source);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
    }

    /**
     * Recent audit entries for an organization.
     *
     * @param  int $orgId
     * @param  int $limit
     * @return array<int,array>
     */
    public static function recent($orgId, $limit = 50)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $limit = (int) $limit;
        $stmt = mysqli_prepare($db, "SELECT actor, action, entity_type, entity_id, created_at FROM `ct_audit_log` WHERE org_id = ? ORDER BY id DESC LIMIT ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $limit);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Count audit rows for an action (helper for tests/dashboards).
     *
     * @param  int    $orgId
     * @param  string $action
     * @return int
     */
    public static function countAction($orgId, $action)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT COUNT(*) FROM `ct_audit_log` WHERE org_id = ? AND action = ?");
        mysqli_stmt_bind_param($stmt, 'is', $orgId, $action);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }
}
