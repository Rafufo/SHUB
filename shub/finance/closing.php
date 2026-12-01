<?php
function adjustmentAccounts() {
    $treasury=array_map('intval',array_column(treasuryAccounts(),'codice'));
    return array_values(array_filter(rows("SELECT codice,descri FROM gaz_001clfoco
        WHERE codice DIV 100000000 IN (1,2,3,4) AND MOD(codice,1000000)>0
        AND COALESCE(id_anagra,0)=0 ORDER BY codice"), fn($r)=>!in_array((int)$r['codice'],$treasury,true)));
}

function adjustmentOrigin($id) {
    $header=one("SELECT id_tes,datreg,descri FROM gaz_001tesmov WHERE id_tes=? AND caucon NOT IN ('CHI','ZAM','ZAR')",[$id]);
    checkInput($header,'Prima nota originaria non disponibile.');
    return ['header'=>$header,'rows'=>journal($id)];
}

function closeAdjustment($a) {
    $day=feeDate($a['date']??'');
    $today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Rome')))->format('Y-m-d');
    checkInput($day<$today,'L’esercizio deve essere terminato.');
    $kind=$a['kind']??'';
    $groups=[
        'depreciation'=>[3,1], 'rateo_attivo'=>[1,4], 'rateo_passivo'=>[3,2],
        'risconto_attivo'=>[1,3], 'risconto_passivo'=>[4,2],
    ];
    checkInput(isset($groups[$kind])||in_array($kind,['correction','reverse'],true),'Tipo di assestamento non valido.');
    $catalog=array_map('intval',array_column(adjustmentAccounts(),'codice'));
    $lines=[];$balance=0;$accounts=[];
    $reference=grantText($a['reference']??'',160);
    if($kind==='reverse'){
        $id=(int)($a['entry']??0);
        checkInput(one("SELECT id_tes FROM gaz_001tesmov WHERE id_tes=? AND datreg=? AND caucon IN ('ZAM','ZAS')",[$id,$day]),'Assestamento originario non disponibile.');
        foreach(journal($id) as $r)$lines[]=[(int)$r['codcon'],$r['darave']==='D'?'A':'D',feeAmount($r['import'])];
    }else{
        $input=$a['lines']??[];
        checkInput(is_array($input)&&count($input)>=2&&count($input)<=20,'Indica da due a venti righe contabili.');
        foreach($input as $r){
            $code=(int)($r['account']??0);$side=$r['side']??'';$amount=feeAmount($r['amount']??'');
            checkInput(in_array($code,$catalog,true)&&!isset($accounts[$code])&&in_array($side,['D','A'],true),'Conto o segno non valido, oppure conto ripetuto.');
            $accounts[$code]=true;
            $lines[]=[$code,$side,$amount];$balance+=($side==='D'?1:-1)*$amount;
        }
        checkInput($balance===0,'La rettifica deve quadrare tra dare e avere.');
        if(isset($groups[$kind])){
            checkInput(count($lines)===2&&$lines[0][1]==='D'&&$lines[1][1]==='A'
                &&[intdiv($lines[0][0],100000000),intdiv($lines[1][0],100000000)]===$groups[$kind],'I conti non sono compatibili con il tipo di assestamento.');
        }
    }
    $entry=volunteerPost($day,$kind==='depreciation'?'ZAM':($kind==='reverse'?'ZAR':'ZAS'),$reference,$lines);
    $release=null;
    if(!empty($a['release'])){
        checkInput(in_array($kind,['rateo_attivo','rateo_passivo','risconto_attivo','risconto_passivo','reverse'],true),'Giroconto consentito solo per ratei e risconti.');
        $next=(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $opposite=array_map(fn($r)=>[$r[0],$r[1]==='D'?'A':'D',$r[2]],$lines);
        $release=volunteerPost($next,'ZAR','Giroconto '.$reference,$opposite);
    }
    return ['entry'=>$entry,'release'=>$release];
}

function closingPlan($date) {
    global $admin_aziend;
    $date=feeDate($date);
    $day=new DateTimeImmutable($date);
    checkInput($date < date('Y-m-d'),'Seleziona un esercizio terminato.');
    $start=$day->modify('+1 day')->modify('-1 year')->format('Y-m-d');
    $previous=one("SELECT MAX(datreg) AS day FROM gaz_001tesmov WHERE caucon='CHI'")['day'];
    if($previous){
        checkInput($previous<$date,'Esercizio già chiuso.');
        checkInput((new DateTimeImmutable($previous))->modify('+1 day')->format('Y-m-d')===$start,'Chiudere un esercizio annuale alla volta.');
        checkInput($start <= $date,'Intervallo non valido.');
    }else{
        checkInput(!one('SELECT id_tes FROM gaz_001tesmov WHERE datreg<? LIMIT 1',[$start]),
            'Sono presenti esercizi precedenti. Chiudere prima il più antico.');
    }
    $balances=rows("SELECT r.codcon,ROUND(100*SUM(IF(r.darave='D',r.import,-r.import)),0) AS cents
        FROM gaz_001rigmoc r JOIN gaz_001tesmov t ON t.id_tes=r.id_tes
        WHERE t.datreg BETWEEN ? AND ? GROUP BY r.codcon
        HAVING ROUND(100*SUM(IF(r.darave='D',r.import,-r.import)),0)<>0 ORDER BY r.codcon",[$start,$date]);
    checkInput($balances,'Nessun saldo da chiudere.');
    checkInput(!one("SELECT t.id_tes FROM gaz_001tesmov t LEFT JOIN gaz_001rigmoc r ON r.id_tes=t.id_tes
        WHERE t.datreg BETWEEN ? AND ? GROUP BY t.id_tes HAVING COUNT(r.id_rig)<2 OR SUM(IF(r.darave='D',r.import,-r.import))<>0 LIMIT 1",[$start,$date]),'Sono presenti prime note non quadrate.');
    $economic=[];$assets=[];
    foreach($balances as $row){
        $code=$row['codcon'];$value=(int)$row['cents'];
        if(in_array(substr((string)$code,0,1),['3','4'],true))$economic[$code]=$value;
        else $assets[$code]=$value;
    }
    $earnings=-array_sum($economic);
    if($earnings){
        $capital=(int)$admin_aziend[$earnings>0?'operating_profit':'operating_losses'];
        checkInput($capital && one('SELECT codice FROM gaz_001clfoco WHERE codice=?',[$capital]),'Conto del risultato di esercizio mancante.');
        $assets[$capital]=($assets[$capital]??0)-$earnings;
        $economic[$capital]=$earnings;
    }
    checkInput(array_sum($economic)===0 && array_sum($assets)===0,'Saldi non quadrati.');
    return ['from'=>$start,'to'=>$date,'opening'=>$day->modify('+1 day')->format('Y-m-d'),
        'result'=>$earnings,'economic'=>$economic,'assets'=>array_filter($assets)];
}
function closeYear($a) {
    $plan=closingPlan($a['date']??'');
    checkInput(hash_equals(hash('sha256',json_encode($plan)),(string)($a['preview']??'')),
        'I saldi sono cambiati. Aggiorna l’anteprima.');
    $entries=[];
    foreach([['CHI','Chiusura conti economici',$plan['to'],$plan['economic'],-1],
             ['CHI','Chiusura conti patrimoniali',$plan['to'],$plan['assets'],-1],
             ['APE','Riapertura conti patrimoniali',$plan['opening'],$plan['assets'],1]] as [$cause,$desc,$date,$lines,$sign]){
        if(!$lines)continue;
        $entry=tesmovInsert(['caucon'=>$cause,'descri'=>$desc,'datreg'=>$date,'datdoc'=>$date]);
        foreach($lines as $code=>$cents){
            if($cents)rigmocInsert(['id_tes'=>$entry,'codcon'=>$code,'darave'=>$cents*$sign>0?'D':'A','import'=>abs($cents)/100]);
        }
        journal($entry);$entries[]=$entry;
    }
    return ['entries'=>$entries];
}
