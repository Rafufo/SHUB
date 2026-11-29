<?php
/*
 * CulturaETS — accounting adapter (ACCOUNTING_FISCAL.md).
 * Prima nota, piano dei conti, scadenzario, banca/cassa and cespiti are NOT reimplemented:
 * CulturaETS reuses GAzie's native contabilità (module contab), the single ledger that
 * guarantees Dare/Avere quadrature, esercizio, causali and audit. This adapter only exposes
 * coherent, tenant-scoped, permission-gated entry points. It writes no accounting rows, so
 * there is no second ledger and no risk of breaking quadrature.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtModuleGuard.php');

class CtAccounting
{
    /** GAzie modules/ root-relative screens. */
    const SCREENS = array(
        'prima_nota' => array('label' => 'Prima nota', 'module' => 'contab/admin_movcon.php'),
        'pdc' => array('label' => 'Piano dei conti', 'module' => 'contab/admin_piacon.php'),
        'scadenzario' => array('label' => 'Scadenzario', 'module' => 'contab/expiry.php'),
        'banca_cassa' => array('label' => 'Banca / Cassa', 'module' => 'contab/payment.php'),
        'cespiti' => array('label' => 'Cespiti', 'module' => 'acquis/admin_assets.php'),
    );

    /**
     * Tenant-scoped, permission-gated accounting entry points for a user.
     * Only returned when the user holds the accounting.view permission in this org.
     *
     * @param  int    $orgId
     * @param  string $userName
     * @return array<int,array{key:string,label:string,module:string,url:string,company_id:int}>
     */
    public static function entryPoints($orgId, $userName)
    {
        $companyId = self::gazieCompanyId($orgId);
        if ($companyId <= 0) {
            return array();
        }
        // Permission + entitlement (accounting is a BASE module).
        if (!CtModuleGuard::canAccess($orgId, $userName, 'accounting', 'accounting.view')) {
            return array();
        }
        $out = array();
        foreach (self::SCREENS as $key => $s) {
            $out[] = array(
                'key' => $key,
                'label' => $s['label'],
                'module' => $s['module'],
                'url' => '../../' . $s['module'],
                'company_id' => (int) $companyId,
            );
        }
        return $out;
    }

    /**
     * True: the ledger is entirely GAzie's (CulturaETS keeps no parallel accounting store).
     *
     * @return bool
     */
    public static function reusesGazieLedger()
    {
        return !method_exists(__CLASS__, 'post') && !self::hasSecondLedger();
    }

    /**
     * Whether any local CulturaETS table duplicates the accounting ledger.
     *
     * @return bool
     */
    public static function hasSecondLedger()
    {
        $db = CtDb::conn();
        $candidates = array('ct_movcon', 'ct_movimenti', 'ct_prima_nota', 'ct_piano_conti', 'ct_scadenze', 'ct_cespiti', 'ct_ledger');
        foreach ($candidates as $t) {
            $res = mysqli_query($db, "SHOW TABLES LIKE '" . mysqli_real_escape_string($db, $t) . "'");
            if ($res && mysqli_num_rows($res) > 0) {
                return true;
            }
        }
        return false;
    }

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
     * Absolute filesystem path of a GAzie module screen (existence checks).
     *
     * @param  string $modulePath
     * @return string
     */
    public static function gaziePath($modulePath)
    {
        return realpath(__DIR__ . '/../..') . '/' . $modulePath;
    }
}
