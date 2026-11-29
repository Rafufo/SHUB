<?php
/*
 * CulturaETS — anagrafiche adapter (MODULES.md, ARCHITECTURE.md).
 * Customer/supplier master data is NOT duplicated: CulturaETS reuses GAzie's native
 * anagrafiche (clienti in module vendit, fornitori in module acquis). This adapter only
 * exposes coherent CulturaETS entry points into those GAzie screens, scoped to the tenant's
 * GAzie company (1:1 organization<->company mapping). No local customer/supplier tables exist.
 */
require_once(__DIR__ . '/CtDb.php');

class CtAnagrafiche
{
    /** GAzie native master-data screens (path relative to the GAzie modules/ root). */
    const GAZIE_CUSTOMERS = 'vendit/admin_client.php';
    const GAZIE_SUPPLIERS = 'acquis/admin_fornit.php';

    /**
     * The GAzie company id backing an organization (tenant mapping). 0 if unknown.
     *
     * @param  int $orgId
     * @return int
     */
    public static function gazieCompanyId($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT gazie_company_id FROM `ct_organizations` WHERE id = ? LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }

    /**
     * Coherent CulturaETS entry points into the GAzie anagrafiche for a tenant.
     * Each points at a real GAzie screen (no placeholder), scoped to the tenant's company.
     *
     * @param  int $orgId
     * @return array<int,array{key:string,label:string,module:string,url:string,company_id:int}>
     */
    public static function entryPoints($orgId)
    {
        $companyId = self::gazieCompanyId($orgId);
        if ($companyId <= 0) {
            return array();
        }
        return array(
            self::point('clienti', 'Clienti', self::GAZIE_CUSTOMERS, $companyId),
            self::point('fornitori', 'Fornitori', self::GAZIE_SUPPLIERS, $companyId),
        );
    }

    /**
     * Absolute filesystem path of a GAzie module screen (for existence checks / includes).
     *
     * @param  string $modulePath e.g. self::GAZIE_CUSTOMERS
     * @return string
     */
    public static function gaziePath($modulePath)
    {
        // __DIR__ = modules/culturets/classes -> up two to the GAzie modules/ root.
        return realpath(__DIR__ . '/../..') . '/' . $modulePath;
    }

    /**
     * True while master data is delegated to GAzie (no local customer/supplier store).
     *
     * @return bool
     */
    public static function reusesGazie()
    {
        return !self::hasLocalMasterData();
    }

    /**
     * Whether any local CulturaETS table duplicates customer/supplier master data.
     * There must be none: anagrafiche belong to GAzie.
     *
     * @return bool
     */
    public static function hasLocalMasterData()
    {
        $db = CtDb::conn();
        $candidates = array('ct_customers', 'ct_suppliers', 'ct_clienti', 'ct_fornitori', 'ct_anagrafiche');
        foreach ($candidates as $t) {
            $res = mysqli_query($db, "SHOW TABLES LIKE '" . mysqli_real_escape_string($db, $t) . "'");
            if ($res && mysqli_num_rows($res) > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param  string $key
     * @param  string $label
     * @param  string $modulePath
     * @param  int    $companyId
     * @return array
     */
    private static function point($key, $label, $modulePath, $companyId)
    {
        // GAzie scopes by the authenticated session company; the company id is carried so the
        // caller can assert/enforce the correct tenant context before handing off.
        $url = '../../' . $modulePath;
        return array(
            'key' => $key,
            'label' => $label,
            'module' => $modulePath,
            'url' => $url,
            'company_id' => (int) $companyId,
        );
    }
}
