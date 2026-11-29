<?php
/*
 * CulturaETS — campaign human approval workflow (REPUTATION_AI_SPEC.md).
 * State machine: DRAFT -> IN_REVIEW -> APPROVED -> SCHEDULED -> PUBLISHED (-> results), plus
 * REJECTED and ARCHIVED. A campaign can NEVER be published without human approval: publish() only
 * accepts a SCHEDULED campaign, reachable only after APPROVED (which requires an approver).
 * Tenant-scoped, operates on ct_reputation_campaigns.
 */
require_once(__DIR__ . '/CtDb.php');

class CtCampaignWorkflow
{
    const STATES = array('DRAFT', 'IN_REVIEW', 'APPROVED', 'SCHEDULED', 'PUBLISHED', 'REJECTED', 'ARCHIVED');

    /** Allowed transitions. */
    private static function transitions()
    {
        return array(
            'DRAFT' => array('IN_REVIEW', 'ARCHIVED'),
            'IN_REVIEW' => array('APPROVED', 'REJECTED', 'DRAFT'),
            'APPROVED' => array('SCHEDULED', 'ARCHIVED'),
            'SCHEDULED' => array('PUBLISHED', 'APPROVED', 'ARCHIVED'),
            'PUBLISHED' => array(),
            'REJECTED' => array('DRAFT', 'ARCHIVED'),
            'ARCHIVED' => array(),
        );
    }

    public static function submitForReview($orgId, $id, $actor = null)
    {
        return self::transition($orgId, $id, 'IN_REVIEW', array('reviewed_by' => $actor));
    }

    public static function approve($orgId, $id, $approver)
    {
        if ($approver === null || $approver === '') {
            return array('ok' => false, 'error' => 'approver_required');
        }
        return self::transition($orgId, $id, 'APPROVED', array('approved_by' => $approver));
    }

    public static function reject($orgId, $id, $actor = null)
    {
        return self::transition($orgId, $id, 'REJECTED', array('reviewed_by' => $actor));
    }

    public static function schedule($orgId, $id, $scheduledAt)
    {
        $dt = self::datetime($scheduledAt);
        if ($dt === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        return self::transition($orgId, $id, 'SCHEDULED', array('scheduled_at' => $dt));
    }

    /**
     * Publish — only from SCHEDULED and only if an approver is on record. No autopublish.
     */
    public static function publish($orgId, $id, $publishedAt = null)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($cur['status'] !== 'SCHEDULED') {
            return array('ok' => false, 'error' => 'not_scheduled'); // cannot publish without scheduling
        }
        if ($cur['approved_by'] === null || $cur['approved_by'] === '') {
            return array('ok' => false, 'error' => 'not_approved'); // never autopublish without approval
        }
        $dt = ($publishedAt === null || $publishedAt === '') ? date('Y-m-d H:i:s') : self::datetime($publishedAt);
        if ($dt === false) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        return self::transition($orgId, $id, 'PUBLISHED', array('published_at' => $dt));
    }

    /**
     * Record results on a published campaign.
     */
    public static function recordResults($orgId, $id, $results)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($cur['status'] !== 'PUBLISHED') {
            return array('ok' => false, 'error' => 'not_published');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $r = is_scalar($results) ? (string) $results : json_encode($results);
        $stmt = mysqli_prepare($db, "UPDATE ct_reputation_campaigns SET results=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $r, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    public static function archive($orgId, $id)
    {
        return self::transition($orgId, $id, 'ARCHIVED', array());
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, status, scheduled_at, published_at, results, reviewed_by, approved_by FROM ct_reputation_campaigns WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    // ---- helpers ------------------------------------------------------

    private static function transition($orgId, $id, $to, array $extra)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $from = $cur['status'];
        $allowed = self::transitions();
        if (!isset($allowed[$from]) || !in_array($to, $allowed[$from], true)) {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $sets = array('status=?');
        $types = 's';
        $vals = array($to);
        foreach ($extra as $col => $val) {
            if ($val === null) {
                continue;
            }
            $sets[] = "`$col`=?";
            $types .= 's';
            $vals[] = (string) $val;
        }
        $types .= 'ii';
        $vals[] = $orgId;
        $vals[] = $id;
        $sql = "UPDATE ct_reputation_campaigns SET " . implode(', ', $sets) . " WHERE org_id=? AND id=?";
        $stmt = mysqli_prepare($db, $sql);
        mysqli_stmt_bind_param($stmt, $types, ...$vals);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null, 'status' => $to) : array('ok' => false, 'error' => 'db_failed');
    }

    private static function datetime($v)
    {
        if ($v === null || $v === '') {
            return false;
        }
        $v = (string) $v;
        foreach (array('Y-m-d H:i:s', 'Y-m-d') as $fmt) {
            $d = DateTime::createFromFormat($fmt, $v);
            if ($d && $d->format($fmt) === $v) {
                return $fmt === 'Y-m-d' ? $v . ' 00:00:00' : $v;
            }
        }
        return false;
    }
}
