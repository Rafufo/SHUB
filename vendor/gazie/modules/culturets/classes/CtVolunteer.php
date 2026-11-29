<?php
/*
 * CulturaETS — volunteers (ETS_SPEC.md).
 * A volunteer profile references an existing anagrafica (person_ref; no person master duplication)
 * and carries occasional flag, active period and skills. Insurance policies are kept as history
 * with validity dates (expiry checks); hours are append-only entries linkable to a project/event;
 * reimbursements follow a status workflow and can link to a project/event. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtVolunteer
{
    const REIMB_STATUSES = array('REQUESTED', 'APPROVED', 'PAID', 'REJECTED');

    /**
     * Create a volunteer profile (references an existing person).
     *
     * @param  int   $orgId
     * @param  int   $personRef
     * @param  array $data  occasional, start_date, end_date, skills (array|string)
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function create($orgId, $personRef, array $data)
    {
        $orgId = (int) $orgId;
        $personRef = (int) $personRef;
        if ($personRef <= 0) {
            return self::err('invalid_person_ref');
        }
        $start = self::date($data, 'start_date');
        $end = self::date($data, 'end_date');
        if ($start === false || $end === false) {
            return self::err('invalid_date');
        }
        if ($start !== null && $end !== null && $end < $start) {
            return self::err('invalid_period');
        }
        $occasional = array_key_exists('occasional', $data) ? (int) (bool) $data['occasional'] : 0;
        $skills = null;
        if (isset($data['skills']) && $data['skills'] !== '') {
            $skills = is_array($data['skills']) ? json_encode(array_values($data['skills'])) : (string) $data['skills'];
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_volunteers` (`org_id`,`person_ref`,`occasional`,`start_date`,`end_date`,`skills`,`created_at`) VALUES (?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiisss', $orgId, $personRef, $occasional, $start, $end, $skills);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    // ---- Insurance ----------------------------------------------------

    /**
     * Add an insurance policy (history). Requires valid_from <= valid_to.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function addInsurance($orgId, $volunteerId, array $data)
    {
        $orgId = (int) $orgId;
        $volunteerId = (int) $volunteerId;
        if (!self::exists($orgId, $volunteerId)) {
            return self::err('volunteer_not_found');
        }
        $from = self::date($data, 'valid_from');
        $to = self::date($data, 'valid_to');
        if ($from === false || $from === null || $to === false || $to === null) {
            return self::err('invalid_date');
        }
        if ($to < $from) {
            return self::err('invalid_period');
        }
        $policy = isset($data['policy_no']) && $data['policy_no'] !== '' ? (string) $data['policy_no'] : null;
        $insurer = isset($data['insurer']) && $data['insurer'] !== '' ? (string) $data['insurer'] : null;
        $doc = isset($data['document_version_id']) && $data['document_version_id'] !== '' ? (int) $data['document_version_id'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_volunteer_insurance` (`org_id`,`volunteer_id`,`policy_no`,`insurer`,`valid_from`,`valid_to`,`document_version_id`,`created_at`) VALUES (?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iissssi', $orgId, $volunteerId, $policy, $insurer, $from, $to, $doc);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Is the volunteer covered by insurance on a given date?
     *
     * @return bool
     */
    public static function isCoveredOn($orgId, $volunteerId, $date)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $volunteerId = (int) $volunteerId;
        $date = mysqli_real_escape_string($db, (string) $date);
        $res = mysqli_query($db, "SELECT 1 FROM ct_volunteer_insurance WHERE org_id=$orgId AND volunteer_id=$volunteerId AND valid_from <= '$date' AND valid_to >= '$date' LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }

    /**
     * Insurance policies of a volunteer (history, newest expiry first).
     *
     * @return array<int,array>
     */
    public static function insuranceHistory($orgId, $volunteerId)
    {
        return self::rows('ct_volunteer_insurance', "org_id=" . (int) $orgId . " AND volunteer_id=" . (int) $volunteerId, 'id, policy_no, insurer, valid_from, valid_to, document_version_id', 'valid_to DESC, id DESC');
    }

    /**
     * Volunteers whose latest insurance has expired (or none) as of a date.
     *
     * @param  int    $orgId
     * @param  string $asOf 'Y-m-d'
     * @return array<int,int> volunteer ids lacking valid coverage on that date
     */
    public static function uninsuredOn($orgId, $asOf)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $asOf = mysqli_real_escape_string($db, (string) $asOf);
        $res = mysqli_query($db, "SELECT v.id FROM ct_volunteers v
            WHERE v.org_id = $orgId AND NOT EXISTS (
                SELECT 1 FROM ct_volunteer_insurance i
                WHERE i.org_id = v.org_id AND i.volunteer_id = v.id AND i.valid_from <= '$asOf' AND i.valid_to >= '$asOf'
            ) ORDER BY v.id");
        $out = array();
        while ($res && ($r = mysqli_fetch_row($res))) {
            $out[] = (int) $r[0];
        }
        return $out;
    }

    // ---- Hours --------------------------------------------------------

    /**
     * Log volunteer hours (append-only). Optionally linked to a project/event.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function logHours($orgId, $volunteerId, array $data)
    {
        $orgId = (int) $orgId;
        $volunteerId = (int) $volunteerId;
        if (!self::exists($orgId, $volunteerId)) {
            return self::err('volunteer_not_found');
        }
        $date = self::date($data, 'activity_date');
        if ($date === false || $date === null) {
            return self::err('invalid_date');
        }
        if (!isset($data['hours']) || !is_numeric($data['hours']) || (float) $data['hours'] <= 0) {
            return self::err('invalid_hours');
        }
        $hours = (float) $data['hours'];
        $projectId = isset($data['project_id']) && $data['project_id'] !== '' ? (int) $data['project_id'] : null;
        $eventId = isset($data['event_id']) && $data['event_id'] !== '' ? (int) $data['event_id'] : null;
        $note = isset($data['note']) && $data['note'] !== '' ? (string) $data['note'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_volunteer_hours` (`org_id`,`volunteer_id`,`activity_date`,`hours`,`project_id`,`event_id`,`note`,`created_at`) VALUES (?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iisdiis', $orgId, $volunteerId, $date, $hours, $projectId, $eventId, $note);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Total logged hours for a volunteer, optionally scoped to a project.
     *
     * @return float
     */
    public static function totalHours($orgId, $volunteerId, $projectId = null)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $volunteerId = (int) $volunteerId;
        $where = "org_id=$orgId AND volunteer_id=$volunteerId";
        if ($projectId !== null) {
            $where .= " AND project_id=" . (int) $projectId;
        }
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT COALESCE(SUM(hours),0) FROM ct_volunteer_hours WHERE $where"));
        return $row ? (float) $row[0] : 0.0;
    }

    // ---- Reimbursements ----------------------------------------------

    /**
     * Request a reimbursement.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function requestReimbursement($orgId, $volunteerId, array $data)
    {
        $orgId = (int) $orgId;
        $volunteerId = (int) $volunteerId;
        if (!self::exists($orgId, $volunteerId)) {
            return self::err('volunteer_not_found');
        }
        $date = self::date($data, 'request_date');
        if ($date === false) {
            return self::err('invalid_date');
        }
        if ($date === null) {
            $date = date('Y-m-d');
        }
        if (!isset($data['amount']) || !is_numeric($data['amount']) || (float) $data['amount'] < 0) {
            return self::err('invalid_amount');
        }
        $amount = (float) $data['amount'];
        $projectId = isset($data['project_id']) && $data['project_id'] !== '' ? (int) $data['project_id'] : null;
        $eventId = isset($data['event_id']) && $data['event_id'] !== '' ? (int) $data['event_id'] : null;
        $note = isset($data['note']) && $data['note'] !== '' ? (string) $data['note'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_volunteer_reimbursements` (`org_id`,`volunteer_id`,`request_date`,`amount`,`status`,`project_id`,`event_id`,`note`,`created_at`) VALUES (?,?,?,?, 'REQUESTED', ?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iisdiis', $orgId, $volunteerId, $date, $amount, $projectId, $eventId, $note);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Transition a reimbursement's status (REQUESTED->APPROVED/REJECTED->PAID).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function setReimbursementStatus($orgId, $id, $status)
    {
        $status = strtoupper((string) $status);
        if (!in_array($status, self::REIMB_STATUSES, true)) {
            return array('ok' => false, 'error' => 'invalid_status');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $row = mysqli_fetch_assoc(mysqli_query($db, "SELECT status FROM ct_volunteer_reimbursements WHERE org_id=$orgId AND id=$id"));
        if (!$row) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $allowed = array(
            'REQUESTED' => array('APPROVED', 'REJECTED'),
            'APPROVED' => array('PAID', 'REJECTED'),
            'REJECTED' => array(),
            'PAID' => array(),
        );
        if (!in_array($status, $allowed[$row['status']], true)) {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $stmt = mysqli_prepare($db, "UPDATE ct_volunteer_reimbursements SET status = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * @return array<int,array>
     */
    public static function reimbursements($orgId, $volunteerId)
    {
        return self::rows('ct_volunteer_reimbursements', "org_id=" . (int) $orgId . " AND volunteer_id=" . (int) $volunteerId, 'id, request_date, amount, status, project_id, event_id', 'id DESC');
    }

    /**
     * @return array|null
     */
    public static function listForOrg($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, person_ref, occasional, start_date, end_date, skills FROM `ct_volunteers` WHERE org_id = " . $orgId . " ORDER BY id DESC");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, person_ref, occasional, start_date, end_date, skills FROM `ct_volunteers` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    // ---- helpers ------------------------------------------------------

    private static function exists($orgId, $id)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_volunteers WHERE org_id=" . (int) $orgId . " AND id=" . (int) $id . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }

    private static function rows($table, $where, $cols, $order)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT $cols FROM `$table` WHERE $where ORDER BY $order");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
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
