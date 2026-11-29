<?php
/*
 * CulturaETS — local subscription projection (updated by Stripe webhooks in a later task).
 * Access control does not depend on this directly; entitlements (CtEntitlement) are the
 * authority for module access. This is the billing state, kept locally.
 */
require_once(__DIR__ . '/CtDb.php');

class CtSubscription
{
    /**
     * Upsert the local subscription projection for an organization.
     *
     * @param  int         $orgId
     * @param  array       $f status, billing_customer_id, subscription_id, current_period_end, cancel_at_period_end
     * @return bool
     */
    public static function upsert($orgId, array $f)
    {
        $orgId = (int) $orgId;
        if ($orgId <= 0) {
            return false;
        }
        $status = isset($f['status']) ? (string) $f['status'] : 'incomplete';
        $cust = isset($f['billing_customer_id']) ? $f['billing_customer_id'] : null;
        $sub = isset($f['subscription_id']) ? $f['subscription_id'] : null;
        $cpe = isset($f['current_period_end']) ? $f['current_period_end'] : null;
        $cancel = !empty($f['cancel_at_period_end']) ? 1 : 0;

        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_subscriptions`
            (`org_id`, `billing_customer_id`, `subscription_id`, `status`, `current_period_end`, `cancel_at_period_end`, `created_at`)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
              `billing_customer_id`=VALUES(`billing_customer_id`),
              `subscription_id`=VALUES(`subscription_id`),
              `status`=VALUES(`status`),
              `current_period_end`=VALUES(`current_period_end`),
              `cancel_at_period_end`=VALUES(`cancel_at_period_end`)");
        mysqli_stmt_bind_param($stmt, 'issssi', $orgId, $cust, $sub, $status, $cpe, $cancel);
        return (bool) mysqli_stmt_execute($stmt);
    }

    /**
     * Get the local subscription for an organization.
     *
     * @param  int $orgId
     * @return array|null
     */
    public static function get($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT org_id, billing_customer_id, subscription_id, status, current_period_end, cancel_at_period_end FROM `ct_subscriptions` WHERE org_id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Find the organization's subscription by the Stripe subscription id.
     *
     * @param  string $subscriptionId
     * @return array|null
     */
    public static function bySubscriptionId($subscriptionId)
    {
        if ($subscriptionId === '' || $subscriptionId === null) {
            return null;
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT org_id, billing_customer_id, subscription_id, status, current_period_end, cancel_at_period_end FROM `ct_subscriptions` WHERE subscription_id = ?");
        mysqli_stmt_bind_param($stmt, 's', $subscriptionId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Is the subscription in a state that keeps the service active?
     *
     * @param  int $orgId
     * @return bool
     */
    public static function isActive($orgId)
    {
        $s = self::get($orgId);
        return $s !== null && in_array($s['status'], array('active', 'trialing'), true);
    }
}
