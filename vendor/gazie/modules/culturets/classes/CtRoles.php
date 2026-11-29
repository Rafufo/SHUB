<?php
/*
 * CulturaETS — preset roles and their granular permissions.
 * Roles are presets (not a rigid enum): stored as codes on memberships.
 * Permissions are granular strings; '*' means "all org-scoped core permissions"
 * (it is still tenant-scoped — see CtPermission — so it never bypasses cross-tenant).
 * Add-on module permissions are default-deny and additionally require an entitlement.
 */

class CtRoles
{
    /** Stable preset role codes (PRODUCT_SPEC.md §3). */
    const PRESET = array(
        'OWNER', 'ADMIN', 'PRESIDENTE', 'SEGRETERIA', 'TESORIERE', 'COMMERCIALISTA',
        'PROJECT_MANAGER', 'RESP_EVENTI', 'CATALOGATORE', 'BIBLIOTECARIO',
        'COMUNICAZIONE', 'READ_ONLY',
    );

    /**
     * Base (org-scoped) permission grants per role. Extend as modules are added.
     *
     * @return array<string,string[]>
     */
    private static function map()
    {
        return array(
            'OWNER'           => array('*'),
            'ADMIN'           => array('*'),
            'PRESIDENTE'      => array('read', 'org.view', 'members.view', 'governance.view'),
            'SEGRETERIA'      => array('read', 'org.view', 'members.view', 'members.invite', 'documents.manage'),
            'TESORIERE'       => array('read', 'org.view', 'accounting.view', 'accounting.manage'),
            'COMMERCIALISTA'  => array('read', 'org.view', 'accounting.view'),
            'PROJECT_MANAGER' => array('read', 'org.view', 'projects.manage'),
            'RESP_EVENTI'     => array('read', 'org.view', 'events.manage'),
            'CATALOGATORE'    => array('read', 'org.view', 'museum.catalog'),
            'BIBLIOTECARIO'   => array('read', 'org.view', 'library.manage'),
            'COMUNICAZIONE'   => array('read', 'org.view', 'reputation.view'),
            'READ_ONLY'       => array('read', 'org.view'),
        );
    }

    /**
     * Whether a role code is a known preset.
     *
     * @param  string $role
     * @return bool
     */
    public static function isValid($role)
    {
        return in_array($role, self::PRESET, true);
    }

    /**
     * Granular permissions granted by a role.
     *
     * @param  string $role
     * @return string[]
     */
    public static function permissions($role)
    {
        $m = self::map();
        return isset($m[$role]) ? $m[$role] : array();
    }
}
