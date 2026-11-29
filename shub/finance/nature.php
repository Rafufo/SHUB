<?php
function natureAccounts(){
    $treasury=array_map('intval',array_column(treasuryAccounts(),'codice'));
    return array_values(array_filter(rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice DIV 100000000 IN (1,3,4)
        AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0 ORDER BY codice'),fn($row)=>!in_array((int)$row['codice'],$treasury,true)));
}

function natureWrite($a){
    global $link;
    $gift=volunteerId($a['gift']??'');
    $existing=one('SELECT * FROM shub_nature_posting WHERE gift=?',[$gift]);
    $reverse=$a['action']==='nature_reverse';
    if(!$reverse && $existing)return ['entry'=>$existing['entry']];
    if($reverse && $existing && $existing['reversal'])return ['entry'=>$existing['reversal']];
    $day=feeDate($a['date']??'');
    checkInput($day<=(new DateTimeImmutable('now',new DateTimeZone('Europe/Rome')))->format('Y-m-d'),'Indicare una data effettiva.');
    if($reverse){
        checkInput($existing && $day>=$existing['posted'],'Serve una scrittura della donazione e una data di storno valida.');
        [$debit,$credit,$amount]=[$existing['credit'],$existing['debit'],$existing['amount']];
        $description=grantText($a['reason']??'',65);
    }else{
        [$debit,$credit]=[(int)($a['debit']??0),(int)($a['credit']??0)];
        $accounts=array_map('intval',array_column(natureAccounts(),'codice'));
        checkInput(in_array($debit,$accounts,true) && in_array($credit,$accounts,true) && in_array(intdiv($debit,100000000),[1,3],true)
            && intdiv($credit,100000000)===4,'Seleziona conto del bene o costo e conto di provento, senza tesoreria.');
        $amount=number_format(feeAmount($a['amount']??'')/100,2,'.','');
        $description='Liberalita in natura n. '.(int)($a['number']??0);
    }
    $entry=tesmovInsert(['caucon'=>$reverse?'SLN':'LNA','descri'=>$description,'datreg'=>$day,'datdoc'=>$day]);
    rigmocInsert(['id_tes'=>$entry,'darave'=>'D','codcon'=>$debit,'import'=>$amount]);
    rigmocInsert(['id_tes'=>$entry,'darave'=>'A','codcon'=>$credit,'import'=>$amount]);
    journal($entry);
    if($reverse)$link->execute_query('UPDATE shub_nature_posting SET reversal=? WHERE gift=?',[$entry,$gift]);
    else $link->execute_query('INSERT INTO shub_nature_posting(gift,entry,amount,debit,credit,posted) VALUES(?,?,?,?,?,?)',[$gift,$entry,$amount,$debit,$credit,$day]);
    return ['entry'=>$entry];
}
