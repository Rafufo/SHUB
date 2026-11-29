<?php
/*
 * CulturaETS — accounting reports adapter (ACCOUNTING_FISCAL.md).
 * Exposes GAzie's existing Libro Giornale, registri IVA, liquidazione IVA and balance/
 * situations reports, tenant-scoped and exercise-filterable. Each report carries a CLEAR status
 * label: these are informational/on-demand printouts and CulturaETS makes NO claim of legal/
 * fiscal validity (the legally valid document is GAzie's finalized/stamped print). No report
 * writes accounting rows.
 */
require_once(__DIR__ . '/CtDb.php');

class CtAccountingReports
{
    /**
     * Non-legal-validity disclaimer applied to every exposed report.
     */
    const INFORMATIVE_LABEL = 'Stampa informativa — non sostituisce il documento fiscale definitivo/vidimato';

    /**
     * Available reports (GAzie modules/ root-relative screens).
     *
     * @return array<int,array{key:string,label:string,module:string,exercise_filter:bool,legal_valid:bool,status_label:string}>
     */
    public static function reports()
    {
        $defs = array(
            array('key' => 'libro_giornale', 'label' => 'Libro Giornale', 'module' => 'contab/stampa_libgio.php'),
            array('key' => 'registri_iva', 'label' => 'Registri IVA', 'module' => 'contab/stampa_regiva.php'),
            array('key' => 'liquidazione_iva', 'label' => 'Liquidazione IVA', 'module' => 'contab/stampa_liqiva.php'),
            array('key' => 'situazione_conti', 'label' => 'Situazione conti / Bilancio di verifica', 'module' => 'contab/stampa_piacon.php'),
            array('key' => 'situazione_contabile', 'label' => 'Situazione contabile', 'module' => 'contab/report_movcon.php'),
        );
        $out = array();
        foreach ($defs as $d) {
            $d['exercise_filter'] = true;
            $d['legal_valid'] = false; // CulturaETS never claims legal validity for these views
            $d['status_label'] = self::INFORMATIVE_LABEL;
            $out[] = $d;
        }
        return $out;
    }

    /**
     * Tenant-scoped entry points into the GAzie reports, filtered by exercise.
     *
     * @param  int      $orgId
     * @param  int|null $exercise Exercise year (e.g. 2025); appended as a filter when given
     * @return array<int,array>
     */
    public static function entryPoints($orgId, $exercise = null)
    {
        $companyId = self::gazieCompanyId($orgId);
        if ($companyId <= 0) {
            return array();
        }
        $out = array();
        foreach (self::reports() as $r) {
            $url = '../../' . $r['module'];
            if ($exercise !== null) {
                $url .= '?esercizio=' . rawurlencode((string) (int) $exercise);
            }
            $r['url'] = $url;
            $r['company_id'] = (int) $companyId;
            $r['exercise'] = $exercise !== null ? (int) $exercise : null;
            $out[] = $r;
        }
        return $out;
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
