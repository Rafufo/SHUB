<?php
/*
 * CulturaETS — permission primitive. Default-deny and tenant-scoped:
 * a user only has permissions inside organizations where they hold an ACTIVE membership.
 * '*' (Owner/Admin) grants all org-scoped permissions but is still bound to that
 * organization's membership — it never bypasses cross-tenant isolation.
 * Add-on access additionally requires an entitlement (checked elsewhere): access = entitlement AND permission.
 */
require_once(__DIR__ . '/CtMembership.php');
require_once(__DIR__ . '/CtRoles.php');
require_once(__DIR__ . '/CtTenant.php');

class CtPermission
{
    /**
     * Can $userName perform $permission within organization $orgId?
     * Returns false if the user is not an active member of THAT organization.
     *
     * @param  int    $orgId
     * @param  string $userName
     * @param  string $permission
     * @return bool
     */
    public static function can($orgId, $userName, $permission)
    {
        if ((int) $orgId <= 0 || $userName === '' || $permission === '') {
            return false;
        }
        $m = CtMembership::find((int) $orgId, $userName);
        if ($m === null || (int) $m['active'] !== 1) {
            return false; // default deny outside membership
        }
        $grants = CtRoles::permissions($m['role']);
        if (in_array('*', $grants, true)) {
            return true; // all org-scoped permissions (still bound to this org's membership)
        }
        return in_array($permission, $grants, true);
    }

    /**
     * Permission check against the CURRENT organization derived from context (never the browser).
     *
     * @param  string   $userName
     * @param  string   $permission
     * @param  int|null $companyId  Optional explicit company id (CLI/jobs); else from session
     * @return bool
     */
    public static function canCurrent($userName, $permission, $companyId = null)
    {
        $org = CtTenant::currentOrganization($companyId);
        if ($org === null) {
            return false;
        }
        return self::can((int) $org['id'], $userName, $permission);
    }
}
