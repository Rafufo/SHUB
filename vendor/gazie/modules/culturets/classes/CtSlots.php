<?php
/*
 * CulturaETS — user slot rules (BILLING_TENANCY.md).
 * available = base_slots(5, owner included) + purchased_slots.
 * used = active organization users. reserved = pending invites (passed in by caller).
 * Rule: active + reserved <= available. Extra slot items raise capacity.
 * Downgrade is blocked when used would exceed the new capacity.
 */
require_once(__DIR__ . '/CtDb.php');

class CtSlots
{
    const BASE_SLOTS = 5;

    /**
     * Purchased extra slots for the organization.
     *
     * @param  int $orgId
     * @return int
     */
    public static function purchasedSlots($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT purchased_slots FROM `ct_organizations` WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }

    /**
     * Set the purchased extra slots (e.g. from a subscription item).
     *
     * @param  int $orgId
     * @param  int $n
     * @return bool
     */
    public static function setPurchasedSlots($orgId, $n)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $n = max(0, (int) $n);
        $stmt = mysqli_prepare($db, "UPDATE `ct_organizations` SET purchased_slots = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $n, $orgId);
        return (bool) mysqli_stmt_execute($stmt);
    }

    /**
     * Total capacity = base + purchased.
     *
     * @param  int $orgId
     * @return int
     */
    public static function capacity($orgId)
    {
        return self::BASE_SLOTS + self::purchasedSlots($orgId);
    }

    /**
     * Active organization users (owner included).
     *
     * @param  int $orgId
     * @return int
     */
    public static function usedSlots($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT COUNT(*) FROM `ct_organization_users` WHERE org_id = ? AND active = 1");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }

    /**
     * Remaining slots given a number of reserved (pending) invites.
     *
     * @param  int $orgId
     * @param  int $reserved
     * @return int
     */
    public static function availableSlots($orgId, $reserved = 0)
    {
        return self::capacity($orgId) - self::usedSlots($orgId) - max(0, (int) $reserved);
    }

    /**
     * Is there room to admit one more user (active or reserved)?
     * Enforces active + reserved + 1 <= capacity.
     *
     * @param  int $orgId
     * @param  int $reserved current pending invites
     * @return bool
     */
    public static function canAdmit($orgId, $reserved = 0)
    {
        return self::availableSlots($orgId, $reserved) >= 1;
    }

    /**
     * Can the organization downgrade to $newPurchased extra slots without exceeding capacity?
     * Blocked when currently-used slots would exceed the new capacity.
     *
     * @param  int $orgId
     * @param  int $newPurchased
     * @return bool
     */
    public static function canDowngradeSlotsTo($orgId, $newPurchased)
    {
        $newCapacity = self::BASE_SLOTS + max(0, (int) $newPurchased);
        return self::usedSlots($orgId) <= $newCapacity;
    }
}
