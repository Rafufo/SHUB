<?php
/*
 * CulturaETS — compliance obligations, deadlines, checklist and alerts (ETS_SPEC.md).
 * Obligations are GENERATED from a regulatory rule version (CtRegulatoryRule): if the rule applies
 * to the organization context, an obligation is created recording the rule id/version, a title and
 * deadline from the rule's obligation template. Obligations carry status/responsible/evidence and
 * feed dashboard alerts (overdue / due-soon). Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtRegulatoryRule.php');

class CtCompliance
{
    const STATUSES = array('OPEN', 'IN_PROGRESS', 'DONE', 'WAIVED');

    /**
     * Generate an obligation for an org from a rule version if the rule applies.
     *
     * @param  int         $orgId
     * @param  string      $ruleCode
     * @param  string      $onDate   evaluation date (selects the rule version)
     * @param  array       $context  org attributes for rule evaluation
     * @param  array       $opts     optional: due_at (override), responsible
     * @return array{ok:bool,error:?string,applicable:bool,id:int,rule_version:?int}
     */
    public static function generateFromRule($orgId, $ruleCode, $onDate, array $context, array $opts = array())
    {
        $orgId = (int) $orgId;
        $rule = CtRegulatoryRule::currentVersion($ruleCode, $onDate);
        if (!$rule) {
            return array('ok' => false, 'error' => 'no_rule_in_force', 'applicable' => false, 'id' => 0, 'rule_version' => null);
        }
        $eval = CtRegulatoryRule::evaluate($ruleCode, $onDate, $context);
        if (!$eval['applies']) {
            return array('ok' => true, 'error' => null, 'applicable' => false, 'id' => 0, 'rule_version' => (int) $rule['version']);
        }
        $tpl = CtRegulatoryRule::obligationTemplate($rule) ?: array();
        $title = isset($opts['title']) && $opts['title'] !== ''
            ? (string) $opts['title']
            : (isset($tpl['title']) ? (string) $tpl['title'] : ('Adempimento ' . $ruleCode));
        $due = isset($opts['due_at']) && $opts['due_at'] !== '' ? self::date(array('d' => $opts['due_at']), 'd') : self::dueFromTemplate($tpl, $onDate);
        if ($due === false) {
            return array('ok' => false, 'error' => 'invalid_due', 'applicable' => true, 'id' => 0, 'rule_version' => (int) $rule['version']);
        }
        $responsible = isset($opts['responsible']) && $opts['responsible'] !== '' ? (string) $opts['responsible'] : null;

        $db = CtDb::conn();
        $ruleId = (int) $rule['id'];
        $ruleVersion = (int) $rule['version'];
        $code = (string) $rule['code'];
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_compliance_obligations` (`org_id`,`rule_id`,`rule_code`,`rule_version`,`title`,`due_at`,`responsible`,`status`,`created_at`) VALUES (?,?,?,?,?,?,?, 'OPEN', NOW())");
        mysqli_stmt_bind_param($stmt, 'iisisss', $orgId, $ruleId, $code, $ruleVersion, $title, $due, $responsible);
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed', 'applicable' => true, 'id' => 0, 'rule_version' => $ruleVersion);
        }
        return array('ok' => true, 'error' => null, 'applicable' => true, 'id' => (int) mysqli_insert_id($db), 'rule_version' => $ruleVersion);
    }

    /**
     * Assign a responsible person.
     *
     * @return bool
     */
    public static function assign($orgId, $id, $responsible)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $r = (string) $responsible;
        $stmt = mysqli_prepare($db, "UPDATE ct_compliance_obligations SET responsible = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'sii', $r, $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0;
    }

    /**
     * Set status (OPEN/IN_PROGRESS/WAIVED). Use complete() for DONE.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function setStatus($orgId, $id, $status)
    {
        $status = strtoupper((string) $status);
        if (!in_array($status, array('OPEN', 'IN_PROGRESS', 'WAIVED'), true)) {
            return array('ok' => false, 'error' => 'invalid_status');
        }
        if (!self::find($orgId, $id)) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE ct_compliance_obligations SET status = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Complete an obligation with a completion date and optional evidence document.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function complete($orgId, $id, $completionDate = null, $evidenceDocumentVersionId = null)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $date = ($completionDate === null || $completionDate === '') ? date('Y-m-d') : self::date(array('d' => $completionDate), 'd');
        if ($date === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        $evidence = ($evidenceDocumentVersionId !== null && $evidenceDocumentVersionId !== '') ? (int) $evidenceDocumentVersionId : null;
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE ct_compliance_obligations SET status = 'DONE', completion_at = ?, evidence_document_version_id = COALESCE(?, evidence_document_version_id) WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'siii', $date, $evidence, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Checklist: obligations for an organization (open first, by due date).
     *
     * @return array<int,array>
     */
    public static function checklist($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, rule_code, rule_version, title, due_at, responsible, status, evidence_document_version_id, completion_at FROM ct_compliance_obligations WHERE org_id = $orgId ORDER BY (status IN ('DONE','WAIVED')) ASC, due_at IS NULL, due_at ASC, id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Dashboard alerts as of a date: overdue and due-soon obligations still open.
     *
     * @param  int    $orgId
     * @param  string $asOf     'Y-m-d'
     * @param  int    $soonDays lead time for "due soon"
     * @return array{overdue:array<int,array>,due_soon:array<int,array>}
     */
    public static function alerts($orgId, $asOf, $soonDays = 30)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $asOf = mysqli_real_escape_string($db, (string) $asOf);
        $soon = date('Y-m-d', strtotime($asOf . ' +' . (int) $soonDays . ' days'));
        $soon = mysqli_real_escape_string($db, $soon);
        $open = "status IN ('OPEN','IN_PROGRESS')";
        $overdue = self::query($db, "SELECT id, rule_code, title, due_at, responsible, status FROM ct_compliance_obligations WHERE org_id=$orgId AND $open AND due_at IS NOT NULL AND due_at < '$asOf' ORDER BY due_at");
        $dueSoon = self::query($db, "SELECT id, rule_code, title, due_at, responsible, status FROM ct_compliance_obligations WHERE org_id=$orgId AND $open AND due_at IS NOT NULL AND due_at >= '$asOf' AND due_at <= '$soon' ORDER BY due_at");
        return array('overdue' => $overdue, 'due_soon' => $dueSoon);
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, rule_id, rule_code, rule_version, title, due_at, responsible, status, evidence_document_version_id, completion_at FROM ct_compliance_obligations WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    // ---- helpers ------------------------------------------------------

    /**
     * Deadline from the obligation template: 'due_date' literal, or last day of 'due_month'
     * in the evaluation year. Null if the template specifies no deadline.
     *
     * @return string|null|false
     */
    private static function dueFromTemplate(array $tpl, $onDate)
    {
        if (isset($tpl['due_date']) && $tpl['due_date'] !== '') {
            return self::date(array('d' => $tpl['due_date']), 'd');
        }
        if (isset($tpl['due_month']) && is_numeric($tpl['due_month'])) {
            $month = (int) $tpl['due_month'];
            if ($month < 1 || $month > 12) {
                return false;
            }
            $year = (int) substr((string) $onDate, 0, 4);
            $lastDay = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
            return sprintf('%04d-%02d-%02d', $year, $month, $lastDay);
        }
        return null; // no deadline specified
    }

    private static function query($db, $sql)
    {
        $res = mysqli_query($db, $sql);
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
}
