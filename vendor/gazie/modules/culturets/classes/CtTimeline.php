<?php
/*
 * CulturaETS — organization timeline (ARCHITECTURE.md §5). Events are created only from
 * CONFIRMED fact changes; unconfirmed AI output produces no timeline event.
 */
require_once(__DIR__ . '/CtDb.php');

class CtTimeline
{
    /**
     * Record a confirmed fact change as a timeline event.
     *
     * @param  int         $orgId
     * @param  string      $field
     * @param  string|null $old
     * @param  string|null $new
     * @param  string      $source
     * @param  int|null    $versionId
     * @param  string|null $actor
     * @return int event id
     */
    public static function recordFactChange($orgId, $field, $old, $new, $source, $versionId = null, $actor = null)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $svid = $versionId !== null ? (int) $versionId : null;
        $oldT = $old !== null ? substr((string) $old, 0, 255) : null;
        $newT = $new !== null ? substr((string) $new, 0, 255) : null;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_timeline_events` (`org_id`,`event_type`,`field`,`old_value`,`new_value`,`source`,`source_document_version_id`,`actor`,`occurred_at`) VALUES (?, 'fact_changed', ?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'issssis', $orgId, $field, $oldT, $newT, $source, $svid, $actor);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
    }

    /**
     * Timeline events for an organization, newest first.
     *
     * @param  int $orgId
     * @return array<int,array>
     */
    public static function events($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, event_type, field, old_value, new_value, source, source_document_version_id, actor, occurred_at FROM `ct_timeline_events` WHERE org_id = ? ORDER BY id DESC");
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
     * @param  int $orgId
     * @return int
     */
    public static function count($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT COUNT(*) FROM ct_timeline_events WHERE org_id = " . $orgId);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }
}
