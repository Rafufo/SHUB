<?php
/*
 * CulturaETS — soci / memberships (ETS_SPEC.md).
 * Membership is a SEPARATE record that references an existing anagrafica (person_ref) — no person
 * master data (name/CF/email) is duplicated here. Each membership is a period with a lifecycle
 * (requested -> admitted -> ended); a person may have several periods, giving a membership history.
 * Categories, fee plans and voting eligibility live on the membership. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtSocio
{
    const STATUSES = array('REQUESTED', 'ADMITTED', 'SUSPENDED', 'ENDED');

    /**
     * Create a membership request for an existing person (anagrafica reference).
     *
     * @param  int   $orgId
     * @param  int   $personRef  existing anagrafica id (person/organization)
     * @param  array $data       category(required), fee_plan, voting_eligible, requested_at
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function request($orgId, $personRef, array $data)
    {
        $orgId = (int) $orgId;
        $personRef = (int) $personRef;
        if ($personRef <= 0) {
            return self::err('invalid_person_ref');
        }
        $category = isset($data['category']) ? trim((string) $data['category']) : '';
        if ($category === '') {
            return self::err('missing_category');
        }
        $requestedAt = self::date($data, 'requested_at');
        if ($requestedAt === false) {
            return self::err('invalid_date');
        }
        if ($requestedAt === null) {
            $requestedAt = date('Y-m-d');
        }
        $feePlan = isset($data['fee_plan']) && $data['fee_plan'] !== '' ? (string) $data['fee_plan'] : null;
        $voting = array_key_exists('voting_eligible', $data) ? (int) (bool) $data['voting_eligible'] : 0;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_soci` (`org_id`,`person_ref`,`category`,`status`,`requested_at`,`fee_plan`,`voting_eligible`,`created_at`) VALUES (?,?,?, 'REQUESTED', ?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iisssi', $orgId, $personRef, $category, $requestedAt, $feePlan, $voting);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Admit a requested membership.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function admit($orgId, $id, $admittedAt = null)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($cur['status'] !== 'REQUESTED' && $cur['status'] !== 'SUSPENDED') {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $date = self::normOrToday($admittedAt);
        if ($date === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        return self::setStatus($orgId, $id, 'ADMITTED', 'admitted_at', $date);
    }

    /**
     * Suspend an admitted membership.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function suspend($orgId, $id)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($cur['status'] !== 'ADMITTED') {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        return self::setStatus($orgId, $id, 'SUSPENDED', null, null);
    }

    /**
     * End a membership (closes the period).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function end($orgId, $id, $endedAt = null)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($cur['status'] === 'ENDED') {
            return array('ok' => false, 'error' => 'already_ended');
        }
        $date = self::normOrToday($endedAt);
        if ($date === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        if ($cur['admitted_at'] !== null && $date < $cur['admitted_at']) {
            return array('ok' => false, 'error' => 'invalid_period');
        }
        return self::setStatus($orgId, $id, 'ENDED', 'ended_at', $date);
    }

    /**
     * Set voting eligibility.
     *
     * @return bool
     */
    public static function setVotingEligibility($orgId, $id, $eligible)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $e = (int) (bool) $eligible;
        $stmt = mysqli_prepare($db, "UPDATE `ct_soci` SET voting_eligible = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'iii', $e, $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0;
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, person_ref, category, status, requested_at, admitted_at, ended_at, fee_plan, voting_eligible FROM `ct_soci` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Membership history for a person (all periods, newest first).
     *
     * @return array<int,array>
     */
    public static function historyForPerson($orgId, $personRef)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $personRef = (int) $personRef;
        $stmt = mysqli_prepare($db, "SELECT id, category, status, requested_at, admitted_at, ended_at, voting_eligible FROM `ct_soci` WHERE org_id = ? AND person_ref = ? ORDER BY id DESC");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $personRef);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Active (admitted) members, optionally only voting-eligible.
     *
     * @return array<int,array>
     */
    /**
     * All memberships for an organization (any status), newest first.
     *
     * @param  int $orgId
     * @return array<int,array>
     */
    public static function listForOrg($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, person_ref, category, status, requested_at, admitted_at, ended_at, fee_plan, voting_eligible FROM `ct_soci` WHERE org_id = ? ORDER BY id DESC");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @param  int  $orgId
     * @param  bool $onlyVoting
     * @return array<int,array>
     */
    public static function activeMembers($orgId, $onlyVoting = false)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $where = "org_id = $orgId AND status = 'ADMITTED'";
        if ($onlyVoting) {
            $where .= " AND voting_eligible = 1";
        }
        $res = mysqli_query($db, "SELECT id, person_ref, category, fee_plan, voting_eligible FROM `ct_soci` WHERE $where ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    // ---- helpers ------------------------------------------------------

    private static function setStatus($orgId, $id, $status, $dateCol, $dateVal)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        if ($dateCol !== null) {
            $stmt = mysqli_prepare($db, "UPDATE `ct_soci` SET status = ?, `$dateCol` = ? WHERE org_id = ? AND id = ?");
            mysqli_stmt_bind_param($stmt, 'ssii', $status, $dateVal, $orgId, $id);
        } else {
            $stmt = mysqli_prepare($db, "UPDATE `ct_soci` SET status = ? WHERE org_id = ? AND id = ?");
            mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        }
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed');
        }
        return array('ok' => true, 'error' => null);
    }

    private static function normOrToday($v)
    {
        if ($v === null || $v === '') {
            return date('Y-m-d');
        }
        $d = DateTime::createFromFormat('Y-m-d', (string) $v);
        return ($d && $d->format('Y-m-d') === (string) $v) ? (string) $v : false;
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
