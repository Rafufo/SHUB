<?php
/*
 * CulturaETS — project objectives (PROJECT_IMPACT.md).
 * Objectives are classified by level (OUTPUT/OUTCOME/IMPACT) and belong to a project within a
 * tenant. Tenant + project scoped; create/update/delete are audited.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtProject.php');
require_once(__DIR__ . '/CtAudit.php');

class CtObjective
{
    /** Valid objective levels (logic framework). */
    const LEVELS = array('OUTPUT', 'OUTCOME', 'IMPACT');

    /**
     * Create an objective for a project (tenant + project scoped). Audited.
     *
     * @param  int         $orgId
     * @param  int         $projectId
     * @param  array       $data  title(required), level(required), description, baseline_description,
     *                            target_date, weight, strategic_objective
     * @param  string|null $actor
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function create($orgId, $projectId, array $data, $actor = null)
    {
        $orgId = (int) $orgId;
        $projectId = (int) $projectId;
        if (!CtProject::find($orgId, $projectId)) {
            return self::err('project_not_found'); // project relationship enforced within tenant
        }
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return self::err('missing_title');
        }
        $level = isset($data['level']) ? strtoupper((string) $data['level']) : '';
        if (!in_array($level, self::LEVELS, true)) {
            return self::err('invalid_level');
        }
        $target = self::normDate($data, 'target_date');
        if ($target === false) {
            return self::err('invalid_date');
        }
        $weight = self::normWeight($data);
        if ($weight === false) {
            return self::err('invalid_weight');
        }
        $desc = isset($data['description']) ? (string) $data['description'] : null;
        $baseline = isset($data['baseline_description']) ? (string) $data['baseline_description'] : null;
        $strategic = isset($data['strategic_objective']) ? (string) $data['strategic_objective'] : null;

        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_project_objectives` (`org_id`,`project_id`,`title`,`description`,`level`,`baseline_description`,`target_date`,`weight`,`strategic_objective`,`created_at`) VALUES (?,?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iisssssds', $orgId, $projectId, $title, $desc, $level, $baseline, $target, $weight, $strategic);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        $id = (int) mysqli_insert_id($db);
        CtAudit::log($orgId, $actor, 'objective.create', 'project_objective', $id, null, array('project_id' => $projectId, 'level' => $level, 'title' => $title), 'project');
        return array('ok' => true, 'error' => null, 'id' => $id);
    }

    /**
     * Update an objective (tenant-scoped). Audited.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function update($orgId, $id, array $data, $actor = null)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if (isset($data['level']) && !in_array(strtoupper((string) $data['level']), self::LEVELS, true)) {
            return array('ok' => false, 'error' => 'invalid_level');
        }
        $target = array_key_exists('target_date', $data) ? self::normDate($data, 'target_date') : $cur['target_date'];
        if ($target === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        $weight = array_key_exists('weight', $data) ? self::normWeight($data) : $cur['weight'];
        if ($weight === false) {
            return array('ok' => false, 'error' => 'invalid_weight');
        }
        $title = isset($data['title']) ? trim((string) $data['title']) : $cur['title'];
        if ($title === '') {
            return array('ok' => false, 'error' => 'missing_title');
        }
        $level = isset($data['level']) ? strtoupper((string) $data['level']) : $cur['level'];
        $desc = array_key_exists('description', $data) ? ($data['description'] !== null ? (string) $data['description'] : null) : $cur['description'];
        $baseline = array_key_exists('baseline_description', $data) ? ($data['baseline_description'] !== null ? (string) $data['baseline_description'] : null) : $cur['baseline_description'];
        $strategic = array_key_exists('strategic_objective', $data) ? ($data['strategic_objective'] !== null ? (string) $data['strategic_objective'] : null) : $cur['strategic_objective'];

        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE `ct_project_objectives` SET title=?, description=?, level=?, baseline_description=?, target_date=?, weight=?, strategic_objective=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sssssdsii', $title, $desc, $level, $baseline, $target, $weight, $strategic, $orgId, $id);
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed');
        }
        CtAudit::log($orgId, $actor, 'objective.update', 'project_objective', $id, array('level' => $cur['level'], 'title' => $cur['title']), array('level' => $level, 'title' => $title), 'project');
        return array('ok' => true, 'error' => null);
    }

    /**
     * Find one objective (tenant-scoped), or null.
     *
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, org_id, project_id, title, description, level, baseline_description, target_date, weight, strategic_objective FROM `ct_project_objectives` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * List objectives of a project (tenant + project scoped), optionally by level.
     *
     * @param  int         $orgId
     * @param  int         $projectId
     * @param  string|null $level
     * @return array<int,array>
     */
    public static function listForProject($orgId, $projectId, $level = null)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $projectId = (int) $projectId;
        if ($level !== null) {
            $level = strtoupper($level);
            $stmt = mysqli_prepare($db, "SELECT id, org_id, project_id, title, level, target_date, weight FROM `ct_project_objectives` WHERE org_id = ? AND project_id = ? AND level = ? ORDER BY id");
            mysqli_stmt_bind_param($stmt, 'iis', $orgId, $projectId, $level);
        } else {
            $stmt = mysqli_prepare($db, "SELECT id, org_id, project_id, title, level, target_date, weight FROM `ct_project_objectives` WHERE org_id = ? AND project_id = ? ORDER BY id");
            mysqli_stmt_bind_param($stmt, 'ii', $orgId, $projectId);
        }
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Delete an objective (tenant-scoped). Audited.
     *
     * @return bool
     */
    public static function delete($orgId, $id, $actor = null)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return false;
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "DELETE FROM `ct_project_objectives` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        if (!mysqli_stmt_execute($stmt) || mysqli_stmt_affected_rows($stmt) < 1) {
            return false;
        }
        CtAudit::log($orgId, $actor, 'objective.delete', 'project_objective', $id, array('title' => $cur['title']), null, 'project');
        return true;
    }

    /**
     * @param  array  $data
     * @param  string $key
     * @return string|null|false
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
    private static function normWeight(array $data)
    {
        if (!array_key_exists('weight', $data) || $data['weight'] === null || $data['weight'] === '') {
            return null;
        }
        if (!is_numeric($data['weight'])) {
            return false;
        }
        $w = (float) $data['weight'];
        return $w < 0 ? false : $w;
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
