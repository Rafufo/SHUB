<?php
/*
 * CulturaETS — library patrons + circulation (LIBRARY_SPEC.md, SECURITY_PRIVACY.md).
 * Patrons reuse an existing anagrafica where available (privacy: no contact duplication).
 * Circulation (checkout/renew/return) is gated by the library.manage permission and keeps holding
 * availability consistent. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtPermission.php');
require_once(__DIR__ . '/CtHolding.php');

class CtCirculation
{
    const MAX_RENEWALS = 3;
    const DEFAULT_LOAN_DAYS = 30;

    /**
     * Create a patron (reuse anagrafica via patron_ref, or standalone name).
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createPatron($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $ref = self::intOrNull($data, 'patron_ref');
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ($ref === null && $name === '') {
            return self::err('need_ref_or_name');
        }
        $storeName = ($ref !== null) ? null : $name; // reuse contact: no duplicate name
        $card = self::s($data, 'card_no');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_patrons` (`org_id`,`patron_ref`,`name`,`card_no`,`active`,`created_at`) VALUES (?,?,?,?,1,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiss', $orgId, $ref, $storeName, $card);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Check out a copy to a patron. Requires library.manage; the copy must be AVAILABLE.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function checkout($orgId, $user, $holdingId, $patronId, array $data = array())
    {
        $orgId = (int) $orgId;
        if (!self::canManage($orgId, $user)) {
            return self::err('forbidden');
        }
        $holdingId = (int) $holdingId;
        $patronId = (int) $patronId;
        $holding = CtHolding::find($orgId, $holdingId);
        if (!$holding) {
            return self::err('holding_not_found');
        }
        if (!self::patronExists($orgId, $patronId)) {
            return self::err('patron_not_found');
        }
        if ($holding['status'] !== 'AVAILABLE') {
            return self::err('not_available'); // availability enforced
        }
        $checkout = self::date($data, 'checkout_date');
        if ($checkout === false) {
            return self::err('invalid_date');
        }
        if ($checkout === null) {
            $checkout = date('Y-m-d');
        }
        $due = self::date($data, 'due_date');
        if ($due === false) {
            return self::err('invalid_date');
        }
        if ($due === null) {
            $due = date('Y-m-d', strtotime($checkout . ' +' . self::DEFAULT_LOAN_DAYS . ' days'));
        }
        if ($due < $checkout) {
            return self::err('invalid_period');
        }
        $db = CtDb::conn();
        mysqli_begin_transaction($db);
        try {
            $stmt = mysqli_prepare($db, "INSERT INTO `ct_circulation_loans` (`org_id`,`holding_id`,`patron_id`,`checkout_date`,`due_date`,`status`,`created_at`) VALUES (?,?,?,?,?, 'OUT', NOW())");
            mysqli_stmt_bind_param($stmt, 'iiiss', $orgId, $holdingId, $patronId, $checkout, $due);
            mysqli_stmt_execute($stmt);
            $id = (int) mysqli_insert_id($db);
            CtHolding::setStatus($orgId, $holdingId, 'ON_LOAN');
            mysqli_commit($db);
            return array('ok' => true, 'error' => null, 'id' => $id);
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return self::err('db_failed');
        }
    }

    /**
     * Renew a loan (extends due date; capped at MAX_RENEWALS). Requires library.manage.
     *
     * @return array{ok:bool,error:?string,renew_count:int}
     */
    public static function renew($orgId, $user, $loanId, $newDueDate)
    {
        $orgId = (int) $orgId;
        if (!self::canManage($orgId, $user)) {
            return array('ok' => false, 'error' => 'forbidden', 'renew_count' => 0);
        }
        $loan = self::findLoan($orgId, $loanId);
        if (!$loan) {
            return array('ok' => false, 'error' => 'not_found', 'renew_count' => 0);
        }
        if ($loan['status'] !== 'OUT') {
            return array('ok' => false, 'error' => 'not_out', 'renew_count' => (int) $loan['renew_count']);
        }
        if ((int) $loan['renew_count'] >= self::MAX_RENEWALS) {
            return array('ok' => false, 'error' => 'renew_limit', 'renew_count' => (int) $loan['renew_count']);
        }
        $due = self::date(array('d' => $newDueDate), 'd');
        if ($due === false || $due === null) {
            return array('ok' => false, 'error' => 'invalid_date', 'renew_count' => (int) $loan['renew_count']);
        }
        if ($due < $loan['due_date']) {
            return array('ok' => false, 'error' => 'due_must_extend', 'renew_count' => (int) $loan['renew_count']);
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $loanId = (int) $loanId;
        $stmt = mysqli_prepare($db, "UPDATE ct_circulation_loans SET due_date=?, renew_count=renew_count+1 WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $due, $orgId, $loanId);
        mysqli_stmt_execute($stmt);
        return array('ok' => true, 'error' => null, 'renew_count' => (int) $loan['renew_count'] + 1);
    }

    /**
     * Return a loan (marks RETURNED, frees the copy). Requires library.manage.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function checkin($orgId, $user, $loanId, $returnDate = null)
    {
        $orgId = (int) $orgId;
        if (!self::canManage($orgId, $user)) {
            return array('ok' => false, 'error' => 'forbidden');
        }
        $loan = self::findLoan($orgId, $loanId);
        if (!$loan) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($loan['status'] !== 'OUT') {
            return array('ok' => false, 'error' => 'not_out');
        }
        $ret = ($returnDate === null || $returnDate === '') ? date('Y-m-d') : self::date(array('d' => $returnDate), 'd');
        if ($ret === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        $db = CtDb::conn();
        mysqli_begin_transaction($db);
        try {
            $stmt = mysqli_prepare($db, "UPDATE ct_circulation_loans SET status='RETURNED', return_date=? WHERE org_id=? AND id=?");
            $o = (int) $orgId;
            $l = (int) $loanId;
            mysqli_stmt_bind_param($stmt, 'sii', $ret, $o, $l);
            mysqli_stmt_execute($stmt);
            CtHolding::setStatus($orgId, (int) $loan['holding_id'], 'AVAILABLE');
            mysqli_commit($db);
            return array('ok' => true, 'error' => null);
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return array('ok' => false, 'error' => 'db_failed');
        }
    }

    /**
     * @return array|null
     */
    public static function findLoan($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, holding_id, patron_id, checkout_date, due_date, return_date, renew_count, status FROM ct_circulation_loans WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Active loans for a patron. Requires library.view or manage (privacy: borrowing history gated).
     *
     * @return array<int,array>
     */
    public static function patronLoans($orgId, $user, $patronId)
    {
        if (!CtPermission::can((int) $orgId, $user, 'library.manage') && !CtPermission::can((int) $orgId, $user, 'library.view')) {
            return array();
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $patronId = (int) $patronId;
        $res = mysqli_query($db, "SELECT id, holding_id, due_date, status FROM ct_circulation_loans WHERE org_id=$orgId AND patron_id=$patronId ORDER BY id DESC");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return array|null
     */
    public static function findPatron($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, patron_ref, name, card_no, active FROM ct_patrons WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    // ---- helpers ------------------------------------------------------

    private static function canManage($orgId, $user)
    {
        return CtPermission::can((int) $orgId, $user, 'library.manage');
    }

    private static function patronExists($orgId, $id)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_patrons WHERE org_id=" . (int) $orgId . " AND id=" . (int) $id . " LIMIT 1");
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
