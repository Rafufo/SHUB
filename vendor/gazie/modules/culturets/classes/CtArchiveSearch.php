<?php
/*
 * CulturaETS — archive search/filter + public visibility projection (ARCHIVE_SPEC.md).
 * Supports hierarchical search (limit to descendants of a node), text, level, producer and
 * date-range filters. When $publicOnly is set (public projection), only PUBLIC nodes are returned —
 * INTERNAL/RESTRICTED records are excluded. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtArchive.php');

class CtArchiveSearch
{
    /**
     * @param  int   $orgId
     * @param  array $filters  q, level, ancestor_id, producer_authority_id, date_from, date_to
     * @param  bool  $publicOnly  restrict to PUBLIC nodes (public projection)
     * @return array<int,array>
     */
    public static function search($orgId, array $filters = array(), $publicOnly = false)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $where = array("n.org_id = $orgId");

        if ($publicOnly) {
            $where[] = "n.visibility = 'PUBLIC'";
        } elseif (isset($filters['visibility']) && $filters['visibility'] !== '') {
            $where[] = "n.visibility = '" . mysqli_real_escape_string($db, strtoupper((string) $filters['visibility'])) . "'";
        }

        if (isset($filters['level']) && $filters['level'] !== '') {
            $where[] = "n.level = '" . mysqli_real_escape_string($db, strtoupper((string) $filters['level'])) . "'";
        }

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $q = mysqli_real_escape_string($db, trim((string) $filters['q']));
            $where[] = "(n.title LIKE '%$q%' OR n.code LIKE '%$q%')";
        }

        // Hierarchical: restrict to descendants of an ancestor node.
        if (isset($filters['ancestor_id']) && $filters['ancestor_id'] !== '') {
            $ids = self::descendantIds($orgId, (int) $filters['ancestor_id']);
            if (empty($ids)) {
                return array();
            }
            $where[] = "n.id IN (" . implode(',', array_map('intval', $ids)) . ")";
        }

        // Producer filter (via active producer links, optionally on a date).
        $join = '';
        if (isset($filters['producer_authority_id']) && $filters['producer_authority_id'] !== '') {
            $aid = (int) $filters['producer_authority_id'];
            $join = " JOIN ct_archival_producer_links pl ON pl.org_id = n.org_id AND pl.node_id = n.id AND pl.authority_id = $aid";
        }

        // Date-range overlap (nodes with a defined extent range).
        if (isset($filters['date_from']) && $filters['date_from'] !== '') {
            $df = mysqli_real_escape_string($db, (string) $filters['date_from']);
            $where[] = "n.date_end IS NOT NULL AND n.date_end >= '$df'";
        }
        if (isset($filters['date_to']) && $filters['date_to'] !== '') {
            $dt = mysqli_real_escape_string($db, (string) $filters['date_to']);
            $where[] = "n.date_start IS NOT NULL AND n.date_start <= '$dt'";
        }

        $sql = "SELECT DISTINCT n.id, n.parent_id, n.level, n.code, n.title, n.date_start, n.date_end, n.visibility
                FROM ct_archival_nodes n $join WHERE " . implode(' AND ', $where) . " ORDER BY n.id";
        $res = mysqli_query($db, $sql);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Public projection convenience.
     *
     * @return array<int,array>
     */
    public static function publicSearch($orgId, array $filters = array())
    {
        return self::search($orgId, $filters, true);
    }

    /**
     * All descendant node ids of $ancestorId (excluding the ancestor).
     *
     * @return array<int,int>
     */
    private static function descendantIds($orgId, $ancestorId)
    {
        $out = array();
        $queue = array((int) $ancestorId);
        $guard = 0;
        while (!empty($queue) && $guard++ < 10000) {
            $pid = array_shift($queue);
            foreach (CtArchive::children($orgId, $pid) as $child) {
                $cid = (int) $child['id'];
                $out[] = $cid;
                $queue[] = $cid;
            }
        }
        return $out;
    }
}
