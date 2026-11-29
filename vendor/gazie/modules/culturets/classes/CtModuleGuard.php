<?php
/*
 * CulturaETS — module access guard. Access = organization ENTITLEMENT AND user PERMISSION
 * (BILLING_TENANCY.md). Base modules are always entitled while the base subscription is
 * active; add-on modules require the matching entitlement code.
 */
require_once(__DIR__ . '/CtEntitlement.php');
require_once(__DIR__ . '/CtPermission.php');
require_once(__DIR__ . '/CtSubscription.php');

class CtModuleGuard
{
    /**
     * Module key => entitlement code (MODULES.md). Base modules map to 'BASE'.
     *
     * @return array<string,string>
     */
    private static function moduleMap()
    {
        return array(
            // BASE
            'organization' => 'BASE', 'anagrafiche' => 'BASE', 'products' => 'BASE',
            'documents_commercial' => 'BASE', 'accounting' => 'BASE', 'projects' => 'BASE',
            'events' => 'BASE', 'documentale' => 'BASE', 'local_ai' => 'BASE',
            // ETS
            'runts' => 'ETS', 'governance' => 'ETS', 'soci' => 'ETS', 'volontari' => 'ETS',
            'compliance' => 'ETS', 'accounting_ets' => 'ETS', 'fundraising' => 'ETS', 'trasparenza' => 'ETS',
            // CULTURA
            'stakeholder' => 'CULTURA', 'cultural_places' => 'CULTURA', 'education' => 'CULTURA',
            'funding' => 'CULTURA', 'impact' => 'CULTURA', 'partnership' => 'CULTURA',
            // MUSEO
            'collection' => 'MUSEO', 'iccd' => 'MUSEO', 'location_movement' => 'MUSEO',
            'conservation' => 'MUSEO', 'exhibitions' => 'MUSEO', 'dam' => 'MUSEO', 'rights' => 'MUSEO',
            // BIBLIOTECA
            'bibliographic' => 'BIBLIOTECA', 'holdings' => 'BIBLIOTECA', 'circulation' => 'BIBLIOTECA',
            'sbn' => 'BIBLIOTECA', 'opac' => 'BIBLIOTECA',
            // REPUTATION_AI
            'sources' => 'REPUTATION_AI', 'reputation' => 'REPUTATION_AI', 'campaigns' => 'REPUTATION_AI',
            'decision_support' => 'REPUTATION_AI', 'knowledge' => 'REPUTATION_AI',
        );
    }

    /**
     * The entitlement code backing a module key, or null if unknown.
     *
     * @param  string $moduleKey
     * @return string|null
     */
    public static function moduleCode($moduleKey)
    {
        $m = self::moduleMap();
        return isset($m[$moduleKey]) ? $m[$moduleKey] : null;
    }

    /**
     * Is the organization entitled to a module (base always entitled under active base sub)?
     *
     * @param  int    $orgId
     * @param  string $moduleKey
     * @return bool
     */
    public static function isEntitled($orgId, $moduleKey)
    {
        $code = self::moduleCode($moduleKey);
        if ($code === null) {
            return false;
        }
        if ($code === 'BASE') {
            return CtSubscription::isActive($orgId) || CtEntitlement::has($orgId, 'BASE');
        }
        return CtEntitlement::has($orgId, $code);
    }

    /**
     * Can $userName access $moduleKey with $permission in organization $orgId?
     * Requires BOTH the organization entitlement and the user permission.
     *
     * @param  int    $orgId
     * @param  string $userName
     * @param  string $moduleKey
     * @param  string $permission
     * @return bool
     */
    public static function canAccess($orgId, $userName, $moduleKey, $permission)
    {
        if (self::moduleCode($moduleKey) === null) {
            return false; // unknown module -> deny
        }
        if (!self::isEntitled($orgId, $moduleKey)) {
            return false; // organization not entitled
        }
        return CtPermission::can($orgId, $userName, $permission); // user permission
    }
}
