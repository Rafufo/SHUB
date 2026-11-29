<?php
/*
 * CulturaETS — project indicators (PROJECT_IMPACT.md).
 * Indicators define how a project's objectives are measured: type, category, unit, baseline,
 * target (point or range), direction, calculation/collection method, source, frequency, owner,
 * weight and confidence rule. Tenant + project scoped; optional link to an objective in the same
 * project. Deterministic validation with edge cases (direction/range/type/dates/numbers).
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtProject.php');
require_once(__DIR__ . '/CtObjective.php');

class CtIndicator
{
    const TYPES = array('INPUT', 'OUTPUT', 'OUTCOME', 'IMPACT');
    const DIRECTIONS = array('HIGHER_IS_BETTER', 'LOWER_IS_BETTER', 'TARGET_RANGE');

    /**
     * Create an indicator. Returns [ok,error,id].
     *
     * @param  int   $orgId
     * @param  int   $projectId
     * @param  array $data
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function create($orgId, $projectId, array $data)
    {
        $orgId = (int) $orgId;
        $projectId = (int) $projectId;
        if (!CtProject::find($orgId, $projectId)) {
            return self::err('project_not_found');
        }
        $v = self::validate($orgId, $projectId, $data, null);
        if ($v['error'] !== null) {
            return self::err($v['error']);
        }
        $f = $v['fields'];

        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_indicators`
            (`org_id`,`project_id`,`objective_id`,`name`,`type`,`category`,`unit`,`baseline_value`,`baseline_date`,`target_value`,`target_min`,`target_max`,`target_date`,`direction`,`calculation_method`,`source`,`collection_method`,`frequency`,`owner`,`weight`,`confidence_rule`,`created_at`)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param(
            $stmt,
            'iiissssdsdddsssssssds',
            $orgId,
            $projectId,
            $f['objective_id'],
            $f['name'],
            $f['type'],
            $f['category'],
            $f['unit'],
            $f['baseline_value'],
            $f['baseline_date'],
            $f['target_value'],
            $f['target_min'],
            $f['target_max'],
            $f['target_date'],
            $f['direction'],
            $f['calculation_method'],
            $f['source'],
            $f['collection_method'],
            $f['frequency'],
            $f['owner'],
            $f['weight'],
            $f['confidence_rule']
        );
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Update an indicator (tenant-scoped).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function update($orgId, $id, array $data)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $merged = array_merge($cur, $data);
        $v = self::validate((int) $orgId, (int) $cur['project_id'], $merged, $cur);
        if ($v['error'] !== null) {
            return array('ok' => false, 'error' => $v['error']);
        }
        $f = $v['fields'];

        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE `ct_indicators` SET objective_id=?, name=?, type=?, category=?, unit=?, baseline_value=?, baseline_date=?, target_value=?, target_min=?, target_max=?, target_date=?, direction=?, calculation_method=?, source=?, collection_method=?, frequency=?, owner=?, weight=?, confidence_rule=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param(
            $stmt,
            'issssdsdddsssssssdsii',
            $f['objective_id'],
            $f['name'],
            $f['type'],
            $f['category'],
            $f['unit'],
            $f['baseline_value'],
            $f['baseline_date'],
            $f['target_value'],
            $f['target_min'],
            $f['target_max'],
            $f['target_date'],
            $f['direction'],
            $f['calculation_method'],
            $f['source'],
            $f['collection_method'],
            $f['frequency'],
            $f['owner'],
            $f['weight'],
            $f['confidence_rule'],
            $orgId,
            $id
        );
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed');
        }
        return array('ok' => true, 'error' => null);
    }

    /**
     * Find one indicator (tenant-scoped), or null.
     *
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT * FROM `ct_indicators` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * List indicators of a project (tenant + project scoped).
     *
     * @return array<int,array>
     */
    public static function listForProject($orgId, $projectId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $projectId = (int) $projectId;
        $stmt = mysqli_prepare($db, "SELECT id, name, type, unit, direction, target_value, target_min, target_max, objective_id FROM `ct_indicators` WHERE org_id = ? AND project_id = ? ORDER BY id");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $projectId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Delete an indicator (tenant-scoped).
     *
     * @return bool
     */
    public static function delete($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "DELETE FROM `ct_indicators` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0;
    }

    /**
     * Validate + normalize the indicator fields. Returns ['error'=>?string,'fields'=>array].
     *
     * @param  int        $orgId
     * @param  int        $projectId
     * @param  array      $data
     * @param  array|null $cur
     * @return array
     */
    private static function validate($orgId, $projectId, array $data, $cur)
    {
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ($name === '') {
            return array('error' => 'missing_name', 'fields' => array());
        }
        $type = isset($data['type']) ? strtoupper((string) $data['type']) : '';
        if (!in_array($type, self::TYPES, true)) {
            return array('error' => 'invalid_type', 'fields' => array());
        }
        $direction = isset($data['direction']) ? strtoupper((string) $data['direction']) : '';
        if (!in_array($direction, self::DIRECTIONS, true)) {
            return array('error' => 'invalid_direction', 'fields' => array());
        }

        $baseline = self::num($data, 'baseline_value');
        $targetVal = self::num($data, 'target_value');
        $targetMin = self::num($data, 'target_min');
        $targetMax = self::num($data, 'target_max');
        if ($baseline === false || $targetVal === false || $targetMin === false || $targetMax === false) {
            return array('error' => 'invalid_number', 'fields' => array());
        }
        $weight = self::num($data, 'weight');
        if ($weight === false || ($weight !== null && $weight < 0)) {
            return array('error' => 'invalid_weight', 'fields' => array());
        }

        // Direction-specific target rules.
        if ($direction === 'TARGET_RANGE') {
            if ($targetMin === null || $targetMax === null) {
                return array('error' => 'range_bounds_required', 'fields' => array());
            }
            if ($targetMin > $targetMax) {
                return array('error' => 'invalid_range', 'fields' => array());
            }
        } else {
            if ($targetVal === null) {
                return array('error' => 'target_required', 'fields' => array());
            }
        }

        $baselineDate = self::date($data, 'baseline_date');
        $targetDate = self::date($data, 'target_date');
        if ($baselineDate === false || $targetDate === false) {
            return array('error' => 'invalid_date', 'fields' => array());
        }

        // Optional objective must belong to the same project/tenant.
        $objectiveId = null;
        if (isset($data['objective_id']) && $data['objective_id'] !== null && $data['objective_id'] !== '') {
            $objectiveId = (int) $data['objective_id'];
            $obj = CtObjective::find($orgId, $objectiveId);
            if (!$obj || (int) $obj['project_id'] !== (int) $projectId) {
                return array('error' => 'objective_mismatch', 'fields' => array());
            }
        }

        return array('error' => null, 'fields' => array(
            'objective_id' => $objectiveId,
            'name' => $name,
            'type' => $type,
            'category' => self::str($data, 'category'),
            'unit' => self::str($data, 'unit'),
            'baseline_value' => $baseline,
            'baseline_date' => $baselineDate,
            'target_value' => $direction === 'TARGET_RANGE' ? null : $targetVal,
            'target_min' => $direction === 'TARGET_RANGE' ? $targetMin : null,
            'target_max' => $direction === 'TARGET_RANGE' ? $targetMax : null,
            'target_date' => $targetDate,
            'direction' => $direction,
            'calculation_method' => self::str($data, 'calculation_method'),
            'source' => self::str($data, 'source'),
            'collection_method' => self::str($data, 'collection_method'),
            'frequency' => self::str($data, 'frequency'),
            'owner' => self::str($data, 'owner'),
            'weight' => $weight,
            'confidence_rule' => self::str($data, 'confidence_rule'),
        ));
    }

    /**
     * @return float|null|false
     */
    private static function num(array $data, $key)
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return null;
        }
        if (!is_numeric($data[$key])) {
            return false;
        }
        return (float) $data[$key];
    }

    /**
     * @return string|null|false
     */
    private static function date(array $data, $key)
    {
        if (!isset($data[$key]) || trim((string) $data[$key]) === '') {
            return null;
        }
        $v = trim((string) $data[$key]);
        $d = DateTime::createFromFormat('Y-m-d', $v);
        return ($d && $d->format('Y-m-d') === $v) ? $v : false;
    }

    /**
     * @return string|null
     */
    private static function str(array $data, $key)
    {
        return (isset($data[$key]) && $data[$key] !== '') ? (string) $data[$key] : null;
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
