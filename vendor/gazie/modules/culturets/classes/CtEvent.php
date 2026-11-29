<?php
/*
 * CulturaETS — events/activities (PROJECT_IMPACT.md, PRODUCT_SPEC.md).
 * An event records dates, location, capacity, planned/actual participants (with first-time/
 * returning/local breakdown), cost and revenue, staff/volunteers. It can OPTIONALLY be an
 * activity of a project (project_id) and can contribute to a project indicator (a contribution
 * is recorded as an immutable measurement whose activity_id is the event). Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtProject.php');
require_once(__DIR__ . '/CtIndicator.php');
require_once(__DIR__ . '/CtMeasurement.php');

class CtEvent
{
    /** Non-negative integer count fields. */
    private static $counts = array('capacity', 'planned_participants', 'actual_participants', 'first_time', 'returning', 'local_participants', 'staff_count', 'volunteers_count');
    /** Non-negative decimal fields. */
    private static $money = array('cost', 'revenue');

    /**
     * Create an event. Returns [ok,error,id].
     *
     * @param  int   $orgId
     * @param  array $data
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function create($orgId, array $data)
    {
        $orgId = (int) $orgId;
        if ($orgId <= 0) {
            return self::err('invalid_org');
        }
        $v = self::normalize($orgId, $data, null);
        if ($v['error'] !== null) {
            return self::err($v['error']);
        }
        $f = $v['fields'];
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_events`
            (`org_id`,`project_id`,`title`,`start_date`,`end_date`,`location`,`capacity`,`planned_participants`,`actual_participants`,`first_time`,`returning`,`local_participants`,`cost`,`revenue`,`staff_count`,`volunteers_count`,`notes`,`created_at`)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param(
            $stmt,
            'iissssiiiiiiddiis',
            $orgId,
            $f['project_id'],
            $f['title'],
            $f['start_date'],
            $f['end_date'],
            $f['location'],
            $f['capacity'],
            $f['planned_participants'],
            $f['actual_participants'],
            $f['first_time'],
            $f['returning'],
            $f['local_participants'],
            $f['cost'],
            $f['revenue'],
            $f['staff_count'],
            $f['volunteers_count'],
            $f['notes']
        );
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Update an event (tenant-scoped).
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
        $v = self::normalize((int) $orgId, $merged, $cur);
        if ($v['error'] !== null) {
            return array('ok' => false, 'error' => $v['error']);
        }
        $f = $v['fields'];
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE `ct_events` SET project_id=?, title=?, start_date=?, end_date=?, location=?, capacity=?, planned_participants=?, actual_participants=?, first_time=?, returning=?, local_participants=?, cost=?, revenue=?, staff_count=?, volunteers_count=?, notes=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param(
            $stmt,
            'issssiiiiiiddiisii',
            $f['project_id'],
            $f['title'],
            $f['start_date'],
            $f['end_date'],
            $f['location'],
            $f['capacity'],
            $f['planned_participants'],
            $f['actual_participants'],
            $f['first_time'],
            $f['returning'],
            $f['local_participants'],
            $f['cost'],
            $f['revenue'],
            $f['staff_count'],
            $f['volunteers_count'],
            $f['notes'],
            $orgId,
            $id
        );
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed');
        }
        return array('ok' => true, 'error' => null);
    }

    /**
     * Record this event's contribution to a project indicator (immutable measurement).
     *
     * @param  int   $orgId
     * @param  int   $eventId
     * @param  int   $indicatorId
     * @param  array $measurementData  measured_at, value, ... (see CtMeasurement)
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function contributeToIndicator($orgId, $eventId, $indicatorId, array $measurementData)
    {
        if (!self::find($orgId, $eventId)) {
            return array('ok' => false, 'error' => 'event_not_found', 'id' => 0);
        }
        $measurementData['activity_id'] = (int) $eventId;
        return CtMeasurement::record($orgId, $indicatorId, $measurementData);
    }

    /**
     * Measurements contributed by this event (activity contributions).
     *
     * @return array<int,array>
     */
    public static function contributions($orgId, $eventId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $eventId = (int) $eventId;
        $stmt = mysqli_prepare($db, "SELECT id, indicator_id, measured_at, value, confidence FROM `ct_measurements` WHERE org_id = ? AND activity_id = ? ORDER BY measured_at, id");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $eventId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT * FROM `ct_events` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return array<int,array>
     */
    public static function listForOrg($orgId)
    {
        return self::listWhere("org_id = " . (int) $orgId);
    }

    /**
     * @return array<int,array>
     */
    public static function listForProject($orgId, $projectId)
    {
        return self::listWhere("org_id = " . (int) $orgId . " AND project_id = " . (int) $projectId);
    }

    /**
     * @return bool
     */
    public static function delete($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "DELETE FROM `ct_events` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0;
    }

    /**
     * @param  string $where
     * @return array<int,array>
     */
    private static function listWhere($where)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT id, org_id, project_id, title, start_date, end_date, location, capacity, actual_participants, cost, revenue FROM `ct_events` WHERE $where ORDER BY start_date DESC, id DESC");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Validate + normalize event fields.
     *
     * @param  int        $orgId
     * @param  array      $data
     * @param  array|null $cur
     * @return array{error:?string,fields:array}
     */
    private static function normalize($orgId, array $data, $cur)
    {
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return array('error' => 'missing_title', 'fields' => array());
        }
        $start = self::date($data, 'start_date');
        if ($start === false || $start === null) {
            return array('error' => 'invalid_start_date', 'fields' => array());
        }
        $end = self::date($data, 'end_date');
        if ($end === false) {
            return array('error' => 'invalid_end_date', 'fields' => array());
        }
        if ($end !== null && $end < $start) {
            return array('error' => 'invalid_period', 'fields' => array());
        }
        $fields = array(
            'title' => $title,
            'start_date' => $start,
            'end_date' => $end,
            'location' => self::str($data, 'location'),
            'notes' => self::str($data, 'notes'),
        );
        foreach (self::$counts as $c) {
            $n = self::intNonNeg($data, $c);
            if ($n === false) {
                return array('error' => 'invalid_' . $c, 'fields' => array());
            }
            $fields[$c] = $n;
        }
        foreach (self::$money as $m) {
            $n = self::decNonNeg($data, $m);
            if ($n === false) {
                return array('error' => 'invalid_' . $m, 'fields' => array());
            }
            $fields[$m] = $n;
        }
        // Optional project link within the same tenant.
        $projectId = null;
        if (isset($data['project_id']) && $data['project_id'] !== null && $data['project_id'] !== '') {
            $projectId = (int) $data['project_id'];
            if (!CtProject::find($orgId, $projectId)) {
                return array('error' => 'project_not_found', 'fields' => array());
            }
        }
        $fields['project_id'] = $projectId;
        return array('error' => null, 'fields' => $fields);
    }

    /**
     * @return int|null|false
     */
    private static function intNonNeg(array $data, $key)
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return null;
        }
        if (!is_numeric($data[$key]) || (int) $data[$key] != $data[$key] || (int) $data[$key] < 0) {
            return false;
        }
        return (int) $data[$key];
    }

    /**
     * @return float|null|false
     */
    private static function decNonNeg(array $data, $key)
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return null;
        }
        if (!is_numeric($data[$key]) || (float) $data[$key] < 0) {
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
