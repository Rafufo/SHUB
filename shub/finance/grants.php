<?php
function grantLimit(){
    return "COALESCE((SELECT v.amount FROM shub_award_change v WHERE v.award=a.id ORDER BY v.id DESC LIMIT 1),a.amount)";
}
function grantReceived(){
    return "COALESCE((SELECT SUM(t.amount) FROM shub_award_part z JOIN shub_award_payment t ON t.part=z.id WHERE z.award=a.id AND t.reversal IS NULL),0)";
}
function grantReturned(){
    return "COALESCE((SELECT SUM(r.amount) FROM shub_award_return r WHERE r.award=a.id AND r.reversal IS NULL),0)";
}
function grantParts(){
    $limit=grantLimit();$received=grantReceived();
    $prior="COALESCE((SELECT SUM(GREATEST(0,w.amount-COALESCE((SELECT SUM(t.amount) FROM shub_award_payment t WHERE t.part=w.id AND t.reversal IS NULL),0)))
        FROM shub_award_part w WHERE w.award=a.id AND (w.due<p.due OR (w.due=p.due AND w.seq<p.seq))),0)";
    return "SELECT p.*,a.project,a.funder,a.act_ref,a.account,a.awarded,
        GREATEST(0,LEAST(p.amount-COALESCE((SELECT SUM(t.amount) FROM shub_award_payment t WHERE t.part=p.id AND t.reversal IS NULL),0),$limit-$received-$prior)) AS residual
        FROM shub_award_part p JOIN shub_award a ON a.id=p.award";
}
function grantText($v,$max,$required=true){
    checkInput(is_string($v)&&mb_strlen(trim($v))<=$max&&(!$required||trim($v)!==''),'Campo mancante o troppo lungo.');return trim($v);
}
function grantCostSources(){
    // Net bases from posted VAT rows; linked vendor credits reduce the source.
    return "SELECT d.id_tes,d.numfat,d.datfat,c.descri AS supplier,
        (SELECT COALESCE(SUM(v.imponi),0) FROM gaz_001rigmoi v WHERE v.id_tes=d.id_con)
        -(SELECT COALESCE(SUM(v.imponi),0) FROM gaz_001tesdoc n JOIN gaz_001rigmoi v ON v.id_tes=n.id_con WHERE n.tipdoc='AFC' AND n.id_parent_doc=d.id_tes) AS base_net,
        (SELECT COALESCE(SUM(k.amount),0) FROM shub_award_cost k WHERE k.doc=d.id_tes AND k.withdrawn_by IS NULL) AS allocated
        FROM gaz_001tesdoc d JOIN gaz_001clfoco c ON c.codice=d.clfoco WHERE d.tipdoc='AFA' AND d.id_con>0";
}
function grantCatalog(){
    global $admin_aziend;
    return ['awards'=>rows('SELECT a.*,'.grantLimit().' AS effective_amount,'.grantReceived().' AS collected,'.grantReturned().' AS returned FROM shub_award a ORDER BY awarded DESC,id DESC'),
        'changes'=>rows('SELECT * FROM shub_award_change ORDER BY id DESC'),
        'returns'=>rows('SELECT * FROM shub_award_return ORDER BY id DESC'),
        'sources'=>rows(grantCostSources().' ORDER BY d.id_tes DESC'),
        'costs'=>rows('SELECT k.*,a.project,a.act_ref,d.numfat FROM shub_award_cost k JOIN shub_award a ON a.id=k.award JOIN gaz_001tesdoc d ON d.id_tes=k.doc ORDER BY k.id DESC'),
        'parts'=>rows(grantParts().' ORDER BY p.due,p.id'),
        'payments'=>rows('SELECT t.*,p.award,p.label,a.project,a.act_ref,c.descri AS method FROM shub_award_payment t JOIN shub_award_part p ON p.id=t.part JOIN shub_award a ON a.id=p.award JOIN gaz_001clfoco c ON c.codice=t.treasury ORDER BY t.paid DESC,t.id DESC'),
        'accounts'=>rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice DIV 100000000 IN (2,?) AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0 ORDER BY codice',[(int)($admin_aziend['impven']/100000000)]),
        'treasury'=>rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice=? OR (codice DIV 1000000=? AND MOD(codice,1000000)>0) ORDER BY codice',[$admin_aziend['cassa_'],$admin_aziend['masban']])];
}
function grantWrite($a){
    global $admin_aziend,$link;
    if(in_array($a['action'],['grant_change','grant_return','grant_return_reverse'],true))return grantAmend($a);
    if($a['action']==='grant_cost'){
        $award=(int)($a['award']??0);$doc=(int)($a['doc']??0);$amount=feeAmount($a['amount']??'');$basis=grantText($a['basis']??'',160);
        $s=one(grantCostSources().' AND d.id_tes=?',[$doc]);checkInput($s,'Fattura passiva contabilizzata non trovata.');
        $reserved=staffCents($a['project_reserved']??'0');
        checkInput($amount+$reserved<=round(100*((float)$s['base_net']-(float)$s['allocated'])),'Imponibile disponibile insufficiente: verificare imputazioni, progetti e note di credito.');
        $available=one('SELECT '.grantLimit().'-COALESCE((SELECT SUM(k.amount) FROM shub_award_cost k WHERE k.award=a.id AND k.withdrawn_by IS NULL),0) AS remaining FROM shub_award a WHERE a.id=?',[$award]);
        checkInput($available&&$amount+staffCents($a['project_award_reserved']??'0')<=round(100*(float)$available['remaining']),'Importo imputato superiore alla concessione, considerate anche le quote dei progetti.');
        $link->execute_query('INSERT INTO shub_award_cost(award,doc,amount,basis,actor) VALUES(?,?,?,?,?)',[$award,$doc,$amount/100,$basis,$a['actor']]);
        return ['allocation'=>$link->insert_id];
    }
    if($a['action']==='grant_unassign'){
        $id=(int)($a['allocation']??0);$reason=grantText($a['reason']??'',160);
        checkInput(one('SELECT id FROM shub_award_cost WHERE id=? AND withdrawn_by IS NULL',[$id]),'Imputazione assente o già ritirata.');
        $link->execute_query('UPDATE shub_award_cost SET withdrawn_by=?,withdraw_reason=? WHERE id=?',[$a['actor'],$reason,$id]);return ['allocation'=>$id];
    }
    if($a['action']==='grant_award'){
        $project=grantText($a['project']??'',100);$funder=grantText($a['funder']??'',100);$act=grantText($a['act_ref']??'',80);$conditions=grantText($a['conditions']??'',250,false);
        $date=feeDate($a['awarded']??'');$amount=feeAmount($a['amount']??'');$acc=(int)($a['account']??0);$parts=$a['parts']??[];
        checkInput(is_array($parts)&&array_is_list($parts)&&count($parts)>0&&count($parts)<=60,'Indicare da 1 a 60 tranche.');
        checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND codice DIV 100000000 IN (2,?) AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0',[$acc,(int)($admin_aziend['impven']/100000000)]),'Contropartita non valida.');
        checkInput(!one('SELECT id FROM shub_award WHERE funder=? AND act_ref=?',[$funder,$act]),'Atto già registrato per questo finanziatore.');
        $sum=0;$clean=[];
        foreach($parts as $p){$due=feeDate($p['due']??'');checkInput($due>=$date,'Data prevista anteriore alla concessione.');$value=feeAmount($p['amount']??'');$sum+=$value;$clean[]=[grantText($p['label']??'',80),$due,$value/100];}
        checkInput($sum===$amount,'La somma delle tranche non coincide con la concessione.');
        $link->execute_query('INSERT INTO shub_award(project,funder,act_ref,awarded,amount,account,conditions_text) VALUES(?,?,?,?,?,?,?)',[$project,$funder,$act,$date,$amount/100,$acc,$conditions]);$id=$link->insert_id;
        foreach($clean as $i=>$p)$link->execute_query('INSERT INTO shub_award_part(award,seq,label,due,amount) VALUES(?,?,?,?,?)',[$id,$i+1,...$p]);
        return ['award'=>$id];
    }
    $rev=$a['action']==='grant_reverse';$date=feeDate($a['date']??'');
    if($rev){
        $old=one('SELECT * FROM shub_award_payment WHERE id=?',[(int)($a['payment']??0)]);checkInput($old&&!$old['reversal']&&$date>=$old['paid'],'Incasso assente, già stornato o data incoerente.');
        $part=$old['part'];$cash=$old['treasury'];$amount=feeAmount($old['amount']);$reason=grantText($a['reason']??'',160);
    }else{
        $part=(int)($a['part']??0);$cash=(int)($a['treasury']??0);$amount=feeAmount($a['amount']??'');$ref=grantText($a['reference']??'',100);
    }
    $p=one(grantParts().' WHERE p.id=?',[$part]);checkInput($p&&$date>=$p['awarded'],'Tranche inesistente o data precedente alla concessione.');
    if($rev){
        $award=one('SELECT '.grantReceived().' AS received,'.grantReturned().' AS returned FROM shub_award a WHERE a.id=?',[$p['award']]);
        checkInput(staffCents($award['received'])-$amount>=staffCents($award['returned']),'Rettifica prima le restituzioni collegate a questo contributo.');
    }
    checkInput($rev||$amount<=(int)round(100*(float)$p['residual']),'Incasso superiore al residuo della tranche.');
    checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND (codice=? OR (codice DIV 1000000=? AND MOD(codice,1000000)>0))',[$cash,$admin_aziend['cassa_'],$admin_aziend['masban']]),'Conto di tesoreria non valido.');
    $entry=tesmovInsert(['caucon'=>$rev?'SCF':'CFT','descri'=>mb_substr(($rev?'Storno ':'Contributo ').$p['project'].' · '.$p['label'],0,90),'datreg'=>$date,'datdoc'=>$date,'numdoc'=>'C'.$p['award'].'-'.$p['seq']]);
    rigmocInsert(['id_tes'=>$entry,'darave'=>$rev?'A':'D','codcon'=>$cash,'import'=>$amount/100]);
    rigmocInsert(['id_tes'=>$entry,'darave'=>$rev?'D':'A','codcon'=>$p['account'],'import'=>$amount/100]);journal($entry);
    if($rev){$link->execute_query('UPDATE shub_award_payment SET reversal=?,reversed_on=?,reason=? WHERE id=?',[$entry,$date,$reason,$old['id']]);return ['entry'=>$entry];}
    $link->execute_query('INSERT INTO shub_award_payment(part,paid,amount,treasury,reference_text,entry_id) VALUES(?,?,?,?,?,?)',[$part,$date,$amount/100,$cash,$ref,$entry]);return ['id'=>$link->insert_id,'entry'=>$entry];
}

function grantAmend($a){
    global $link;
    $id=(int)($a['award']??0);$day=feeDate($a['date']??'');
    $award=one('SELECT a.*,'.grantLimit().' AS effective_amount,'.grantReceived().' AS collected,'.grantReturned().' AS returned FROM shub_award a WHERE a.id=?',[$id]);
    checkInput($award && $day>=$award['awarded'] && $day<=(new DateTimeImmutable('now',new DateTimeZone('Europe/Rome')))->format('Y-m-d'),'Contributo o data non validi.');
    $evidence=volunteerId($a['evidence']??'');
    $last=one('SELECT effective FROM shub_award_change WHERE award=? ORDER BY id DESC LIMIT 1',[$id]);
    if($a['action']==='grant_change'){
        $reference=grantText($a['reference']??'',160);
        $next=staffCents($a['amount']??'');
        checkInput((!$last || $day>=$last['effective']) && $next!==staffCents($award['effective_amount']),'Atto precedente alla variazione corrente o importo invariato.');
        checkInput(!one('SELECT id FROM shub_award_change WHERE award=? AND reference_text=?',[$id,$reference]),'Atto già registrato.');
        $parts=one('SELECT SUM(amount) AS amount,MAX(seq) AS seq FROM shub_award_part WHERE award=?',[$id]);
        $extra=$next-staffCents($parts['amount']);
        if($extra>0){
            $due=feeDate($a['due']??'');checkInput($due>=$day,'Scadenza della tranche integrativa da verificare.');
            $link->execute_query('INSERT INTO shub_award_part(award,seq,label,due,amount) VALUES(?,?,?,?,?)',[$id,(int)$parts['seq']+1,'Integrazione concessione',$due,$extra/100]);
        }
        $link->execute_query('INSERT INTO shub_award_change(award,effective,amount,reference_text,evidence,actor) VALUES(?,?,?,?,?,?)',[$id,$day,$next/100,$reference,$evidence,$a['actor']]);
        return ['change'=>$link->insert_id];
    }
    $reverse=$a['action']==='grant_return_reverse';
    if($reverse){
        $old=one('SELECT * FROM shub_award_return WHERE award=? AND id=? AND reversal IS NULL',[$id,(int)($a['return']??0)]);
        checkInput($old && $day>=$old['paid'],'Restituzione assente, già stornata o data incoerente.');
        $amount=$old['amount'];$treasury=$old['treasury'];$reason=grantText($a['reason']??'',160);
    }else{
        checkInput($last && $day>=$last['effective'],'La restituzione deve seguire l’atto che modifica la concessione.');
        $amountCents=feeAmount($a['amount']??'');
        $due=staffCents($award['collected'])-staffCents($award['returned'])-staffCents($award['effective_amount']);
        checkInput($amountCents<=$due,'La restituzione supera il residuo dovuto dopo la variazione.');
        $amount=number_format($amountCents/100,2,'.','');$treasury=(int)($a['treasury']??0);
        checkInput(in_array($treasury,array_map('intval',array_column(treasuryAccounts(),'codice')),true),'Conto di tesoreria non valido.');
        $reference=grantText($a['reference']??'',100);
        checkInput(!one('SELECT id FROM shub_award_return WHERE award=? AND reference_text=?',[$id,$reference]),'Pagamento già registrato.');
    }
    $entry=tesmovInsert(['caucon'=>$reverse?'SRF':'RCF','descri'=>($reverse?'Storno restituzione':'Restituzione contributo').' C'.$id,'datreg'=>$day,'datdoc'=>$day,'numdoc'=>'C'.$id]);
    rigmocInsert(['id_tes'=>$entry,'darave'=>$reverse?'D':'A','codcon'=>$treasury,'import'=>$amount]);
    rigmocInsert(['id_tes'=>$entry,'darave'=>$reverse?'A':'D','codcon'=>$award['account'],'import'=>$amount]);journal($entry);
    if($reverse)$link->execute_query('UPDATE shub_award_return SET reversal=?,reversed_on=?,reason=?,reverse_evidence=? WHERE id=?',[$entry,$day,$reason,$evidence,$old['id']]);
    else $link->execute_query('INSERT INTO shub_award_return(award,paid,amount,treasury,reference_text,evidence,entry_id) VALUES(?,?,?,?,?,?,?)',[$id,$day,$amount,$treasury,$reference,$evidence,$entry]);
    return ['entry'=>$entry];
}
