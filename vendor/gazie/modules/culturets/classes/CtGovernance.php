<?php
/*
 * CulturaETS — ETS governance (ETS_SPEC.md): bodies, mandates, offices and appointments.
 * Everything is effective-dated so the composition of a body can be reconstructed for any date
 * (historical lookup). Appointments and mandates can reference a document (delibera/verbale) and
 * every create/close operation is audited. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtAudit.php');

class CtGovernance
{
    // ---- Bodies -------------------------------------------------------

    /**
     * @param  int         $orgId
     * @param  array       $data  name(required), body_type, effective_from(required), effective_to
     * @param  string|null $actor
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createBody($orgId, array $data, $actor = null)
    {
        $orgId = (int) $orgId;
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ($name === '') {
            return self::err('missing_name');
        }
        $from = self::date($data, 'effective_from');
        $to = self::date($data, 'effective_to');
        if ($from === false || $from === null) {
            return self::err('invalid_effective_from');
        }
        if ($to === false) {
            return self::err('invalid_effective_to');
        }
        if ($to !== null && $to < $from) {
            return self::err('invalid_period');
        }
        $type = isset($data['body_type']) && $data['body_type'] !== '' ? (string) $data['body_type'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_gov_bodies` (`org_id`,`name`,`body_type`,`effective_from`,`effective_to`,`created_at`) VALUES (?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'issss', $orgId, $name, $type, $from, $to);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        $id = (int) mysqli_insert_id($db);
        CtAudit::log($orgId, $actor, 'governance.body_create', 'gov_body', $id, null, array('name' => $name, 'from' => $from), 'governance');
        return array('ok' => true, 'error' => null, 'id' => $id);
    }

    // ---- Mandates -----------------------------------------------------

    /**
     * @param  int         $orgId
     * @param  int         $bodyId
     * @param  array       $data  start_date(required), end_date, label, document_version_id
     * @param  string|null $actor
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createMandate($orgId, $bodyId, array $data, $actor = null)
    {
        $orgId = (int) $orgId;
        $bodyId = (int) $bodyId;
        if (!self::bodyExists($orgId, $bodyId)) {
            return self::err('body_not_found');
        }
        $start = self::date($data, 'start_date');
        $end = self::date($data, 'end_date');
        if ($start === false || $start === null) {
            return self::err('invalid_start_date');
        }
        if ($end === false) {
            return self::err('invalid_end_date');
        }
        if ($end !== null && $end < $start) {
            return self::err('invalid_period');
        }
        $label = isset($data['label']) && $data['label'] !== '' ? (string) $data['label'] : null;
        $doc = isset($data['document_version_id']) && $data['document_version_id'] !== '' ? (int) $data['document_version_id'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_gov_mandates` (`org_id`,`body_id`,`label`,`start_date`,`end_date`,`document_version_id`,`created_at`) VALUES (?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iisssi', $orgId, $bodyId, $label, $start, $end, $doc);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        $id = (int) mysqli_insert_id($db);
        CtAudit::log($orgId, $actor, 'governance.mandate_create', 'gov_mandate', $id, null, array('body_id' => $bodyId, 'start' => $start), 'governance');
        return array('ok' => true, 'error' => null, 'id' => $id);
    }

    // ---- Appointments (offices) --------------------------------------

    /**
     * Appoint a person to an office in a body, effective-dated. Audited.
     *
     * @param  int         $orgId
     * @param  array       $data  body_id(required), office(required), person_name(required),
     *                            effective_from(required), effective_to, mandate_id, document_version_id
     * @param  string|null $actor
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function appoint($orgId, array $data, $actor = null)
    {
        $orgId = (int) $orgId;
        $bodyId = isset($data['body_id']) ? (int) $data['body_id'] : 0;
        if (!self::bodyExists($orgId, $bodyId)) {
            return self::err('body_not_found');
        }
        $office = isset($data['office']) ? trim((string) $data['office']) : '';
        $person = isset($data['person_name']) ? trim((string) $data['person_name']) : '';
        if ($office === '') {
            return self::err('missing_office');
        }
        if ($person === '') {
            return self::err('missing_person');
        }
        $from = self::date($data, 'effective_from');
        $to = self::date($data, 'effective_to');
        if ($from === false || $from === null) {
            return self::err('invalid_effective_from');
        }
        if ($to === false) {
            return self::err('invalid_effective_to');
        }
        if ($to !== null && $to < $from) {
            return self::err('invalid_period');
        }
        $mandateId = isset($data['mandate_id']) && $data['mandate_id'] !== '' ? (int) $data['mandate_id'] : null;
        if ($mandateId !== null && !self::mandateExists($orgId, $mandateId, $bodyId)) {
            return self::err('mandate_not_found');
        }
        $doc = isset($data['document_version_id']) && $data['document_version_id'] !== '' ? (int) $data['document_version_id'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_gov_appointments` (`org_id`,`body_id`,`mandate_id`,`office`,`person_name`,`effective_from`,`effective_to`,`document_version_id`,`created_at`) VALUES (?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiissssi', $orgId, $bodyId, $mandateId, $office, $person, $from, $to, $doc);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        $id = (int) mysqli_insert_id($db);
        CtAudit::log($orgId, $actor, 'governance.appoint', 'gov_appointment', $id, null, array('office' => $office, 'person' => $person, 'from' => $from), 'governance');
        return array('ok' => true, 'error' => null, 'id' => $id);
    }

    /**
     * Close an appointment on a date (sets effective_to). Audited.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function endAppointment($orgId, $appointmentId, $endDate, $actor = null)
    {
        $orgId = (int) $orgId;
        $appointmentId = (int) $appointmentId;
        $end = self::date(array('d' => $endDate), 'd');
        if ($end === false || $end === null) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        $cur = self::appointment($orgId, $appointmentId);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($end < $cur['effective_from']) {
            return array('ok' => false, 'error' => 'invalid_period');
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "UPDATE `ct_gov_appointments` SET effective_to = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'sii', $end, $orgId, $appointmentId);
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed');
        }
        CtAudit::log($orgId, $actor, 'governance.appointment_end', 'gov_appointment', $appointmentId, array('effective_to' => $cur['effective_to']), array('effective_to' => $end), 'governance');
        return array('ok' => true, 'error' => null);
    }

    /**
     * Appointments in effect on a given date (historical lookup), optionally for one body.
     *
     * @param  int      $orgId
     * @param  string   $date  'Y-m-d'
     * @param  int|null $bodyId
     * @return array<int,array>
     */
    public static function appointmentsAt($orgId, $date, $bodyId = null)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $date = mysqli_real_escape_string($db, (string) $date);
        $where = "org_id = $orgId AND effective_from <= '$date' AND (effective_to IS NULL OR effective_to >= '$date')";
        if ($bodyId !== null) {
            $where .= " AND body_id = " . (int) $bodyId;
        }
        $res = mysqli_query($db, "SELECT id, body_id, mandate_id, office, person_name, effective_from, effective_to, document_version_id FROM `ct_gov_appointments` WHERE $where ORDER BY body_id, office");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return array|null
     */
    public static function appointment($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, body_id, mandate_id, office, person_name, effective_from, effective_to, document_version_id FROM `ct_gov_appointments` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return array<int,array>
     */
    public static function bodies($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, name, body_type, effective_from, effective_to FROM `ct_gov_bodies` WHERE org_id = $orgId ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    // ---- helpers ------------------------------------------------------

    private static function bodyExists($orgId, $bodyId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $bodyId = (int) $bodyId;
        $res = mysqli_query($db, "SELECT 1 FROM ct_gov_bodies WHERE org_id = $orgId AND id = $bodyId LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }

    private static function mandateExists($orgId, $mandateId, $bodyId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $mandateId = (int) $mandateId;
        $bodyId = (int) $bodyId;
        $res = mysqli_query($db, "SELECT 1 FROM ct_gov_mandates WHERE org_id = $orgId AND id = $mandateId AND body_id = $bodyId LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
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
     * @param  string $code
     * @return array
     */
    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
