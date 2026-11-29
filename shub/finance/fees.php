<?php
function feeDate($v){
    $d=is_string($v)?DateTimeImmutable::createFromFormat('!Y-m-d',$v):false;
    checkInput($d&&$d->format('Y-m-d')===$v,'Data non valida.');return $v;
}
function feeAmount($v){
    checkInput(is_scalar($v)&&preg_match('/^\d{1,8}(\.\d{1,2})?$/D',(string)$v)&&((float)$v)>0,'Indicare un importo positivo con massimo due decimali.');
    return (int)round((float)$v*100);
}
function feePositions(){
    return "SELECT f.id,f.member_id,f.yr,p.category,p.due,p.amount,p.revenue,p.decision_ref,m.admitted,a.ragso1 AS name,
      p.amount-COALESCE((SELECT SUM(r.amount) FROM shub_fee_receipt r WHERE r.fee_id=f.id AND r.reversal IS NULL),0) AS residual
      FROM shub_fee f JOIN shub_fee_plan p ON p.id=f.plan_id JOIN shub_soci m ON m.id=f.member_id JOIN gaz_anagra a ON a.id=m.person_id";
}
function feesCatalog($year){
    global $admin_aziend;
    return ['members'=>rows('SELECT m.id,a.ragso1 AS name,m.admitted,m.category FROM shub_soci m JOIN gaz_anagra a ON a.id=m.person_id ORDER BY name,m.id'),
        'plans'=>rows('SELECT * FROM shub_fee_plan WHERE yr=? ORDER BY category',[$year]),
        'positions'=>rows(feePositions().' WHERE f.yr=? ORDER BY p.due,name',[$year]),
        'receipts'=>rows('SELECT r.*,a.ragso1 AS name,f.yr FROM shub_fee_receipt r JOIN shub_fee f ON f.id=r.fee_id JOIN shub_soci m ON m.id=f.member_id JOIN gaz_anagra a ON a.id=m.person_id WHERE f.yr=? ORDER BY r.id DESC',[$year]),
        'accounts'=>rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice DIV 100000000=? AND COALESCE(id_anagra,0)=0 ORDER BY codice',[(int)($admin_aziend['impven']/100000000)]),
        'treasury'=>rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice=? OR (codice DIV 1000000=? AND MOD(codice,1000000)>0) ORDER BY codice',[$admin_aziend['cassa_'],$admin_aziend['masban']])];
}
function feeWrite($a){
    global $link,$admin_aziend;
    $op=$a['action'];
    if($op==='fee_member'){
        $name=trim($a['name']??'');$tax=strtoupper(trim($a['tax']??''));$cat=trim($a['category']??'');$date=feeDate($a['admitted']??'');
        checkInput(mb_strlen($name)>0&&mb_strlen($name)<=50&&mb_strlen($cat)>0&&mb_strlen($cat)<=50&&preg_match('/^(?:[0-9]{11}|[A-Z0-9]{16})$/D',$tax),'Verificare denominazione, codice fiscale e categoria.');
        $people=rows('SELECT id FROM gaz_anagra WHERE codfis=?',[$tax]);
        checkInput(count($people)<=1,'Codice fiscale ambiguo in anagrafica.');
        if($people)$person=$people[0]['id'];else{gaz_dbi_insert_anagra(['ragso1'=>$name,'codfis'=>$tax,'country'=>'IT']);$person=gaz_dbi_last_id();}
        checkInput(!one('SELECT id FROM shub_soci WHERE person_id=?',[$person]),'Socio già registrato.');
        $link->execute_query('INSERT INTO shub_soci(person_id,category,admitted) VALUES(?,?,?)',[$person,$cat,$date]);
        return ['id'=>$link->insert_id];
    }
    if($op==='fee_plan'){
        $year=(int)($a['year']??0);$date=feeDate($a['due']??'');$amount=feeAmount($a['amount']??'');$cat=trim($a['category']??'');$ref=trim($a['decision']??'');$acc=(int)($a['account']??0);
        checkInput($year>=2000&&$year<=2099&&$cat!==''&&mb_strlen($cat)<=50&&$ref!==''&&mb_strlen($ref)<=100,'Servono annualità, categoria e riferimento alla delibera.');
        checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND codice DIV 100000000=? AND COALESCE(id_anagra,0)=0',[$acc,(int)($admin_aziend['impven']/100000000)]),'Scegliere un conto di provento valido.');
        checkInput(!one('SELECT id FROM shub_fee_plan WHERE yr=? AND category=?',[$year,$cat]),'Tariffa già definita per annualità e categoria.');
        if($acc%1000000===0){
            $master=$acc;$found=one("SELECT codice FROM gaz_001clfoco WHERE codice>? AND codice<? AND descri='Quote associative' AND COALESCE(id_anagra,0)=0",[$master,$master+1000000]);
            if($found)$acc=(int)$found['codice'];else{
                $acc=(int)one('SELECT MAX(codice)+1 AS n FROM gaz_001clfoco WHERE codice>=? AND codice<?',[$master,$master+1000000])['n'];
                checkInput($acc<$master+1000000,'Mastro senza sottoconti disponibili.');
                $link->execute_query("INSERT INTO gaz_001clfoco(codice,descri,adminid) VALUES(?,'Quote associative',?)",[$acc,$_SESSION['user_name']]);
            }
        }
        $link->execute_query('INSERT INTO shub_fee_plan(yr,category,amount,due,revenue,decision_ref) VALUES(?,?,?,?,?,?)',[$year,$cat,$amount/100,$date,$acc,$ref]);return ['id'=>$link->insert_id];
    }
    if($op==='fee_assign'){
        $p=one('SELECT * FROM shub_fee_plan WHERE id=?',[(int)($a['plan']??0)]);checkInput($p,'Tariffa non disponibile.');
        $asOf=min($p['yr'].'-12-31',max($p['due'],(new DateTimeImmutable('now',new DateTimeZone('Europe/Rome')))->format('Y-m-d')));
        $link->execute_query('INSERT INTO shub_fee(member_id,plan_id,yr)
            SELECT m.id,?,? FROM shub_soci m WHERE NOT EXISTS(SELECT 1 FROM shub_fee f WHERE f.member_id=m.id AND f.yr=?) AND (
            EXISTS(SELECT 1 FROM shub_member_term t WHERE t.member_id=m.id AND t.category=? AND t.starts<=? AND (t.ends IS NULL OR t.ends>?)) OR
            (m.category=? AND m.admitted<=? AND NOT EXISTS(SELECT 1 FROM shub_member_term t WHERE t.member_id=m.id AND t.starts=m.admitted)))',
            [$p['id'],$p['yr'],$p['yr'],$p['category'],$asOf,$asOf,$p['category'],$asOf]);
        return ['assigned'=>$link->affected_rows];
    }
    $reverse=$op==='fee_reverse';$receipt=null;
    if($reverse){$receipt=one('SELECT * FROM shub_fee_receipt WHERE id=?',[(int)($a['receipt']??0)]);checkInput($receipt&&!$receipt['reversal'],'Incasso assente o già stornato.');}
    $f=one(feePositions().' WHERE f.id=?',[$reverse?$receipt['fee_id']:(int)($a['fee']??0)]);
    checkInput($f,'Quota inesistente.');$date=feeDate($a['date']??'');checkInput($date>=($reverse?$receipt['paid']:$f['admitted']),'Data precedente al movimento di origine.');
    $amount=feeAmount($reverse?$receipt['amount']:($a['amount']??''));$cash=$reverse?$receipt['treasury']:(int)($a['treasury']??0);
    checkInput($reverse||$amount<=(int)round((float)$f['residual']*100),'Importo superiore al residuo della quota.');
    checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND (codice=? OR (codice DIV 1000000=? AND MOD(codice,1000000)>0))',[$cash,$admin_aziend['cassa_'],$admin_aziend['masban']]),'Conto di tesoreria non valido.');
    $desc=($reverse?'Storno quota ':'Quota associativa ').$f['yr'].' · '.$f['name'];
    $id=tesmovInsert(['caucon'=>$reverse?'SQA':'QAS','descri'=>$desc,'numdoc'=>'Q'.$f['id'],'datreg'=>$date,'datdoc'=>$date]);
    rigmocInsert(['id_tes'=>$id,'darave'=>$reverse?'A':'D','codcon'=>$cash,'import'=>$amount/100]);
    rigmocInsert(['id_tes'=>$id,'darave'=>$reverse?'D':'A','codcon'=>$f['revenue'],'import'=>$amount/100]);journal($id);
    if($reverse){$link->execute_query('UPDATE shub_fee_receipt SET reversal=? WHERE id=?',[$id,$receipt['id']]);return ['entry'=>$id];}
    $link->execute_query('INSERT INTO shub_fee_receipt(fee_id,entry_id,amount,paid,treasury) VALUES(?,?,?,?,?)',[$f['id'],$id,$amount/100,$date,$cash]);
    return ['receipt'=>$link->insert_id,'entry'=>$id];
}

function feeReceipt($id){
    global $admin_aziend;
    $r=one('SELECT r.*,m.id AS member_id,a.ragso1 AS name,a.codfis,f.yr,p.decision_ref,p.category,c.descri AS method FROM shub_fee_receipt r JOIN shub_fee f ON f.id=r.fee_id JOIN shub_fee_plan p ON p.id=f.plan_id JOIN shub_soci m ON m.id=f.member_id JOIN gaz_anagra a ON a.id=m.person_id JOIN gaz_001clfoco c ON c.codice=r.treasury WHERE r.id=?',[$id]);
    checkInput($r,'Ricevuta non disponibile.');
    $r['issuer']=$admin_aziend['ragso1'];$r['issuer_cf']=$admin_aziend['codfis'];$r['journal']=journal($r['entry_id']);
    return $r;
}
