<?php
function publicSupport($a) {
    global $admin_aziend;
    $year=(int)($a['year']??0);
    checkInput($year>=2018 && $year<=9998,'Anno non valido.');
    $bank=(int)$admin_aziend['masban'];
    $movements=rows("SELECT t.id,t.paid,t.amount,t.entry_id,t.reversal,t.reversed_on,t.reason,
        a.id AS award,a.project,a.funder,a.act_ref,
        (SELECT MIN(r.id_rig) FROM gaz_001rigmoc r WHERE r.id_tes=t.entry_id
          AND r.darave='D' AND r.codcon=t.treasury AND r.codcon DIV 1000000=$bank) AS bank_line,
        EXISTS(SELECT 1 FROM gaz_001tesmov m JOIN gaz_001rigmoc r ON r.id_tes=m.id_tes
          WHERE m.id_tes=t.entry_id AND m.datreg=t.paid AND r.darave='D'
          AND r.codcon=t.treasury AND r.import=t.amount) AS ledger_ok
        FROM shub_award_payment t JOIN shub_award_part p ON p.id=t.part
        JOIN shub_award a ON a.id=p.award WHERE t.paid BETWEEN ? AND ?
        ORDER BY t.paid,t.id",[sprintf('%04d-01-01',$year),sprintf('%04d-12-31',$year)]);
    return ['rows'=>$movements,'issuer'=>[
        'name'=>trim($admin_aziend['ragso1'].' '.($admin_aziend['ragso2']??'')),
        'tax'=>trim($admin_aziend['codfis'])]];
}
