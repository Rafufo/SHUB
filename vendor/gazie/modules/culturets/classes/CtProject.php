<?php
/*
 * CulturaETS — project extension (PROJECT_IMPACT.md, ARCHITECTURE.md).
 * A cultural/ETS project (titolo, periodo, responsabile, stato, budget, finanziatore) that GAzie
 * has no native equivalent for. It is tenant-scoped (org_id) and can OPTIONALLY link to a GAzie
 * commessa/cdc (gazie_commessa_id) so cost/ricavo tracking reuses the native ledger instead of
 * duplicating an accounting entity. All queries are scoped to the organization.
 */
require_once(__DIR__ . '/CtDb.php');

class CtProject
{
    /** Valid project statuses. */
    const STATUSES = array('PLANNED', 'ACTIVE', 'SUSPENDED', 'CLOSED');

    /**
     * Create a project. Returns [ok,error,id].
     *
     * @param  int   $orgId
     * @param  array $data  title(required), description, period_start, period_end,
     *                      responsible, status, budget, funder, gazie_commessa_id
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function create($orgId, array $data)
    {
        $orgId = (int) $orgId;
        if ($orgId <= 0) {
            return self::err('invalid_org');
        }
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return self::err('missing_title');
        }
        $status = isset($data['status']) ? (string) $data['status'] : 'PLANNED';
        if (!in_array($status, self::STATUSES, true)) {
            return self::err('invalid_status');
        }
        $ps = self::normDate($data, 'period_start');
        $pe = self::normDate($data, 'period_end');
        if ($ps === false || $pe === false) {
            return self::err('invalid_date');
        }
        if ($ps !== null && $pe !== null && $pe < $ps) {
            return self::err('invalid_period');
        }
        $budget = self::normBudget($data);
        if ($budget === false) {
            return self::err('invalid_budget');
        }
        $desc = isset($data['description']) ? (string) $data['description'] : null;
        $resp = isset($data['responsible']) ? (string) $data['responsible'] : null;
        $funder = isset($data['funder']) ? (string) $data['funder'] : null;
        $commessa = isset($data['gazie_commessa_id']) && $data['gazie_commessa_id'] !== '' ? (int) $data['gazie_commessa_id'] : null;

        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_projects` (`org_id`,`title`,`description`,`period_start`,`period_end`,`responsible`,`status`,`budget`,`funder`,`gazie_commessa_id`,`created_at`) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'issssssdsi', $orgId, $title, $desc, $ps, $pe, $resp, $status, $budget, $funder, $commessa);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Update a project (tenant-scoped). Only provided fields change.
     *
     * @param  int   $orgId
     * @param  int   $id
     * @param  array $data
     * @return array{ok:bool,error:?string}
     */
    public static function update($orgId, $id, array $data)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $merged = array_merge($cur, $data);
        // validate status/date/budget via the same rules
        if (isset($data['status']) && !in_array($data['status'], self::STATUSES, true)) {
            return array('ok' => false, 'error' => 'invalid_status');
        }
        $ps = array_key_exists('period_start', $data) ? self::normDate($data, 'period_start') : $cur['period_start'];
        $pe = array_key_exists('period_end', $data) ? self::normDate($data, 'period_end') : $cur['period_end'];
        if ($ps === false || $pe === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        if ($ps !== null && $pe !== null && $pe < $ps) {
            return array('ok' => false, 'error' => 'invalid_period');
        }
        $budget = array_key_exists('budget', $data) ? self::normBudget($data) : $cur['budget'];
        if ($budget === false) {
            return array('ok' => false, 'error' => 'invalid_budget');
        }
        $title = isset($data['title']) ? trim((string) $data['title']) : $cur['title'];
        if ($title === '') {
            return array('ok' => false, 'error' => 'missing_title');
        }

        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $desc = array_key_exists('description', $merged) ? ($merged['description'] !== null ? (string) $merged['description'] : null) : null;
        $resp = array_key_exists('responsible', $merged) ? ($merged['responsible'] !== null ? (string) $merged['responsible'] : null) : null;
        $status = isset($data['status']) ? (string) $data['status'] : $cur['status'];
        $funder = array_key_exists('funder', $merged) ? ($merged['funder'] !== null ? (string) $merged['funder'] : null) : null;
        $commessa = array_key_exists('gazie_commessa_id', $merged) && $merged['gazie_commessa_id'] !== null && $merged['gazie_commessa_id'] !== '' ? (int) $merged['gazie_commessa_id'] : null;
        $stmt = mysqli_prepare($db, "UPDATE `ct_projects` SET title=?, description=?, period_start=?, period_end=?, responsible=?, status=?, budget=?, funder=?, gazie_commessa_id=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ssssssdsiii', $title, $desc, $ps, $pe, $resp, $status, $budget, $funder, $commessa, $orgId, $id);
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed');
        }
        return array('ok' => true, 'error' => null);
    }

    /**
     * Set project status (tenant-scoped).
     *
     * @return bool
     */
    public static function setStatus($orgId, $id, $status)
    {
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE `ct_projects` SET status = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0;
    }

    /**
     * Link (or unlink with null) an existing GAzie commessa/cdc — cost tracking reuses the native
     * ledger; this does NOT create a parallel accounting entity.
     *
     * @return bool
     */
    public static function linkCommessa($orgId, $id, $commessaId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $c = $commessaId !== null ? (int) $commessaId : null;
        $stmt = mysqli_prepare($db, "UPDATE `ct_projects` SET gazie_commessa_id = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'iii', $c, $orgId, $id);
        return (bool) mysqli_stmt_execute($stmt);
    }

    /**
     * Find one project (tenant-scoped), or null.
     *
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, org_id, title, description, period_start, period_end, responsible, status, budget, funder, gazie_commessa_id FROM `ct_projects` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * List projects for an organization (tenant-scoped), newest first.
     *
     * @return array<int,array>
     */
    public static function listForOrg($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, org_id, title, status, period_start, period_end, responsible, budget, funder, gazie_commessa_id FROM `ct_projects` WHERE org_id = ? ORDER BY id DESC");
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
     * Delete a project (tenant-scoped).
     *
     * @return bool
     */
    public static function delete($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "DELETE FROM `ct_projects` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0;
    }

    /**
     * @param  array  $data
     * @param  string $key
     * @return string|null|false  normalized 'Y-m-d', null if absent/empty, false if invalid
     */
    private static function normDate(array $data, $key)
    {
        if (!isset($data[$key]) || trim((string) $data[$key]) === '') {
            return null;
        }
        $v = trim((string) $data[$key]);
        $d = DateTime::createFromFormat('Y-m-d', $v);
        return ($d && $d->format('Y-m-d') === $v) ? $v : false;
    }

    /**
     * @param  array $data
     * @return float|null|false
     */
    private static function normBudget(array $data)
    {
        if (!array_key_exists('budget', $data) || $data['budget'] === null || $data['budget'] === '') {
            return null;
        }
        if (!is_numeric($data['budget'])) {
            return false;
        }
        $b = (float) $data['budget'];
        return $b < 0 ? false : $b;
    }

    /**
     * @param  string $code
     * @return array
     */
    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
