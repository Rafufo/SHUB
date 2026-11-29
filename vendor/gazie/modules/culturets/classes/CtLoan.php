<?php
/*
 * CulturaETS — loans + condition reports (MUSEUM_SPEC.md).
 * A loan tracks borrower, dates, insurance and contract document, with a workflow
 * REQUESTED -> OUT -> RETURNED (or CANCELLED). Checkout/checkin require an OUT/IN condition report.
 * All state transitions are audited. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtAudit.php');

class CtLoan
{
    /**
     * @param  int   $orgId
     * @param  int   $recordId
     * @param  array $data  borrower(required), due_date, insurance_value, insurance_policy, contract_document_version_id
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function create($orgId, $recordId, array $data, $actor = null)
    {
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        if (!self::recordExists($orgId, $recordId)) {
            return self::err('record_not_found');
        }
        $borrower = isset($data['borrower']) ? trim((string) $data['borrower']) : '';
        if ($borrower === '') {
            return self::err('missing_borrower');
        }
        $due = self::date($data, 'due_date');
        if ($due === false) {
            return self::err('invalid_date');
        }
        $insVal = self::money($data, 'insurance_value');
        if ($insVal === false) {
            return self::err('invalid_insurance_value');
        }
        $insPolicy = self::s($data, 'insurance_policy');
        $contract = self::intOrNull($data, 'contract_document_version_id');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_loans` (`org_id`,`record_id`,`borrower`,`due_date`,`insurance_value`,`insurance_policy`,`contract_document_version_id`,`status`,`created_at`) VALUES (?,?,?,?,?,?,?, 'REQUESTED', NOW())");
        mysqli_stmt_bind_param($stmt, 'iissdsi', $orgId, $recordId, $borrower, $due, $insVal, $insPolicy, $contract);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        $id = (int) mysqli_insert_id($db);
        CtAudit::log($orgId, $actor, 'loan.create', 'loan', $id, null, array('borrower' => $borrower, 'record_id' => $recordId), 'museum');
        return array('ok' => true, 'error' => null, 'id' => $id);
    }

    /**
     * Check out a requested loan; requires an OUT condition report. Audited.
     *
     * @param  array $conditionReport  report_date, condition_summary, document_version_id
     * @return array{ok:bool,error:?string}
     */
    public static function checkout($orgId, $loanId, array $conditionReport, $outDate = null, $actor = null)
    {
        $loan = self::find($orgId, $loanId);
        if (!$loan) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($loan['status'] !== 'REQUESTED') {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $out = ($outDate === null || $outDate === '') ? date('Y-m-d') : self::date(array('d' => $outDate), 'd');
        if ($out === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        $rep = self::addConditionReport($orgId, $loanId, 'OUT', $conditionReport);
        if (!$rep['ok']) {
            return array('ok' => false, 'error' => $rep['error']);
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $loanId = (int) $loanId;
        $stmt = mysqli_prepare($db, "UPDATE ct_loans SET status='OUT', out_date=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $out, $orgId, $loanId);
        mysqli_stmt_execute($stmt);
        CtAudit::log($orgId, $actor, 'loan.checkout', 'loan', $loanId, array('status' => 'REQUESTED'), array('status' => 'OUT', 'out_date' => $out), 'museum');
        return array('ok' => true, 'error' => null);
    }

    /**
     * Check in an out loan; requires an IN condition report. Audited.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function checkin($orgId, $loanId, array $conditionReport, $inDate = null, $actor = null)
    {
        $loan = self::find($orgId, $loanId);
        if (!$loan) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($loan['status'] !== 'OUT') {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $in = ($inDate === null || $inDate === '') ? date('Y-m-d') : self::date(array('d' => $inDate), 'd');
        if ($in === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        $rep = self::addConditionReport($orgId, $loanId, 'IN', $conditionReport);
        if (!$rep['ok']) {
            return array('ok' => false, 'error' => $rep['error']);
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $loanId = (int) $loanId;
        $stmt = mysqli_prepare($db, "UPDATE ct_loans SET status='RETURNED', in_date=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $in, $orgId, $loanId);
        mysqli_stmt_execute($stmt);
        CtAudit::log($orgId, $actor, 'loan.checkin', 'loan', $loanId, array('status' => 'OUT'), array('status' => 'RETURNED', 'in_date' => $in), 'museum');
        return array('ok' => true, 'error' => null);
    }

    /**
     * Cancel a requested loan. Audited.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function cancel($orgId, $loanId, $actor = null)
    {
        $loan = self::find($orgId, $loanId);
        if (!$loan) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($loan['status'] !== 'REQUESTED') {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $db = CtDb::conn();
        mysqli_query($db, "UPDATE ct_loans SET status='CANCELLED' WHERE org_id=" . (int) $orgId . " AND id=" . (int) $loanId);
        CtAudit::log((int) $orgId, $actor, 'loan.cancel', 'loan', (int) $loanId, array('status' => 'REQUESTED'), array('status' => 'CANCELLED'), 'museum');
        return array('ok' => true, 'error' => null);
    }

    /**
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function addConditionReport($orgId, $loanId, $phase, array $data)
    {
        $phase = strtoupper((string) $phase);
        if (!in_array($phase, array('OUT', 'IN'), true)) {
            return self::err('invalid_phase');
        }
        if (!self::find($orgId, $loanId)) {
            return self::err('loan_not_found');
        }
        $date = self::date($data, 'report_date');
        if ($date === false) {
            return self::err('invalid_date');
        }
        if ($date === null) {
            $date = date('Y-m-d');
        }
        $summary = self::s($data, 'condition_summary');
        $doc = self::intOrNull($data, 'document_version_id');
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $loanId = (int) $loanId;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_condition_reports` (`org_id`,`loan_id`,`phase`,`report_date`,`condition_summary`,`document_version_id`,`created_at`) VALUES (?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iisssi', $orgId, $loanId, $phase, $date, $summary, $doc);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * @return array<int,array>
     */
    public static function conditionReports($orgId, $loanId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $loanId = (int) $loanId;
        $res = mysqli_query($db, "SELECT id, phase, report_date, condition_summary, document_version_id FROM ct_condition_reports WHERE org_id=$orgId AND loan_id=$loanId ORDER BY id");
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
        $stmt = mysqli_prepare($db, "SELECT id, record_id, borrower, out_date, due_date, in_date, insurance_value, insurance_policy, contract_document_version_id, status FROM ct_loans WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    // ---- helpers ------------------------------------------------------

    private static function recordExists($orgId, $recordId)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_catalog_records WHERE org_id=" . (int) $orgId . " AND id=" . (int) $recordId . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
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
