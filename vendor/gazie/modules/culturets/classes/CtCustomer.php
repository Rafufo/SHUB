<?php
/*
 * CulturaETS — native customer (Clienti) access.
 * The UI is 100% CulturaETS; the DATA and business rules come from GAzie's own server logic
 * (the Anagrafica class + gaz_anagra / <prefix>clfoco tables). No parallel data model, no
 * duplicated accounting: creation reuses GAzie's Anagrafica::anagra_to_clfoco, updates reuse
 * Anagrafica::updatePartners. Tenant = the current GAzie company (parsed from $gTables).
 *
 * Requires GAzie's datlib to be already loaded (function.inc.php provides Anagrafica + gaz_dbi_*),
 * which app.php guarantees.
 */
class CtCustomer
{
    /** Fields of gaz_anagra we expose in the CulturaETS form. */
    private static $fields = array(
        'ragso1', 'ragso2', 'sexper', 'indspe', 'capspe', 'citspe', 'prospe', 'country',
        'pariva', 'codfis', 'telefo', 'cell', 'e_mail', 'pec_email',
    );

    /** [companyCode, mascli] for the current GAzie company. */
    private static function ctx()
    {
        global $gTables;
        $code = 0;
        if (isset($gTables['clfoco']) && preg_match('/_(\d{3})clfoco$/', $gTables['clfoco'], $m)) {
            $code = (int) $m[1];
        }
        $az = $code ? gaz_dbi_get_row($gTables['aziend'], 'codice', $code) : null;
        return array($code, $az ? (int) $az['mascli'] : 0);
    }

    /** Customer "mastro" code, or 0 if unavailable. */
    public static function mastro() { list(, $m) = self::ctx(); return $m; }

    /**
     * List customers of the current company (optional free-text filter), by name.
     * @return array<int,array>
     */
    public static function listAll($search = '', $limit = 500)
    {
        list(, $mascli) = self::ctx();
        if ($mascli <= 0) { return array(); }
        $where = 'codice BETWEEN ' . $mascli . '000000 AND ' . $mascli . '999999';
        $search = trim((string) $search);
        if ($search !== '') {
            $s = addslashes($search);
            $where .= " AND (ragso1 LIKE '%$s%' OR ragso2 LIKE '%$s%' OR pariva LIKE '%$s%' OR codfis LIKE '%$s%')";
        }
        $an = new Anagrafica();
        return $an->queryPartners('*', $where, 'ragso1', (int) $limit);
    }

    /** One customer by its clfoco codice, or null. */
    public static function find($codice)
    {
        list(, $mastro) = self::ctx();
        if ($mastro <= 0 || (int) $codice < $mastro * 1000000
            || (int) $codice > $mastro * 1000000 + 999999) { return null; }
        $an = new Anagrafica();
        $row = $an->getPartner((int) $codice);
        return $row ?: null;
    }

    /**
     * Create a customer (anagrafica + clfoco) reusing GAzie's own creation path.
     * @return int  new codice, or 0 on failure
     */
    public static function create(array $data)
    {
        list(, $mascli) = self::ctx();
        if ($mascli <= 0) { return 0; }
        $v = self::clean($data);
        if ($v['ragso1'] === '') { return 0; }
        // Full anagra template so NOT NULL columns we don't expose keep valid defaults.
        $v = array_merge(gaz_dbi_fields('anagra'), $v);
        unset($v['id']);
        gaz_dbi_insert_anagra($v);
        $v['id_anagra'] = gaz_dbi_last_id();
        $an = new Anagrafica();
        return (int) $an->anagra_to_clfoco($v, $mascli);
    }

    /** Update an existing customer (tenant-scoped by codice range). @return bool */
    public static function update($codice, array $data)
    {
        $cur = self::find($codice);
        if (!$cur) { return false; }
        $v = self::clean($data);
        if ($v['ragso1'] === '') { return false; }
        $v['id_anagra'] = (int) $cur['id_anagra'];
        $an = new Anagrafica();
        $an->updatePartners((int) $codice, $v);
        return true;
    }

    /** Whitelist + normalize the exposed fields. */
    private static function clean(array $d)
    {
        $v = array();
        foreach (self::$fields as $k) { $v[$k] = isset($d[$k]) ? trim((string) $d[$k]) : ''; }
        if ($v['sexper'] !== 'F') { $v['sexper'] = 'G'; }
        if ($v['country'] === '') { $v['country'] = 'IT'; }
        return $v;
    }
}
