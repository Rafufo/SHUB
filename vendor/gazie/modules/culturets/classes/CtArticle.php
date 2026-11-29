<?php
/*
 * CulturaETS — native article (Prodotti e servizi) READ access over the GAzie server data.
 * UI is 100% CulturaETS; data comes from GAzie's own tables (<prefix>artico joined with
 * <prefix>aliiva for the VAT label). Read-only for now (list + detail); create/edit will be
 * added with the reference selects (VAT / UoM / group) and safe engine defaults.
 * Requires GAzie's datlib to be already loaded (app.php guarantees it).
 */
class CtArticle
{
    /**
     * List articles of the current company (optional free-text filter), by description.
     * @return array<int,array>
     */
    public static function listAll($search = '', $limit = 200)
    {
        global $gTables;
        $art = $gTables['artico'];
        $iva = $gTables['aliiva'];
        $where = "a.iso_country = 'IT'";
        $search = trim((string) $search);
        if ($search !== '') {
            $s = addslashes($search);
            $where .= " AND (a.descri LIKE '%$s%' OR a.codice LIKE '%$s%' OR a.barcode LIKE '%$s%')";
        }
        $limit = (int) $limit;
        $sql = "SELECT a.codice, a.descri, a.unimis, a.preve1, a.good_or_service, i.aliquo
                FROM $art a LEFT JOIN $iva i ON i.codice = a.aliiva
                WHERE $where ORDER BY a.descri LIMIT $limit";
        $res = gaz_dbi_query($sql);
        $out = array();
        while ($res && ($r = gaz_dbi_fetch_array($res))) { $out[] = $r; }
        return $out;
    }

    /** Count all articles of the current company. */
    public static function total()
    {
        global $gTables;
        $res = gaz_dbi_query("SELECT COUNT(*) AS n FROM " . $gTables['artico'] . " WHERE iso_country = 'IT'");
        $r = $res ? gaz_dbi_fetch_array($res) : null;
        return $r ? (int) $r['n'] : 0;
    }

    /** One article by codice (iso IT), with VAT label, or null. */
    public static function find($codice)
    {
        global $gTables;
        $art = $gTables['artico'];
        $iva = $gTables['aliiva'];
        $c = addslashes((string) $codice);
        $sql = "SELECT a.*, i.aliquo AS iva_aliquo, i.descri AS iva_descri
                FROM $art a LEFT JOIN $iva i ON i.codice = a.aliiva
                WHERE a.codice = '$c' AND a.iso_country = 'IT' LIMIT 1";
        $res = gaz_dbi_query($sql);
        $row = $res ? gaz_dbi_fetch_array($res) : null;
        return $row ?: null;
    }

    /** Human label for good_or_service. */
    public static function kind($v)
    {
        return ((int) $v === 2) ? 'Servizio' : 'Bene';
    }

    /** VAT rates for the select: [{codice,label}]. */
    public static function vatRates()
    {
        global $gTables;
        $res = gaz_dbi_query("SELECT codice, aliquo, descri FROM " . $gTables['aliiva'] . " ORDER BY codice");
        $out = array();
        while ($res && ($r = gaz_dbi_fetch_array($res))) {
            $out[] = array('codice' => (int) $r['codice'], 'label' => $r['descri'] ?: (rtrim(rtrim(number_format((float) $r['aliquo'], 2, ',', ''), '0'), ',') . '%'));
        }
        return $out;
    }

    /**
     * Create an article reusing an existing row as a structural template (valid FKs/defaults),
     * then overriding the user-facing fields. Returns true, or false on failure/duplicate.
     */
    public static function create(array $d)
    {
        global $gTables;
        $codice = trim((string) ($d['codice'] ?? ''));
        $descri = trim((string) ($d['descri'] ?? ''));
        if ($codice === '' || $descri === '') { return false; }
        if (self::find($codice)) { return false; } // duplicate code
        $res = gaz_dbi_query("SELECT * FROM " . $gTables['artico'] . " WHERE iso_country='IT' LIMIT 1");
        $tpl = $res ? gaz_dbi_fetch_array($res) : null;
        if (!$tpl) { return false; }
        $v = self::apply($tpl, $d);
        $v['codice'] = $codice;
        $v['iso_country'] = 'IT';
        $v['barcode'] = trim((string) ($d['barcode'] ?? ''));
        $v['image'] = null; $v['custom_field'] = null; $v['ref_ecommerce_id_product'] = ''; $v['sort_order'] = 0;
        $v['sconto'] = 0; $v['last_cost'] = 0; $v['scorta'] = 0; $v['riordino'] = 0;
        gaz_dbi_table_insert('artico', $v);
        return true;
    }

    /** Update an article's user-facing fields (tenant-scoped by codice). */
    public static function update($codice, array $d)
    {
        $cur = self::find($codice);
        if (!$cur) { return false; }
        if (trim((string) ($d['descri'] ?? '')) === '') { return false; }
        $v = self::apply($cur, $d);
        // gaz_dbi_table_update needs the codice key; iso_country stays IT.
        gaz_dbi_table_update('artico', $cur['codice'], $v);
        return true;
    }

    /** Overlay the editable fields onto a base row. */
    private static function apply(array $base, array $d)
    {
        $v = $base;
        unset($v['iva_aliquo'], $v['iva_descri']); // join-only columns
        $v['descri'] = trim((string) ($d['descri'] ?? $base['descri']));
        $v['unimis'] = trim((string) ($d['unimis'] ?? $base['unimis'])) ?: 'pz';
        $v['uniacq'] = $v['unimis'];
        $v['good_or_service'] = ((int) ($d['good_or_service'] ?? $base['good_or_service']) === 2) ? 2 : 1;
        $v['aliiva'] = (int) ($d['aliiva'] ?? $base['aliiva']);
        foreach (array('preacq', 'preve1', 'preve2', 'preve3') as $p) {
            if (array_key_exists($p, $d)) { $v[$p] = ($d[$p] === '' || $d[$p] === null) ? 0 : (float) $d[$p]; }
        }
        return $v;
    }
}
