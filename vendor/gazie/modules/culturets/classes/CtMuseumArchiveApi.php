<?php
/*
 * CulturaETS — museum & archive API/public projections (API_PUBLIC_PORTAL.md, MUSEUM/ARCHIVE_SPEC).
 * Public endpoints expose ONLY published catalog records, PUBLIC + rights-cleared assets, and
 * PUBLIC archival descriptions. Rights and visibility are respected (an asset is exposed only if
 * its access level is PUBLIC and its rights permit publication). Paginated via CtApi.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtApi.php');
require_once(__DIR__ . '/CtRights.php');

class CtMuseumArchiveApi
{
    /**
     * Public museum catalog records (PUBLISHED only).
     *
     * @return array list envelope
     */
    public static function museumPublicRecords($orgId, array $params = array())
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $where = array("org_id = $orgId", "status = 'PUBLISHED'");
        if (isset($params['q']) && trim((string) $params['q']) !== '') {
            $q = mysqli_real_escape_string($db, trim((string) $params['q']));
            $where[] = "(title LIKE '%$q%' OR inventory_no LIKE '%$q%')";
        }
        $whereSql = implode(' AND ', $where);
        $pg = CtApi::pagination($params);
        $total = (int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_catalog_records WHERE $whereSql"))[0];
        $res = mysqli_query($db, "SELECT id, collection_id, inventory_no, title, object_type FROM ct_catalog_records WHERE $whereSql ORDER BY id LIMIT " . $pg['per_page'] . " OFFSET " . $pg['offset']);
        $items = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $items[] = $r;
        }
        return CtApi::listEnvelope($items, $pg['page'], $pg['per_page'], $total);
    }

    /**
     * Tenant museum records (all statuses). Requires the museum.read scope.
     *
     * @return array
     */
    public static function museumRecords($rawToken, array $params = array(), $now = null)
    {
        $authz = CtApi::authorize($rawToken, 'museum.read', $now);
        if (empty($authz['ok'])) {
            return $authz;
        }
        $db = CtDb::conn();
        $orgId = (int) $authz['org_id'];
        $where = array("org_id = $orgId");
        if (isset($params['status']) && $params['status'] !== '') {
            $where[] = "status = '" . mysqli_real_escape_string($db, strtoupper((string) $params['status'])) . "'";
        }
        $whereSql = implode(' AND ', $where);
        $pg = CtApi::pagination($params);
        $total = (int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_catalog_records WHERE $whereSql"))[0];
        $res = mysqli_query($db, "SELECT id, collection_id, inventory_no, title, object_type, status FROM ct_catalog_records WHERE $whereSql ORDER BY id LIMIT " . $pg['per_page'] . " OFFSET " . $pg['offset']);
        $items = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $items[] = $r;
        }
        return CtApi::listEnvelope($items, $pg['page'], $pg['per_page'], $total);
    }

    /**
     * Public assets: only PUBLIC access level AND rights that permit publication today.
     *
     * @return array list envelope
     */
    public static function museumPublicAssets($orgId, array $params = array())
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $today = date('Y-m-d');
        $pg = CtApi::pagination($params);
        // Candidate public assets (access-level gate).
        $res = mysqli_query($db, "SELECT id, kind, filename, mime FROM ct_dam_assets WHERE org_id=$orgId AND access_level='PUBLIC' ORDER BY id");
        $cleared = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            // Rights gate: an asset is exposed only if its rights permit publication.
            if (CtRights::canPublish($orgId, 'ASSET', (int) $r['id'], $today)['allowed']) {
                $cleared[] = $r;
            }
        }
        $total = count($cleared);
        $items = array_slice($cleared, $pg['offset'], $pg['per_page']);
        return CtApi::listEnvelope(array_values($items), $pg['page'], $pg['per_page'], $total);
    }

    /**
     * Public archival descriptions (visibility=PUBLIC only).
     *
     * @return array list envelope
     */
    public static function archivePublicNodes($orgId, array $params = array())
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $where = array("org_id = $orgId", "visibility = 'PUBLIC'");
        if (isset($params['level']) && $params['level'] !== '') {
            $where[] = "level = '" . mysqli_real_escape_string($db, strtoupper((string) $params['level'])) . "'";
        }
        if (isset($params['q']) && trim((string) $params['q']) !== '') {
            $q = mysqli_real_escape_string($db, trim((string) $params['q']));
            $where[] = "(title LIKE '%$q%' OR code LIKE '%$q%')";
        }
        $whereSql = implode(' AND ', $where);
        $pg = CtApi::pagination($params);
        $total = (int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_archival_nodes WHERE $whereSql"))[0];
        $res = mysqli_query($db, "SELECT id, parent_id, level, code, title, date_start, date_end FROM ct_archival_nodes WHERE $whereSql ORDER BY id LIMIT " . $pg['per_page'] . " OFFSET " . $pg['offset']);
        $items = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $items[] = $r;
        }
        return CtApi::listEnvelope($items, $pg['page'], $pg['per_page'], $total);
    }
}
