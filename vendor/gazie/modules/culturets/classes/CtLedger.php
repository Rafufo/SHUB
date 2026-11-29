<?php
/*
 * CulturaETS — native prima nota (movimenti contabili) READ access over the GAzie server data.
 * UI is 100% CulturaETS; data comes from GAzie's own tables (<prefix>tesmov head + <prefix>rigmoc
 * rows, causale label via <prefix>caucon). READ ONLY: posting entries stays in the fiscal engine
 * (double-entry balance, VAT registers, journal sequence) and is never reimplemented.
 * Requires GAzie's datlib to be loaded (app.php guarantees it).
 */
class CtLedger
{
    /**
     * List accounting entries (heads), newest first, with causale description.
     * @return array<int,array>
     */
    public static function listAll($search = '', $limit = 200)
    {
        global $gTables;
        $t = $gTables['tesmov']; $cc = $gTables['caucon'];
        $where = '1';
        $search = trim((string) $search);
        if ($search !== '') {
            $s = addslashes($search);
            $where = "(t.descri LIKE '%$s%' OR t.numdoc LIKE '%$s%' OR cc.descri LIKE '%$s%')";
        }
        $limit = (int) $limit;
        $sql = "SELECT t.id_tes, t.numdoc, t.datreg, t.descri, t.caucon, cc.descri AS causale,
                   (SELECT COALESCE(SUM(r.import),0) FROM " . $gTables['rigmoc'] . " r WHERE r.id_tes=t.id_tes AND r.darave='D') AS totdare
                FROM $t t LEFT JOIN $cc cc ON cc.codice = t.caucon
                WHERE $where ORDER BY t.datreg DESC, t.id_tes DESC LIMIT $limit";
        $res = gaz_dbi_query($sql);
        $out = array();
        while ($res && ($row = gaz_dbi_fetch_array($res))) { $out[] = $row; }
        return $out;
    }

    /** Head + causale + rows (account, D/A, amount) for one entry, or null. */
    public static function find($idTes)
    {
        global $gTables;
        $t = $gTables['tesmov']; $cc = $gTables['caucon'];
        $id = (int) $idTes;
        $res = gaz_dbi_query("SELECT t.*, cc.descri AS causale FROM $t t LEFT JOIN $cc cc ON cc.codice=t.caucon WHERE t.id_tes=$id LIMIT 1");
        $head = $res ? gaz_dbi_fetch_array($res) : null;
        if (!$head) { return null; }
        $rows = array(); $dare = 0.0; $avere = 0.0;
        $rs = gaz_dbi_query("SELECT darave, codcon, import FROM " . $gTables['rigmoc'] . " WHERE id_tes=$id ORDER BY id_rig");
        while ($rs && ($row = gaz_dbi_fetch_array($rs))) {
            if ($row['darave'] === 'D') { $dare += (float) $row['import']; } else { $avere += (float) $row['import']; }
            $rows[] = $row;
        }
        $head['rows'] = $rows;
        $head['tot_dare'] = $dare;
        $head['tot_avere'] = $avere;
        return $head;
    }
}
