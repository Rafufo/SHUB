<?php
function staffDues() {
    return "SELECT d.*,d.amount-COALESCE((SELECT SUM(p.amount) FROM shub_staff_payment p WHERE p.due_id=d.id AND p.reversal IS NULL),0) AS remaining FROM shub_staff_due d JOIN shub_staff_batch b ON b.id=d.batch WHERE b.reversal IS NULL";
}
function staffCatalog() {
    $accounts=rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice DIV 100000000 IN (2,3) AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0 ORDER BY codice');
    $last=one('SELECT snapshot FROM shub_staff_batch WHERE reversal IS NULL ORDER BY posted DESC,entry_id DESC LIMIT 1');
    $defaults=$last?array_intersect_key(json_decode($last['snapshot'],true),array_flip(['gross_account','employer_account','net_account','tax_account','social_account'])):new stdClass();
    return ['defaults'=>$defaults,'batches'=>rows('SELECT id,period,reference,posted,entry_id,reversal FROM shub_staff_batch ORDER BY posted DESC'),
        'dues'=>rows(staffDues().' ORDER BY d.due,d.id'),
        'costs'=>array_values(array_filter($accounts,fn($r)=>intdiv($r['codice'],100000000)===3)),
        'debts'=>array_values(array_filter($accounts,fn($r)=>intdiv($r['codice'],100000000)===2)),
        'treasury'=>treasuryAccounts()];
}
function staffCents($v) {
    checkInput(is_scalar($v)&&preg_match('/^\d{1,8}(\.\d{1,2})?$/D',(string)$v),'Importo del prospetto non valido.');
    return (int)round((float)$v*100);
}
function staffWrite($a) {
    global $link;
    $id=volunteerId($a['batch']??'');$day=feeDate($a['date']??'');$op=$a['action'];
    checkInput($day<=(new DateTimeImmutable('now',new DateTimeZone('Europe/Rome')))->format('Y-m-d'),'Non registrare operazioni future.');
    if($op==='staff_post') {
        checkInput(!one('SELECT id FROM shub_staff_batch WHERE id=?',[$id]),'Prospetto già contabilizzato.');
        $period=feeDate($a['period']??'');$reference=grantText($a['reference']??'',100);
        checkInput(substr($period,8)==='01'&&$day>=$period,'Periodo di competenza non valido.');
        checkInput(!one('SELECT id FROM shub_staff_batch WHERE period=? AND reference=?',[$period,$reference]),'Riferimento del periodo già utilizzato.');
        $rows=$a['lines']??[];checkInput(is_array($rows)&&count($rows)>0&&count($rows)<=100,'Inserire da 1 a 100 persone per prospetto.');
        $accounts=[];
        foreach(['gross','employer','net','tax','social'] as $k)$accounts[$k]=volunteerAccount((int)($a[$k.'_account']??0),in_array($k,['gross','employer'])?3:2);
        checkInput(count(array_unique([$accounts['net'],$accounts['tax'],$accounts['social']]))===3,'Usare conti debito distinti per netti, ritenute e contributi.');
        $dates=[];foreach(['net','tax','social'] as $k)$dates[$k]=feeDate($a[$k.'_due']??'');
        $journal=[];$dues=[];$seen=[];$total=0;
        foreach($rows as $r) {
            $name=grantText($r['name']??'',100);$cf=$r['tax_code']??'';$area=$r['area']??'';
            checkInput(is_string($cf)&&preg_match('/^[A-Z0-9]{16}$/D',$cf)&&!isset($seen[$cf]),'Persona duplicata o codice fiscale non valido.');$seen[$cf]=true;
            checkInput(in_array($area,['A','B','C','D','E'],true)&&in_array($r['kind']??'',['employee','collaborator'],true),'Tipo rapporto o area non validi.');
            $n=[];foreach($accounts as $k=>$account)$n[$k]=staffCents($r[$k]??'');
            checkInput($n['gross']>0&&$n['gross']+$n['employer']===$n['net']+$n['tax']+$n['social'],'Il costo non coincide con netti, ritenute e contributi.');
            $total+=$n['gross']+$n['employer'];checkInput($total<10000000000,'Totale prospetto fuori limite.');
            foreach($n as $k=>$amount)if($amount){
                $journal[]=[$accounts[$k],in_array($k,['gross','employer'])?'D':'A',$amount];
                if(isset($dates[$k]))$dues[]=[$name,$cf,$k,$area,$accounts[$k],$amount/100,$dates[$k]];
            }
        }
        $entry=volunteerPost($day,'ZP1','Personale '.$reference,$journal);
        $link->execute_query('INSERT INTO shub_staff_batch(id,period,reference,posted,snapshot,entry_id) VALUES(?,?,?,?,?,?)',[$id,$period,$reference,$day,json_encode($a,JSON_UNESCAPED_UNICODE),$entry]);
        foreach($dues as $d)$link->execute_query('INSERT INTO shub_staff_due(batch,name,tax_code,kind,area,account,amount,due) VALUES(?,?,?,?,?,?,?,?)',[$id,...$d]);
        return ['entry'=>$entry];
    }
    $b=one('SELECT * FROM shub_staff_batch WHERE id=?',[$id]);checkInput($b&&!$b['reversal'],'Prospetto assente o stornato.');
    $last=one('SELECT MAX(day) AS day FROM (SELECT p.posted AS day FROM shub_staff_payment p JOIN shub_staff_due d ON d.id=p.due_id WHERE d.batch=? UNION ALL SELECT p.reversed_on FROM shub_staff_payment p JOIN shub_staff_due d ON d.id=p.due_id WHERE d.batch=?) dates',[$id,$id])['day'];
    checkInput($day>=$b['posted']&&(!$last||$day>=$last),'La data precede l’ultima registrazione del prospetto.');
    if($op==='staff_pay') {
        $cash=(int)($a['treasury']??0);checkInput(in_array($cash,array_column(treasuryAccounts(),'codice')),'Conto di tesoreria non valido.');
        $ref=grantText($a['reference']??'',160);$items=$a['payments']??[];
        checkInput(is_array($items)&&count($items)>0&&count($items)<=300,'Nessun debito selezionato.');$result=[];$seen=[];
        foreach($items as $p){
            $due=(int)($p['due']??0);checkInput(!isset($seen[$due]),'Debito duplicato.');$seen[$due]=true;
            $d=one(staffDues().' AND d.id=? AND d.batch=?',[$due,$id]);$amount=feeAmount($p['amount']??'');
            checkInput($d&&$amount<=staffCents($d['remaining']),'Importo superiore al residuo o debito non disponibile.');
            checkInput(staffCents($p['expected']??'')===staffCents($d['remaining']),'Residuo cambiato: ricaricare il prospetto.');
            $entry=volunteerPost($day,'ZP2','Personale '.$ref,[[$d['account'],'D',$amount],[$cash,'A',$amount]]);
            $link->execute_query('INSERT INTO shub_staff_payment(due_id,posted,amount,reference,entry_id) VALUES(?,?,?,?,?)',[$due,$day,$amount/100,$ref,$entry]);
            $result[]=['payment'=>$link->insert_id,'entry'=>$entry];
        }
        return ['payments'=>$result];
    }
    checkInput(in_array($op,['staff_cancel','staff_reverse'],true),'Operazione personale non disponibile.');
    $cancel=$op==='staff_cancel';$reason=grantText($a['reason']??'',160);
    if($cancel) {
        checkInput(!one('SELECT p.id FROM shub_staff_payment p JOIN shub_staff_due d ON d.id=p.due_id WHERE d.batch=? AND p.reversal IS NULL',[$id]),'Stornare prima i pagamenti del prospetto.');$original=$b['entry_id'];
    } else {
        $payment=(int)($a['payment']??0);$p=one('SELECT p.* FROM shub_staff_payment p JOIN shub_staff_due d ON d.id=p.due_id WHERE p.id=? AND d.batch=?',[$payment,$id]);
        checkInput($p&&!$p['reversal'],'Pagamento assente o già stornato.');$original=$p['entry_id'];
    }
    $lines=[];foreach(journal($original) as $r)$lines[]=[$r['codcon'],$r['darave']==='D'?'A':'D',feeAmount($r['import'])];
    $entry=volunteerPost($day,'ZP3','Storno personale '.$reason,$lines);
    if($cancel)$link->execute_query('UPDATE shub_staff_batch SET reversal=?,reversed_on=?,reason=? WHERE id=?',[$entry,$day,$reason,$id]);
    else $link->execute_query('UPDATE shub_staff_payment SET reversal=?,reversed_on=?,reason=? WHERE id=?',[$entry,$day,$reason,$payment]);
    return ['entry'=>$entry];
}
