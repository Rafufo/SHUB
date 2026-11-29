<?php
/*
 * CulturaETS — sponsorship/partnership agreements + value tracking (CULTURA_SPEC.md).
 * An agreement references an existing anagrafica partner (CRM reuse), tracks cash and in-kind
 * value, may link to a project and a contract document, and has a validity period with
 * expiry/renewal handling. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtPartnership
{
    const TYPES = array('SPONSORSHIP', 'PARTNERSHIP');
    const VALUE_TYPES = array('CASH', 'IN_KIND', 'MIXED');
    const STATUSES = array('ACTIVE', 'EXPIRED', 'RENEWED', 'TERMINATED');

    /**
     * @param  int   $orgId
     * @param  array $data  partner_ref(required), title(required), type, value_type, cash_value,
     *                       inkind_value, inkind_description, project_id, contract_document_version_id,
     *                       start_date, end_date
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function create($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $partner = isset($data['partner_ref']) ? (int) $data['partner_ref'] : 0;
        if ($partner <= 0) {
            return self::err('invalid_partner_ref');
        }
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return self::err('missing_title');
        }
        $type = isset($data['type']) ? strtoupper((string) $data['type']) : 'PARTNERSHIP';
        if (!in_array($type, self::TYPES, true)) {
            return self::err('invalid_type');
        }
        $valueType = isset($data['value_type']) ? strtoupper((string) $data['value_type']) : 'CASH';
        if (!in_array($valueType, self::VALUE_TYPES, true)) {
            return self::err('invalid_value_type');
        }
        $cash = self::money($data, 'cash_value');
        $inkind = self::money($data, 'inkind_value');
        if ($cash === false || $inkind === false) {
            return self::err('invalid_amount');
        }
        $cash = $cash === null ? 0.0 : $cash;
        $inkind = $inkind === null ? 0.0 : $inkind;
        $start = self::date($data, 'start_date');
        $end = self::date($data, 'end_date');
        if ($start === false || $end === false) {
            return self::err('invalid_date');
        }
        if ($start !== null && $end !== null && $end < $start) {
            return self::err('invalid_period');
        }
        $inkindDesc = self::s($data, 'inkind_description');
        $projectId = self::intOrNull($data, 'project_id');
        $contract = self::intOrNull($data, 'contract_document_version_id');
        $renewedFrom = self::intOrNull($data, 'renewed_from_id');

        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_partnership_agreements` (`org_id`,`partner_ref`,`title`,`type`,`value_type`,`cash_value`,`inkind_value`,`inkind_description`,`project_id`,`contract_document_version_id`,`start_date`,`end_date`,`status`,`renewed_from_id`,`created_at`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?, 'ACTIVE', ?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iisssddsiissi', $orgId, $partner, $title, $type, $valueType, $cash, $inkind, $inkindDesc, $projectId, $contract, $start, $end, $renewedFrom);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Renew an agreement: create a successor linked via renewed_from_id and mark the old one RENEWED.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function renew($orgId, $id, array $newData)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return self::err('not_found');
        }
        if ($cur['status'] === 'RENEWED') {
            return self::err('already_renewed');
        }
        // Carry forward defaults from the current agreement, overridden by $newData.
        $base = array(
            'partner_ref' => $cur['partner_ref'],
            'title' => $cur['title'],
            'type' => $cur['type'],
            'value_type' => $cur['value_type'],
            'cash_value' => $cur['cash_value'],
            'inkind_value' => $cur['inkind_value'],
            'inkind_description' => $cur['inkind_description'],
            'project_id' => $cur['project_id'],
        );
        $merged = array_merge($base, $newData, array('renewed_from_id' => (int) $id));
        $created = self::create($orgId, $merged);
        if (!$created['ok']) {
            return $created;
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        mysqli_query($db, "UPDATE ct_partnership_agreements SET status='RENEWED' WHERE org_id=$orgId AND id=$id");
        return $created;
    }

    /**
     * Mark agreement status.
     *
     * @return bool
     */
    public static function setStatus($orgId, $id, $status)
    {
        $status = strtoupper((string) $status);
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE ct_partnership_agreements SET status=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0;
    }

    /**
     * Total value (cash + in-kind) of an agreement.
     *
     * @return float
     */
    public static function totalValue($orgId, $id)
    {
        $a = self::find($orgId, $id);
        return $a ? round((float) $a['cash_value'] + (float) $a['inkind_value'], 2) : 0.0;
    }

    /**
     * Active agreements expiring on/before a date (or already expired), for renewal alerts.
     *
     * @return array<int,array>
     */
    public static function expiringBy($orgId, $date)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $date = mysqli_real_escape_string($db, (string) $date);
        $res = mysqli_query($db, "SELECT id, partner_ref, title, end_date FROM ct_partnership_agreements WHERE org_id=$orgId AND status='ACTIVE' AND end_date IS NOT NULL AND end_date <= '$date' ORDER BY end_date");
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
        $stmt = mysqli_prepare($db, "SELECT id, partner_ref, title, type, value_type, cash_value, inkind_value, inkind_description, project_id, contract_document_version_id, start_date, end_date, status, renewed_from_id FROM ct_partnership_agreements WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    // ---- helpers ------------------------------------------------------

    private static function money(array $data, $key)
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return null;
        }
        if (!is_numeric($data[$key]) || (float) $data[$key] < 0) {
            return false;
        }
        return (float) $data[$key];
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
