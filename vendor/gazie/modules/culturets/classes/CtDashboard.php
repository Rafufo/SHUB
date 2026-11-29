<?php
/*
 * CulturaETS — dashboard counter query layer (PRODUCT_SPEC.md, UX_FLOW.md).
 * Every counter is tenant-scoped (bound org_id, indexed COUNT/aggregate computed in SQL —
 * no rows pulled into PHP, no N+1). Empty organizations report real zeros; nothing is faked.
 */
require_once(__DIR__ . '/CtDb.php');

class CtDashboard
{
    /**
     * All dashboard counters for an organization (tenant-scoped).
     *
     * @param  int $orgId
     * @return array{
     *   members_active:int, invites_pending:int, documents:int, documents_processing:int,
     *   timeline_events:int, entitlements_active:int, runts_matched:int,
     *   subscription_status:string
     * }
     */
    public static function counters($orgId)
    {
        $orgId = (int) $orgId;
        return array(
            'members_active' => self::countWhere('ct_organization_users', 'org_id = ? AND active = 1', $orgId),
            'invites_pending' => self::countWhere('ct_invites', "org_id = ? AND status = 'pending'", $orgId),
            'documents' => self::countWhere('ct_documents', 'org_id = ?', $orgId),
            'documents_processing' => self::countWhere('ct_document_versions', "org_id = ? AND processing_status NOT IN ('ready','failed')", $orgId),
            'timeline_events' => self::countWhere('ct_timeline_events', 'org_id = ?', $orgId),
            'entitlements_active' => self::countWhere('ct_entitlements', "org_id = ? AND status = 'active'", $orgId),
            'runts_matched' => self::countWhere('ct_runts_snapshots', 'org_id = ? AND is_current = 1', $orgId) > 0 ? 1 : 0,
            'subscription_status' => self::subscriptionStatus($orgId),
        );
    }

    /**
     * @param  int $orgId
     * @return int
     */
    public static function membersActive($orgId)
    {
        return self::countWhere('ct_organization_users', 'org_id = ? AND active = 1', (int) $orgId);
    }

    /**
     * @param  int $orgId
     * @return int
     */
    public static function documents($orgId)
    {
        return self::countWhere('ct_documents', 'org_id = ?', (int) $orgId);
    }

    /**
     * @param  int $orgId
     * @return int
     */
    public static function documentsProcessing($orgId)
    {
        return self::countWhere('ct_document_versions', "org_id = ? AND processing_status NOT IN ('ready','failed')", (int) $orgId);
    }

    /**
     * @param  int $orgId
     * @return int
     */
    public static function invitesPending($orgId)
    {
        return self::countWhere('ct_invites', "org_id = ? AND status = 'pending'", (int) $orgId);
    }

    /**
     * @param  int $orgId
     * @return int
     */
    public static function timelineEvents($orgId)
    {
        return self::countWhere('ct_timeline_events', 'org_id = ?', (int) $orgId);
    }

    /**
     * Current local subscription status, or 'none' when the organization has no subscription row.
     *
     * @param  int $orgId
     * @return string
     */
    public static function subscriptionStatus($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT status FROM `ct_subscriptions` WHERE org_id = ? LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (string) $row[0] : 'none';
    }

    /**
     * Tenant-scoped COUNT(*) with a bound org_id (indexed; empty -> real 0).
     *
     * @param  string $table
     * @param  string $where  contains exactly one '?' placeholder for org_id
     * @param  int    $orgId
     * @return int
     */
    private static function countWhere($table, $where, $orgId)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT COUNT(*) FROM `" . $table . "` WHERE " . $where);
        if ($stmt === false) {
            return 0;
        }
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }
}
