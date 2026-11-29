<?php
function treasuryAccounts() {
    global $admin_aziend;
    return rows("SELECT codice,descri FROM gaz_001clfoco WHERE codice=? OR
        (codice DIV 1000000=? AND MOD(codice,1000000)>0) ORDER BY codice",
        [$admin_aziend['cassa_'],$admin_aziend['masban']]);
}
function treasuryTransfer($a) {
    $from=(string)($a['source']??'');
    $to=(string)($a['destination']??'');
    $accounts=array_map('strval',array_column(treasuryAccounts(),'codice'));
    checkInput($from!==$to && in_array($from,$accounts,true) && in_array($to,$accounts,true),
        'Seleziona due conti di tesoreria diversi.');
    $amount=moneyInput($a['amount']??'',2,99999999);
    $date=feeDate($a['date']??'');
    $description=grantText($a['description']??'',50);
    $entry=tesmovInsert(['caucon'=>'GIR','descri'=>$description,'datreg'=>$date,'datdoc'=>$date]);
    rigmocInsert(['id_tes'=>$entry,'darave'=>'A','codcon'=>$from,'import'=>$amount]);
    rigmocInsert(['id_tes'=>$entry,'darave'=>'D','codcon'=>$to,'import'=>$amount]);
    journal($entry);
    return ['entry'=>$entry];
}
function treasuryCatalog(){
    return ['accounts'=>treasuryAccounts(),'transfers'=>rows("SELECT t.id_tes,t.datreg,t.descri,
        src.descri AS origin,dst.descri AS destination,d.codcon,d.import
        FROM gaz_001tesmov t JOIN gaz_001rigmoc d ON d.id_tes=t.id_tes AND d.darave='D'
        JOIN gaz_001rigmoc a ON a.id_tes=t.id_tes AND a.darave='A'
        LEFT JOIN gaz_001clfoco src ON src.codice=a.codcon LEFT JOIN gaz_001clfoco dst ON dst.codice=d.codcon
        WHERE t.caucon='GIR' ORDER BY t.datreg DESC,t.id_tes DESC")];
}
