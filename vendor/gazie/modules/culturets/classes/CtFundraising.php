<?php
/*
 * CulturaETS — fundraising campaigns + donations (ETS_SPEC.md).
 * A campaign has a goal and cost; donations reference an existing anagrafica (donor_ref) — CRM/
 * anagrafiche are reused, not duplicated (anonymous donations allowed with a null donor_ref).
 * Metrics (raised, net, goal progress, average, distinct donors) are computed with correct
 * denominators (null on zero). Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtFundraising
{
    const STATUSES = array('ACTIVE', 'CLOSED', 'CANCELLED');

    /**
     * @param  int   $orgId
     * @param  array $data  title(required), goal_amount, cost, start_date, end_date, project_id
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createCampaign($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return self::err('missing_title');
        }
        $goal = self::money($data, 'goal_amount');
        $cost = self::money($data, 'cost');
        if ($goal === false || $cost === false) {
            return self::err('invalid_amount');
        }
        $start = self::date($data, 'start_date');
        $end = self::date($data, 'end_date');
        if ($start === false || $end === false) {
            return self::err('invalid_date');
        }
        if ($start !== null && $end !== null && $end < $start) {
            return self::err('invalid_period');
        }
        $projectId = isset($data['project_id']) && $data['project_id'] !== '' ? (int) $data['project_id'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_fundraising_campaigns` (`org_id`,`title`,`goal_amount`,`cost`,`start_date`,`end_date`,`status`,`project_id`,`created_at`) VALUES (?,?,?,?,?,?, 'ACTIVE', ?,NOW())");
        mysqli_stmt_bind_param($stmt, 'isddssi', $orgId, $title, $goal, $cost, $start, $end, $projectId);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Record a donation (append-only). donor_ref is an anagrafica id; null = anonymous.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function recordDonation($orgId, $campaignId, array $data)
    {
        $orgId = (int) $orgId;
        $campaignId = (int) $campaignId;
        if (!self::campaignExists($orgId, $campaignId)) {
            return self::err('campaign_not_found');
        }
        if (!isset($data['amount']) || !is_numeric($data['amount']) || (float) $data['amount'] <= 0) {
            return self::err('invalid_amount');
        }
        $date = self::date($data, 'donated_at');
        if ($date === false) {
            return self::err('invalid_date');
        }
        if ($date === null) {
            $date = date('Y-m-d');
        }
        $amount = (float) $data['amount'];
        $donor = isset($data['donor_ref']) && $data['donor_ref'] !== '' ? (int) $data['donor_ref'] : null;
        $method = isset($data['method']) && $data['method'] !== '' ? (string) $data['method'] : null;
        $note = isset($data['note']) && $data['note'] !== '' ? (string) $data['note'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_donations` (`org_id`,`campaign_id`,`donor_ref`,`amount`,`donated_at`,`method`,`note`,`created_at`) VALUES (?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiidsss', $orgId, $campaignId, $donor, $amount, $date, $method, $note);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Campaign metrics from real donation data.
     *
     * @return array|null
     */
    public static function campaignMetrics($orgId, $campaignId)
    {
        $c = self::find($orgId, $campaignId);
        if (!$c) {
            return null;
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $campaignId = (int) $campaignId;
        $row = mysqli_fetch_assoc(mysqli_query($db, "SELECT COUNT(*) donations, COALESCE(SUM(amount),0) raised, COUNT(DISTINCT donor_ref) donors, SUM(CASE WHEN donor_ref IS NULL THEN 1 ELSE 0 END) anon FROM ct_donations WHERE org_id=$orgId AND campaign_id=$campaignId"));
        $donations = (int) $row['donations'];
        $raised = (float) $row['raised'];
        $donors = (int) $row['donors']; // distinct non-null donor refs
        $anon = (int) $row['anon'];
        $goal = $c['goal_amount'] !== null ? (float) $c['goal_amount'] : null;
        $cost = $c['cost'] !== null ? (float) $c['cost'] : 0.0;
        return array(
            'goal' => $goal,
            'raised' => round($raised, 2),
            'cost' => round($cost, 2),
            'net' => round($raised - $cost, 2),
            'donations' => $donations,
            'distinct_donors' => $donors,
            'anonymous_donations' => $anon,
            'goal_progress' => ($goal !== null && $goal > 0) ? round($raised / $goal, 4) : null,
            'average_donation' => $donations > 0 ? round($raised / $donations, 2) : null,
            'roi' => $cost > 0 ? round($raised / $cost, 4) : null,
        );
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, title, goal_amount, cost, start_date, end_date, status, project_id FROM `ct_fundraising_campaigns` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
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
        $stmt = mysqli_prepare($db, "UPDATE ct_fundraising_campaigns SET status = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0;
    }

    // ---- helpers ------------------------------------------------------

    private static function campaignExists($orgId, $id)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_fundraising_campaigns WHERE org_id=" . (int) $orgId . " AND id=" . (int) $id . " LIMIT 1");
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
