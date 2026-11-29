<?php
/*
 * CulturaETS — funding opportunities + applications (CULTURA_SPEC.md).
 * Opportunities carry funder/deadline/requirements/amount/cofinance/status. Applications link an
 * opportunity to a project, hold requested + cofinance amounts and a status workflow, and can carry
 * documents and partners (partners reference existing anagrafiche). Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtFunding
{
    const OPP_STATUSES = array('OPEN', 'CLOSED');
    const APP_STATUSES = array('DRAFT', 'SUBMITTED', 'GRANTED', 'REJECTED');

    // ---- Opportunities ------------------------------------------------

    /**
     * @param  int   $orgId
     * @param  array $data  title(required), funder, deadline, requirements, amount_available, cofinance_pct, source_url
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createOpportunity($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return self::err('missing_title');
        }
        $deadline = self::date($data, 'deadline');
        if ($deadline === false) {
            return self::err('invalid_deadline');
        }
        $amount = self::money($data, 'amount_available');
        if ($amount === false) {
            return self::err('invalid_amount');
        }
        $cofin = self::money($data, 'cofinance_pct');
        if ($cofin === false || ($cofin !== null && $cofin > 100)) {
            return self::err('invalid_cofinance');
        }
        $funder = self::s($data, 'funder');
        $req = self::s($data, 'requirements');
        $url = self::s($data, 'source_url');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_funding_opportunities` (`org_id`,`title`,`funder`,`deadline`,`requirements`,`amount_available`,`cofinance_pct`,`status`,`source_url`,`created_at`) VALUES (?,?,?,?,?,?,?, 'OPEN', ?,NOW())");
        mysqli_stmt_bind_param($stmt, 'issssdds', $orgId, $title, $funder, $deadline, $req, $amount, $cofin, $url);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * @return array|null
     */
    public static function findOpportunity($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, title, funder, deadline, requirements, amount_available, cofinance_pct, status, source_url FROM ct_funding_opportunities WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return bool
     */
    public static function setOpportunityStatus($orgId, $id, $status)
    {
        $status = strtoupper((string) $status);
        if (!in_array($status, self::OPP_STATUSES, true)) {
            return false;
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE ct_funding_opportunities SET status=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0;
    }

    // ---- Applications -------------------------------------------------

    /**
     * Create an application against an opportunity, optionally linked to a project.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function apply($orgId, $opportunityId, array $data)
    {
        $orgId = (int) $orgId;
        $opportunityId = (int) $opportunityId;
        if (!self::findOpportunity($orgId, $opportunityId)) {
            return self::err('opportunity_not_found');
        }
        $requested = self::money($data, 'requested_amount');
        $cofin = self::money($data, 'cofinance_amount');
        if ($requested === false || $cofin === false) {
            return self::err('invalid_amount');
        }
        $projectId = self::intOrNull($data, 'project_id');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_funding_applications` (`org_id`,`opportunity_id`,`project_id`,`requested_amount`,`cofinance_amount`,`status`,`created_at`) VALUES (?,?,?,?,?, 'DRAFT', NOW())");
        mysqli_stmt_bind_param($stmt, 'iiidd', $orgId, $opportunityId, $projectId, $requested, $cofin);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Advance the application status (DRAFT->SUBMITTED->GRANTED/REJECTED).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function setApplicationStatus($orgId, $id, $status, $date = null)
    {
        $status = strtoupper((string) $status);
        if (!in_array($status, self::APP_STATUSES, true)) {
            return array('ok' => false, 'error' => 'invalid_status');
        }
        $cur = self::findApplication($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $allowed = array(
            'DRAFT' => array('SUBMITTED'),
            'SUBMITTED' => array('GRANTED', 'REJECTED'),
            'GRANTED' => array(),
            'REJECTED' => array(),
        );
        if (!in_array($status, $allowed[$cur['status']], true)) {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $d = ($date === null || $date === '') ? date('Y-m-d') : self::date(array('d' => $date), 'd');
        if ($d === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        if ($status === 'SUBMITTED') {
            $stmt = mysqli_prepare($db, "UPDATE ct_funding_applications SET status=?, submitted_at=? WHERE org_id=? AND id=?");
        } else {
            $stmt = mysqli_prepare($db, "UPDATE ct_funding_applications SET status=?, decision_at=? WHERE org_id=? AND id=?");
        }
        mysqli_stmt_bind_param($stmt, 'ssii', $status, $d, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * @return array|null
     */
    public static function findApplication($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, opportunity_id, project_id, requested_amount, cofinance_amount, status, submitted_at, decision_at FROM ct_funding_applications WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    // ---- Documents / partners ----------------------------------------

    /**
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function attachDocument($orgId, $applicationId, $documentVersionId, $kind = null)
    {
        if (!self::findApplication($orgId, $applicationId)) {
            return self::err('application_not_found');
        }
        $doc = (int) $documentVersionId;
        if ($doc <= 0) {
            return self::err('invalid_document');
        }
        return self::insertChild('ct_funding_app_documents', $orgId, $applicationId, array('document_version_id' => $doc, 'kind' => $kind));
    }

    /**
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function addPartner($orgId, $applicationId, $partnerRef, $role = null)
    {
        if (!self::findApplication($orgId, $applicationId)) {
            return self::err('application_not_found');
        }
        $ref = (int) $partnerRef;
        if ($ref <= 0) {
            return self::err('invalid_partner_ref');
        }
        return self::insertChild('ct_funding_app_partners', $orgId, $applicationId, array('partner_ref' => $ref, 'role' => $role));
    }

    /**
     * @return array<int,array>
     */
    public static function documents($orgId, $applicationId)
    {
        return self::children('ct_funding_app_documents', 'document_version_id, kind', $orgId, $applicationId);
    }

    /**
     * @return array<int,array>
     */
    public static function partners($orgId, $applicationId)
    {
        return self::children('ct_funding_app_partners', 'partner_ref, role', $orgId, $applicationId);
    }

    // ---- helpers ------------------------------------------------------

    private static function insertChild($table, $orgId, $appId, array $fields)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $appId = (int) $appId;
        if ($table === 'ct_funding_app_documents') {
            $doc = (int) $fields['document_version_id'];
            $kind = isset($fields['kind']) && $fields['kind'] !== '' ? (string) $fields['kind'] : null;
            $stmt = mysqli_prepare($db, "INSERT INTO `ct_funding_app_documents` (`org_id`,`application_id`,`document_version_id`,`kind`,`created_at`) VALUES (?,?,?,?,NOW())");
            mysqli_stmt_bind_param($stmt, 'iiis', $orgId, $appId, $doc, $kind);
        } else {
            $ref = (int) $fields['partner_ref'];
            $role = isset($fields['role']) && $fields['role'] !== '' ? (string) $fields['role'] : null;
            $stmt = mysqli_prepare($db, "INSERT INTO `ct_funding_app_partners` (`org_id`,`application_id`,`partner_ref`,`role`,`created_at`) VALUES (?,?,?,?,NOW())");
            mysqli_stmt_bind_param($stmt, 'iiis', $orgId, $appId, $ref, $role);
        }
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    private static function children($table, $cols, $orgId, $appId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $appId = (int) $appId;
        $res = mysqli_query($db, "SELECT id, $cols FROM `$table` WHERE org_id=$orgId AND application_id=$appId ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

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
