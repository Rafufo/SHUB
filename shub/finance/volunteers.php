<?php
function volunteerId($id) {
    checkInput(is_string($id)&&preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D',$id),'Identificativo volontario o richiesta non valido.');
    return $id;
}
function volunteerClaims() {
    return "SELECT c.*,c.amount-COALESCE((SELECT SUM(m.amount) FROM shub_volunteer_move m WHERE m.claim=c.id AND m.reversal IS NULL),0) AS remaining FROM shub_volunteer_claim c";
}
function volunteerAdvances() {
    return "SELECT m.*,m.amount-COALESCE((SELECT SUM(x.amount) FROM shub_volunteer_move x WHERE x.advance_id=m.id AND x.reversal IS NULL),0) AS remaining FROM shub_volunteer_move m WHERE m.kind='advance' AND m.reversal IS NULL";
}
function volunteerCatalog($a) {
    global $admin_aziend;
    $v=volunteerId($a['volunteer']);
    $accounts=rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice DIV 100000000 IN (1,2,3) AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0 ORDER BY codice');
    $treasury=treasuryAccounts();$codes=array_column($treasury,'codice');
    return ['claims'=>rows(volunteerClaims().' WHERE c.volunteer=? ORDER BY c.approved DESC',[$v]),
        'advances'=>rows(volunteerAdvances().' AND m.volunteer=? ORDER BY m.posted,m.id',[$v]),
        'moves'=>rows('SELECT * FROM shub_volunteer_move WHERE volunteer=? ORDER BY posted DESC,id DESC',[$v]),
        'costs'=>array_values(array_filter($accounts,fn($r)=>intdiv($r['codice'],100000000)===3)),
        'debts'=>array_values(array_filter($accounts,fn($r)=>intdiv($r['codice'],100000000)===2)),
        'assets'=>array_values(array_filter($accounts,fn($r)=>intdiv($r['codice'],100000000)===1&&!in_array($r['codice'],$codes))),
        'treasury'=>$treasury];
}
function volunteerAccount($account,$group) {
    checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND codice DIV 100000000=? AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0',[$account,$group]),'Conto contabile non valido.');
    return $account;
}
function volunteerPost($day,$cause,$label,$lines) {
    $entry=tesmovInsert(['caucon'=>$cause,'descri'=>mb_substr($label,0,50),'datreg'=>$day,'datdoc'=>$day]);
    foreach($lines as [$account,$direction,$cents])rigmocInsert(['id_tes'=>$entry,'codcon'=>$account,'darave'=>$direction,'import'=>$cents/100]);
    journal($entry);return $entry;
}
function volunteerWrite($a) {
    global $link;
    $v=volunteerId($a['volunteer']??'');$op=$a['action'];$day=feeDate($a['date']??'');
    checkInput($day<=(new DateTimeImmutable('now',new DateTimeZone('Europe/Rome')))->format('Y-m-d'),'Non registrare operazioni future.');
    $last=one('SELECT MAX(d) AS day FROM (SELECT approved AS d FROM shub_volunteer_claim WHERE volunteer=? UNION ALL SELECT reversed_on FROM shub_volunteer_claim WHERE volunteer=? UNION ALL SELECT posted FROM shub_volunteer_move WHERE volunteer=? UNION ALL SELECT reversed_on FROM shub_volunteer_move WHERE volunteer=?) dates',[$v,$v,$v,$v])['day'];
    checkInput(!$last||$day>=$last,'La data precede l’ultima operazione del volontario: registrare in ordine cronologico.');
    if($op==='volunteer_approve') {
        $id=volunteerId($a['claim']??'');checkInput(!one('SELECT id FROM shub_volunteer_claim WHERE id=?',[$id]),'Richiesta già contabilizzata.');
        $amount=feeAmount($a['amount']??'');$cost=volunteerAccount((int)$a['cost'],3);$debt=volunteerAccount((int)$a['debt'],2);
        $area=$a['area']??'';checkInput(in_array($area,['A','B','C','D','E'],true),'Area del rendiconto non valida.');
        $due=feeDate($a['due']??'');$label=grantText($a['label']??'',200);
        $hashes=$a['evidence_hashes']??[];checkInput(is_array($hashes)&&count($hashes)>0&&count($hashes)<=200,'Giustificativi richiesti.');
        foreach($hashes as $hash){
            checkInput(is_string($hash)&&preg_match('/^[0-9a-f]{64}$/D',$hash),'Impronta del giustificativo non valida.');
            checkInput(!one('SELECT e.claim FROM shub_volunteer_evidence e JOIN shub_volunteer_claim c ON c.id=e.claim WHERE e.digest=? AND c.reversal IS NULL',[$hash]),'Giustificativo già contabilizzato in un rimborso.');
            checkInput(!one("SELECT id_tes FROM gaz_001tesdoc WHERE tipdoc='AFA' AND id_con>0 AND SHA2(fattura_elettronica_original_content,256)=?",[$hash]),'Originale già contabilizzato come fattura di acquisto: non duplicare il costo.');
        }
        $entry=volunteerPost($day,'ZV1','Rimborso '.$label,[[$cost,'D',$amount],[$debt,'A',$amount]]);
        $link->execute_query('INSERT INTO shub_volunteer_claim(id,volunteer,label,approved,due,amount,cost,debt,area,entry_id) VALUES(?,?,?,?,?,?,?,?,?,?)',[$id,$v,$label,$day,$due,$amount/100,$cost,$debt,$area,$entry]);
        foreach(array_unique($hashes) as $hash)$link->execute_query('INSERT INTO shub_volunteer_evidence(claim,digest) VALUES(?,?)',[$id,$hash]);
        return ['claim'=>$id,'entry'=>$entry];
    }
    if($op==='volunteer_reverse'||$op==='volunteer_cancel') {
        $cancel=$op==='volunteer_cancel';
        $table=$cancel?'shub_volunteer_claim':'shub_volunteer_move';
        $id=$cancel?volunteerId($a['claim']??''):(int)($a['movement']??0);
        $m=one("SELECT * FROM $table WHERE id=? AND volunteer=?",[$id,$v]);
        checkInput($m&&!$m['reversal'],'Operazione assente o già stornata.');
        if($cancel)checkInput(!one('SELECT id FROM shub_volunteer_move WHERE claim=? AND reversal IS NULL',[$id]),'Stornare prima pagamenti e compensazioni.');
        elseif($m['kind']==='advance')checkInput(!one('SELECT id FROM shub_volunteer_move WHERE advance_id=? AND reversal IS NULL',[$id]),'Stornare prima utilizzi e restituzioni dell’anticipo.');
        $reason=grantText($a['reason']??'',160);$lines=[];
        foreach(journal($m['entry_id']) as $r)$lines[]=[$r['codcon'],$r['darave']==='D'?'A':'D',feeAmount($r['import'])];
        $entry=volunteerPost($day,'ZV6','Storno volontario '.$reason,$lines);
        $link->execute_query("UPDATE $table SET reversal=?,reversed_on=?,reason=? WHERE id=?",[$entry,$day,$reason,$id]);
        return ['entry'=>$entry];
    }
    $kind=substr($op,10);checkInput(in_array($kind,['advance','payment','offset','return'],true),'Operazione volontario non riconosciuta.');
    $amount=feeAmount($a['amount']??'');$ref=grantText($a['reference']??'',160);$claim=null;$advance=null;$asset=null;$cash=null;
    if(in_array($kind,['payment','offset'],true)) {
        $claim=volunteerId($a['claim']??'');$c=one(volunteerClaims().' WHERE c.id=? AND c.volunteer=?',[$claim,$v]);
        checkInput($c&&!$c['reversal']&&$amount<=loanCents($c['remaining']),'La richiesta è assente, stornata o l’importo supera il residuo.');
        $area=$c['area'];$debt=$c['debt'];
    }
    if(in_array($kind,['offset','return'],true)) {
        $advance=(int)($a['advance']??0);$av=one(volunteerAdvances().' AND m.id=? AND m.volunteer=?',[$advance,$v]);
        checkInput($av&&$amount<=loanCents($av['remaining']),'Anticipo assente o importo superiore al residuo.');
        $asset=$av['asset'];
        if($kind==='offset')checkInput($area===$av['area'],'Anticipo e rimborso devono riferirsi alla stessa area del rendiconto.');
        $area=$av['area'];
    }
    if($kind==='advance') {
        $area=$a['area']??'';checkInput(in_array($area,['A','B','C','D','E'],true),'Area del rendiconto non valida.');
        $asset=volunteerAccount((int)($a['asset']??0),1);
        checkInput(!in_array($asset,array_column(treasuryAccounts(),'codice')),'Il conto anticipi deve essere distinto dalla tesoreria.');
    }
    if($kind!=='offset') {
        $cash=(int)($a['treasury']??0);checkInput(in_array($cash,array_column(treasuryAccounts(),'codice')),'Conto di tesoreria non valido.');
    }
    $lines=match($kind){
        'advance'=>[[$asset,'D',$amount],[$cash,'A',$amount]],
        'return'=>[[$cash,'D',$amount],[$asset,'A',$amount]],
        'payment'=>[[$debt,'D',$amount],[$cash,'A',$amount]],
        'offset'=>[[$debt,'D',$amount],[$asset,'A',$amount]],
    };
    $cause=['advance'=>'ZV3','return'=>'ZV4','payment'=>'ZV2','offset'=>'ZV5'][$kind];
    $entry=volunteerPost($day,$cause,'Volontario '.$ref,$lines);
    $link->execute_query('INSERT INTO shub_volunteer_move(volunteer,claim,advance_id,kind,posted,amount,asset,treasury,area,reference_text,entry_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$v,$claim,$advance,$kind,$day,$amount/100,$asset,$cash,$area,$ref,$entry]);
    return ['movement'=>$link->insert_id,'entry'=>$entry];
}
