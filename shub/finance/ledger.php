<?php
function periodLedger($a) {
    $from = feeDate($a['from']);
    $to = feeDate($a['to']);
    checkInput($from <= $to, 'La data finale precede quella iniziale.');
    $source = ' FROM gaz_001rigmoc r JOIN gaz_001tesmov t ON t.id_tes=r.id_tes
                LEFT JOIN gaz_001clfoco c ON c.codice=r.codcon ';
    $accounts = rows("SELECT codcon,descri,opening,debit,credit FROM (SELECT r.codcon,c.descri,
        SUM(IF(t.datreg < ?, IF(r.darave='D',r.import,-r.import),0)) AS opening,
        SUM(IF(t.datreg >= ? AND r.darave='D',r.import,0)) AS debit,
        SUM(IF(t.datreg >= ? AND r.darave='A',r.import,0)) AS credit, MAX(t.datreg) AS latest
        $source WHERE t.datreg <= ? GROUP BY r.codcon,c.descri) ledger
        WHERE opening <> 0 OR latest >= ? ORDER BY codcon",
        [$from,$from,$from,$to,$from]);
    $source .= ' WHERE t.datreg BETWEEN ? AND ? ';
    $lines = [];
    if ($a['account'] !== '') {
        $lines = rows("SELECT r.id_rig,t.id_tes,t.datreg,t.descri,t.numdoc,r.darave,r.import $source
            AND r.codcon=? ORDER BY t.datreg,t.id_tes,r.id_rig", [$from,$to,$a['account']]);
    }
    $entry = [];
    if ($a['entry'] !== '') {
        checkInput(one("SELECT t.id_tes $source AND t.id_tes=? AND r.codcon=? LIMIT 1",
            [$from,$to,$a['entry'],$a['account']]), 'Scrittura assente nel conto e periodo selezionati.');
        $entry = journal($a['entry']);
    }
    return ['accounts'=>$accounts,'lines'=>$lines,'entry'=>$entry];
}
