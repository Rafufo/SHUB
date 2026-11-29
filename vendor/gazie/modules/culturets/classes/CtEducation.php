<?php
/*
 * CulturaETS — education activities + school/group bookings (CULTURA_SPEC.md, PROJECT_IMPACT.md).
 * An education activity records target audience/school level/operator/materials and integrates with
 * an event and/or project; it may link a survey template as its evaluation instrument. Groups and
 * schools are booked onto an activity (participants, date, status). Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtEducation
{
    const GROUP_TYPES = array('SCHOOL', 'GROUP');
    const BOOKING_STATUSES = array('REQUESTED', 'CONFIRMED', 'CANCELLED', 'DONE');

    /**
     * @param  int   $orgId
     * @param  array $data  title(required), target_audience, school_level, operator, materials(array|string),
     *                       event_id, project_id, survey_template_id
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createActivity($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return self::err('missing_title');
        }
        $materials = null;
        if (isset($data['materials']) && $data['materials'] !== '') {
            $materials = is_array($data['materials']) ? json_encode(array_values($data['materials'])) : (string) $data['materials'];
        }
        $target = self::s($data, 'target_audience');
        $level = self::s($data, 'school_level');
        $operator = self::s($data, 'operator');
        $eventId = self::intOrNull($data, 'event_id');
        $projectId = self::intOrNull($data, 'project_id');
        $surveyId = self::intOrNull($data, 'survey_template_id');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_education_activities` (`org_id`,`title`,`target_audience`,`school_level`,`operator`,`materials`,`event_id`,`project_id`,`survey_template_id`,`created_at`) VALUES (?,?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'isssssiii', $orgId, $title, $target, $level, $operator, $materials, $eventId, $projectId, $surveyId);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Link/replace the evaluation survey template of an activity.
     *
     * @return bool
     */
    public static function linkEvaluation($orgId, $activityId, $surveyTemplateId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $activityId = (int) $activityId;
        $sid = ($surveyTemplateId !== null && $surveyTemplateId !== '') ? (int) $surveyTemplateId : null;
        $stmt = mysqli_prepare($db, "UPDATE ct_education_activities SET survey_template_id = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'iii', $sid, $orgId, $activityId);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0;
    }

    /**
     * Book a school/group onto an activity.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function book($orgId, $activityId, array $data)
    {
        $orgId = (int) $orgId;
        $activityId = (int) $activityId;
        if (!self::activityExists($orgId, $activityId)) {
            return self::err('activity_not_found');
        }
        $name = isset($data['group_name']) ? trim((string) $data['group_name']) : '';
        if ($name === '') {
            return self::err('missing_group_name');
        }
        $type = isset($data['group_type']) ? strtoupper((string) $data['group_type']) : 'SCHOOL';
        if (!in_array($type, self::GROUP_TYPES, true)) {
            return self::err('invalid_group_type');
        }
        $date = self::date($data, 'booking_date');
        if ($date === false || $date === null) {
            return self::err('invalid_date');
        }
        if (!isset($data['participants']) || !is_numeric($data['participants']) || (int) $data['participants'] <= 0) {
            return self::err('invalid_participants');
        }
        $participants = (int) $data['participants'];
        $contact = self::intOrNull($data, 'contact_ref');
        $note = self::s($data, 'note');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_group_bookings` (`org_id`,`activity_id`,`group_name`,`group_type`,`contact_ref`,`booking_date`,`participants`,`status`,`note`,`created_at`) VALUES (?,?,?,?,?,?,?, 'REQUESTED', ?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iissisis', $orgId, $activityId, $name, $type, $contact, $date, $participants, $note);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * @return array{ok:bool,error:?string}
     */
    public static function setBookingStatus($orgId, $bookingId, $status)
    {
        $status = strtoupper((string) $status);
        if (!in_array($status, self::BOOKING_STATUSES, true)) {
            return array('ok' => false, 'error' => 'invalid_status');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $bookingId = (int) $bookingId;
        $res = mysqli_query($db, "SELECT status FROM ct_group_bookings WHERE org_id=$orgId AND id=$bookingId");
        if (!$res || mysqli_num_rows($res) === 0) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $stmt = mysqli_prepare($db, "UPDATE ct_group_bookings SET status = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $bookingId);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Confirmed participants across bookings of an activity.
     *
     * @return int
     */
    public static function confirmedParticipants($orgId, $activityId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $activityId = (int) $activityId;
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT COALESCE(SUM(participants),0) FROM ct_group_bookings WHERE org_id=$orgId AND activity_id=$activityId AND status IN ('CONFIRMED','DONE')"));
        return $row ? (int) $row[0] : 0;
    }

    /**
     * @return array|null
     */
    public static function findActivity($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, title, target_audience, school_level, operator, materials, event_id, project_id, survey_template_id FROM ct_education_activities WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return array<int,array>
     */
    public static function bookings($orgId, $activityId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $activityId = (int) $activityId;
        $res = mysqli_query($db, "SELECT id, group_name, group_type, contact_ref, booking_date, participants, status FROM ct_group_bookings WHERE org_id=$orgId AND activity_id=$activityId ORDER BY booking_date, id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    // ---- helpers ------------------------------------------------------

    private static function activityExists($orgId, $id)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_education_activities WHERE org_id=" . (int) $orgId . " AND id=" . (int) $id . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }

    private static function intOrNull(array $data, $key)
    {
        return (isset($data[$key]) && $data[$key] !== '' && $data[$key] !== null) ? (int) $data[$key] : null;
    }

    private static function s(array $data, $key)
    {
        return (isset($data[$key]) && $data[$key] !== '') ? (string) $data[$key] : null;
    }

    private static function date(array $data, $key)
    {
        if (!isset($data[$key]) || trim((string) $data[$key]) === '') {
            return null;
        }
        $v = trim((string) $data[$key]);
        $d = DateTime::createFromFormat('Y-m-d', $v);
        return ($d && $d->format('Y-m-d') === $v) ? $v : false;
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
