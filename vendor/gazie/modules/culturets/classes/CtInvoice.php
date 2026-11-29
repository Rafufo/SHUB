<?php
/*
 * CulturaETS — native invoice (Fatture) READ access over the GAzie server data.
 * UI is 100% CulturaETS; data comes from GAzie's own tables (<prefix>tesdoc head +
 * <prefix>rigdoc rows, customer name via clfoco/anagra). READ ONLY: issuing/posting an
 * invoice stays in the fiscal engine (numbering, VAT, e-invoice/SdI) and is never reimplemented.
 * Requires GAzie's datlib to be loaded (app.php guarantees it).
 */
class CtInvoice
{
    /** Document type labels shown in CulturaETS. */
    public static $types = array('FAI' => 'Fattura', 'FNC' => 'Nota di credito', 'FND' => 'Nota di debito');

    /**
     * List sales documents of a given type, newest first, with computed taxable amount.
     * @return array<int,array>
     */
    public static function listAll($search = '', $tipdoc = 'FAI', $limit = 200)
    {
        global $gTables;
        $t = $gTables['tesdoc']; $r = $gTables['rigdoc']; $c = $gTables['clfoco']; $a = $gTables['anagra'];
        $td = addslashes((string) $tipdoc);
        $where = "t.tipdoc = '$td'";
        $search = trim((string) $search);
        if ($search !== '') {
            $s = addslashes($search);
            $where .= " AND (t.numdoc LIKE '%$s%' OR a.ragso1 LIKE '%$s%')";
        }
        $limit = (int) $limit;
        $sql = "SELECT t.id_tes, t.numdoc, t.datemi, t.tipdoc, t.clfoco, a.ragso1,
                   (SELECT COALESCE(SUM(x.quanti*x.prelis*(1-x.sconto/100)),0) FROM $r x WHERE x.id_tes=t.id_tes) AS imponibile
                FROM $t t
                LEFT JOIN $c c ON c.codice = t.clfoco
                LEFT JOIN $a a ON a.id = c.id_anagra
                WHERE $where ORDER BY t.datemi DESC, t.numdoc DESC LIMIT $limit";
        $res = gaz_dbi_query($sql);
        $out = array();
        while ($res && ($row = gaz_dbi_fetch_array($res))) { $out[] = $row; }
        return $out;
    }

    /** Head + customer + rows + computed totals for one document, or null. */
    public static function find($idTes)
    {
        global $gTables;
        $t = $gTables['tesdoc']; $r = $gTables['rigdoc']; $c = $gTables['clfoco']; $a = $gTables['anagra'];
        $id = (int) $idTes;
        $res = gaz_dbi_query("SELECT t.*, a.ragso1, a.pariva, a.codfis, a.indspe, a.citspe, a.prospe
                              FROM $t t LEFT JOIN $c c ON c.codice=t.clfoco LEFT JOIN $a a ON a.id=c.id_anagra
                              WHERE t.id_tes=$id LIMIT 1");
        $head = $res ? gaz_dbi_fetch_array($res) : null;
        if (!$head) { return null; }
        $rows = array(); $imp = 0.0; $iva = 0.0;
        $rs = gaz_dbi_query("SELECT descri, quanti, prelis, sconto, pervat, unimis FROM $r WHERE id_tes=$id ORDER BY nrow");
        while ($rs && ($row = gaz_dbi_fetch_array($rs))) {
            $rowimp = (float) $row['quanti'] * (float) $row['prelis'] * (1 - (float) $row['sconto'] / 100);
            $rowiva = $rowimp * (float) $row['pervat'] / 100;
            $row['imponibile'] = $rowimp; $imp += $rowimp; $iva += $rowiva;
            $rows[] = $row;
        }
        $head['rows'] = $rows;
        $head['tot_imponibile'] = $imp;
        $head['tot_iva'] = $iva;
        $head['tot_totale'] = $imp + $iva;
        return $head;
    }

    public static function typeLabel($t) { return isset(self::$types[$t]) ? self::$types[$t] : $t; }
}
