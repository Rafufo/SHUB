<?php
/*
 * CulturaETS — entitlements (local projection). "Does the organization have this module?"
 * Authorization reads this table only — no Stripe call per request.
 * Access to an add-on = entitlement (here) AND permission (CtPermission).
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtCatalog.php');

class CtEntitlement
{
    const STATUS_ACTIVE = 'active';
    const STATUS_INACTIVE = 'inactive';

    /**
     * Grant (or update) an entitlement for an organization. Code must be a stable catalog code.
     *
     * @param  int         $orgId
     * @param  string      $code     Catalog/entitlement code (BASE, ETS, ...)
     * @param  string|null $startsAt 'Y-m-d H:i:s' or null (immediately)
     * @param  string|null $endsAt   'Y-m-d H:i:s' or null (open-ended)
     * @return bool
     */
    public static function grant($orgId, $code, $startsAt = null, $endsAt = null)
    {
        $orgId = (int) $orgId;
        if ($orgId <= 0 || CtCatalog::byCode($code) === null) {
            return false;
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_entitlements` (`org_id`, `code`, `status`, `starts_at`, `ends_at`, `created_at`)
            VALUES (?, ?, 'active', ?, ?, NOW())
            ON DUPLICATE KEY UPDATE `status`='active', `starts_at`=VALUES(`starts_at`), `ends_at`=VALUES(`ends_at`)");
        mysqli_stmt_bind_param($stmt, 'isss', $orgId, $code, $startsAt, $endsAt);
        return (bool) mysqli_stmt_execute($stmt);
    }

    /**
     * Revoke (deactivate) an entitlement.
     *
     * @param  int    $orgId
     * @param  string $code
     * @return bool
     */
    public static function revoke($orgId, $code)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "UPDATE `ct_entitlements` SET `status`='inactive' WHERE `org_id`=? AND `code`=?");
        mysqli_stmt_bind_param($stmt, 'is', $orgId, $code);
        return (bool) mysqli_stmt_execute($stmt);
    }

    /**
     * Is the organization entitled to the code at a given time (default: now)?
     * Active status AND within [starts_at, ends_at]. Reads local data only.
     *
     * @param  int         $orgId
     * @param  string      $code
     * @param  string|null $at 'Y-m-d H:i:s' (default now)
     * @return bool
     */
    public static function has($orgId, $code, $at = null)
    {
        $orgId = (int) $orgId;
        if ($orgId <= 0 || $code === '') {
            return false;
        }
        if ($at === null) {
            $at = date('Y-m-d H:i:s');
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT 1 FROM `ct_entitlements`
            WHERE `org_id`=? AND `code`=? AND `status`='active'
              AND (`starts_at` IS NULL OR `starts_at` <= ?)
              AND (`ends_at` IS NULL OR `ends_at` >= ?)");
        mysqli_stmt_bind_param($stmt, 'isss', $orgId, $code, $at, $at);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        return (bool) ($res && mysqli_fetch_row($res));
    }

    /**
     * Active entitlement codes for an organization (at now).
     *
     * @param  int $orgId
     * @return string[]
     */
    public static function activeCodes($orgId)
    {
        $codes = array();
        foreach (CtCatalog::codes() as $c) {
            if (self::has($orgId, $c)) {
                $codes[] = $c;
            }
        }
        return $codes;
    }
}
