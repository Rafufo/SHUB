<?php
/*
 * CulturaETS — project/event API endpoints (API_PUBLIC_PORTAL.md, PROJECT_IMPACT.md).
 * Tenant endpoints (token-authenticated, scoped, org-bound) return full records; public endpoints
 * return ONLY items flagged public and only publishable fields (no budget/cost/internal data).
 * Filters + pagination via CtApi.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtApi.php');

class CtProjectEventApi
{
    // ---- Tenant (authenticated) ---------------------------------------

    /**
     * Tenant projects list. Requires the projects.read scope; org taken from the token.
     *
     * @return array  list envelope, or CtApi error envelope
     */
    public static function listProjects($rawToken, array $params = array(), $now = null)
    {
        $authz = CtApi::authorize($rawToken, 'projects.read', $now);
        if (empty($authz['ok'])) {
            return $authz;
        }
        return self::query((int) $authz['org_id'], 'ct_projects', $params, false, 'project');
    }

    /**
     * Tenant events list. Requires the events.read scope.
     *
     * @return array
     */
    public static function listEvents($rawToken, array $params = array(), $now = null)
    {
        $authz = CtApi::authorize($rawToken, 'events.read', $now);
        if (empty($authz['ok'])) {
            return $authz;
        }
        return self::query((int) $authz['org_id'], 'ct_events', $params, false, 'event');
    }

    // ---- Public (no auth; only published fields of public items) -------

    /**
     * @return array list envelope (public projection)
     */
    public static function publicProjects($orgId, array $params = array())
    {
        return self::query((int) $orgId, 'ct_projects', $params, true, 'project');
    }

    /**
     * @return array list envelope (public projection)
     */
    public static function publicEvents($orgId, array $params = array())
    {
        return self::query((int) $orgId, 'ct_events', $params, true, 'event');
    }

    // ---- Publish toggle (tenant) --------------------------------------

    /**
     * @return array  ok/error (requires *.manage scope)
     */
    public static function setPublic($rawToken, $type, $id, $isPublic, $now = null)
    {
        $type = strtolower((string) $type);
        $scope = ($type === 'project') ? 'projects.manage' : 'events.manage';
        $table = ($type === 'project') ? 'ct_projects' : 'ct_events';
        if ($type !== 'project' && $type !== 'event') {
            return CtApi::error('invalid_type', 'Unknown type', 400);
        }
        $authz = CtApi::authorize($rawToken, $scope, $now);
        if (empty($authz['ok'])) {
            return $authz;
        }
        $db = CtDb::conn();
        $orgId = (int) $authz['org_id'];
        $id = (int) $id;
        $flag = (int) (bool) $isPublic;
        $stmt = mysqli_prepare($db, "UPDATE `$table` SET is_public=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'iii', $flag, $orgId, $id);
        mysqli_stmt_execute($stmt);
        if (mysqli_stmt_affected_rows($stmt) < 0) {
            return CtApi::error('db_failed', 'Update failed', 500);
        }
        return array('ok' => true, 'id' => $id, 'is_public' => (bool) $flag);
    }

    // ---- shared query -------------------------------------------------

    private static function query($orgId, $table, array $params, $publicOnly, $kind)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $where = array("org_id = $orgId");
        if ($publicOnly) {
            $where[] = "is_public = 1";
        }
        if (isset($params['q']) && trim((string) $params['q']) !== '') {
            $q = mysqli_real_escape_string($db, trim((string) $params['q']));
            $where[] = "title LIKE '%$q%'";
        }
        if ($kind === 'project' && isset($params['status']) && $params['status'] !== '') {
            $where[] = "status = '" . mysqli_real_escape_string($db, strtoupper((string) $params['status'])) . "'";
        }
        if ($kind === 'event') {
            if (isset($params['date_from']) && $params['date_from'] !== '') {
                $where[] = "start_date >= '" . mysqli_real_escape_string($db, (string) $params['date_from']) . "'";
            }
            if (isset($params['date_to']) && $params['date_to'] !== '') {
                $where[] = "start_date <= '" . mysqli_real_escape_string($db, (string) $params['date_to']) . "'";
            }
        }
        $whereSql = implode(' AND ', $where);
        $pg = CtApi::pagination($params);

        $totalRow = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM `$table` WHERE $whereSql"));
        $total = $totalRow ? (int) $totalRow[0] : 0;

        $cols = self::columns($kind, $publicOnly);
        $order = ($kind === 'event') ? 'start_date DESC, id DESC' : 'id DESC';
        $res = mysqli_query($db, "SELECT $cols FROM `$table` WHERE $whereSql ORDER BY $order LIMIT " . $pg['per_page'] . " OFFSET " . $pg['offset']);
        $items = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $items[] = $r;
        }
        return CtApi::listEnvelope($items, $pg['page'], $pg['per_page'], $total);
    }

    private static function columns($kind, $publicOnly)
    {
        if ($kind === 'project') {
            // Public projection excludes budget/funder/internal links.
            return $publicOnly
                ? 'id, title, description, period_start, period_end, status'
                : 'id, title, description, period_start, period_end, responsible, status, budget, funder, is_public';
        }
        // events
        return $publicOnly
            ? 'id, title, start_date, end_date, location'
            : 'id, title, start_date, end_date, location, capacity, actual_participants, cost, revenue, is_public';
    }
}
