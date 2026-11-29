<?php
/*
 * CulturaETS — commercial documents adapter (PRODUCT_SPEC.md, ACCOUNTING_FISCAL.md).
 * Sales documents (preventivo, ordine, DDT, fattura, nota di credito) are NOT reimplemented:
 * CulturaETS reuses GAzie's native document engine (module vendit), which is the single place
 * that performs fiscal posting to contabilità. This adapter only exposes coherent, tenant-scoped
 * entry points; it never writes accounting entries, so there is no duplicate fiscal posting.
 * A proforma, if surfaced, is explicitly NON-fiscal (no ledger posting, no VAT liability).
 */
require_once(__DIR__ . '/CtDb.php');

class CtCommercialDocs
{
    /** GAzie modules/ root-relative screens. */
    const GAZIE_BROVEN = 'vendit/admin_broven.php'; // preventivi/ordini
    const GAZIE_DOCVEN = 'vendit/admin_docven.php'; // DDT/fatture/note

    /**
     * Ordered commercial document types, each mapped to its GAzie screen + tipdoc code.
     * 'fiscal' => true means the GAzie engine posts it to the fiscal ledger.
     *
     * @return array<int,array{key:string,label:string,module:string,tipdoc:string,fiscal:bool}>
     */
    public static function docTypes()
    {
        return array(
            array('key' => 'preventivo', 'label' => 'Preventivo', 'module' => self::GAZIE_BROVEN, 'tipdoc' => 'VPR', 'fiscal' => false),
            array('key' => 'ordine', 'label' => 'Ordine', 'module' => self::GAZIE_BROVEN, 'tipdoc' => 'VOR', 'fiscal' => false),
            array('key' => 'ddt', 'label' => 'DDT', 'module' => self::GAZIE_DOCVEN, 'tipdoc' => 'DDT', 'fiscal' => false),
            array('key' => 'fattura', 'label' => 'Fattura', 'module' => self::GAZIE_DOCVEN, 'tipdoc' => 'FAI', 'fiscal' => true),
            array('key' => 'nota_credito', 'label' => 'Nota di credito', 'module' => self::GAZIE_DOCVEN, 'tipdoc' => 'FNC', 'fiscal' => true),
            // Proforma: optional, explicitly NON-fiscal (no posting, no VAT liability).
            array('key' => 'proforma', 'label' => 'Proforma', 'module' => self::GAZIE_BROVEN, 'tipdoc' => 'VPR', 'fiscal' => false),
        );
    }

    /**
     * Tenant-scoped entry points into the GAzie document engine.
     *
     * @param  int $orgId
     * @return array<int,array{key:string,label:string,module:string,tipdoc:string,fiscal:bool,url:string,company_id:int}>
     */
    public static function entryPoints($orgId)
    {
        $companyId = self::gazieCompanyId($orgId);
        if ($companyId <= 0) {
            return array();
        }
        $out = array();
        foreach (self::docTypes() as $d) {
            $d['url'] = '../../' . $d['module'] . '?tipdoc=' . rawurlencode($d['tipdoc']);
            $d['company_id'] = (int) $companyId;
            $out[] = $d;
        }
        return $out;
    }

    /**
     * Whether a document type posts to the fiscal ledger (proforma/preventivo/ordine do not).
     *
     * @param  string $key
     * @return bool
     */
    public static function postsToFiscal($key)
    {
        foreach (self::docTypes() as $d) {
            if ($d['key'] === $key) {
                return (bool) $d['fiscal'];
            }
        }
        return false;
    }

    /**
     * True: fiscal posting is delegated entirely to GAzie (CulturaETS adds no parallel posting).
     *
     * @return bool
     */
    public static function reusesGazieFiscalPosting()
    {
        // The adapter deliberately exposes no method that writes accounting/document rows.
        return !method_exists(__CLASS__, 'post') && !self::hasLocalDocs();
    }

    /**
     * Whether any local CulturaETS table duplicates commercial-document/posting data.
     *
     * @return bool
     */
    public static function hasLocalDocs()
    {
        $db = CtDb::conn();
        $candidates = array('ct_documenti', 'ct_fatture', 'ct_tesdoc', 'ct_righdoc', 'ct_movimenti_contabili');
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
