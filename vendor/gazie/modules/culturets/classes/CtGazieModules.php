<?php
/*
 * CulturaETS — accessible GAzie modules for the current user/company.
 * Reads GAzie's module registry (gaz_module) joined with per-user access (gaz_admin_module),
 * so every GAzie module the user may use is exposed inside the CulturaETS shell.
 */
require_once(__DIR__ . '/CtDb.php');

class CtGazieModules
{
    /** Italian labels for GAzie module folders. */
    private static $labels = array(
        'vendit' => 'Vendite', 'acquis' => 'Acquisti', 'contab' => 'Contabilità', 'magazz' => 'Magazzino',
        'finann' => 'Finanza', 'config' => 'Configurazione', 'inform' => 'Report & statistiche',
        'humres' => 'Risorse umane', 'suppor' => 'Assistenza', 'orderman' => 'Produzione / commesse',
        'fourzero' => 'Industria 4.0', 'lims' => 'Laboratorio (LIMS)', 'hospital' => 'Sanitario',
        'camp' => 'Campagne', 'cdc' => 'Centri di costo',
    );

    /**
     * Modules the given user can access in the company (access>0), excluding the root/admin module.
     * Returns [{name,label,url,icon}] ordered by GAzie weight.
     *
     * @param  int    $companyId
     * @param  string $user
     * @return array<int,array>
     */
    public static function forUser($companyId, $user)
    {
        $db = CtDb::conn();
        $companyId = (int) $companyId;
        $u = mysqli_real_escape_string($db, (string) $user);
        $sql = "SELECT m.name, m.link, m.icon
                FROM gaz_module m
                JOIN gaz_admin_module am ON am.moduleid = m.id AND am.adminid = '$u' AND am.company_id = $companyId AND am.access > 0
                WHERE m.name <> 'root'
                ORDER BY m.weight, m.id";
        $res = mysqli_query($db, $sql);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $name = $r['name'];
            $out[] = array(
                'name' => $name,
                'label' => isset(self::$labels[$name]) ? self::$labels[$name] : ucfirst($name),
                'url' => '../' . $name . '/' . $r['link'],
                'icon' => $r['icon'],
            );
        }
        return $out;
    }
}
