<?php
/*
 * CulturaETS — products/services adapter (MODULES.md).
 * Products and services are NOT reimplemented: CulturaETS reuses GAzie's native articoli
 * (module magazz), where beni and servizi are managed. This adapter exposes coherent
 * CulturaETS entry points into those GAzie screens, scoped to the tenant's GAzie company
 * (1:1 organization<->company mapping). No local product/service tables exist.
 */
require_once(__DIR__ . '/CtDb.php');

class CtProducts
{
    /** GAzie native screens (path relative to the GAzie modules/ root). */
    const GAZIE_ARTICOLI = 'magazz/admin_artico.php';
    const GAZIE_CATEGORIE = 'magazz/admin_catmer.php';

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
     * Coherent CulturaETS entry points into the GAzie articoli for a tenant.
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
            self::point('articoli', 'Prodotti e servizi', self::GAZIE_ARTICOLI, $companyId),
            self::point('categorie', 'Categorie', self::GAZIE_CATEGORIE, $companyId),
        );
    }

    /**
     * Absolute filesystem path of a GAzie module screen (existence checks / includes).
     *
     * @param  string $modulePath
     * @return string
     */
    public static function gaziePath($modulePath)
    {
        // __DIR__ = modules/culturets/classes -> up two to the GAzie modules/ root.
        return realpath(__DIR__ . '/../..') . '/' . $modulePath;
    }

    /**
     * True while product/service data is delegated to GAzie (no local store).
     *
     * @return bool
     */
    public static function reusesGazie()
    {
        return !self::hasLocalCatalog();
    }

    /**
     * Whether any local CulturaETS table duplicates product/service master data.
     *
     * @return bool
     */
    public static function hasLocalCatalog()
    {
        $db = CtDb::conn();
        $candidates = array('ct_products', 'ct_services', 'ct_articoli', 'ct_prodotti', 'ct_servizi');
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
