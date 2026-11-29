<?php
function giftCatalog($year){
    global $admin_aziend;
    checkInput($year>=2000&&$year<=2099,'Anno non valido.');
    $from="$year-01-01";$to=($year+1).'-01-01';
    $list=rows('SELECT g.*,p.label,p.restricted FROM shub_gift g JOIN shub_gift_purpose p ON p.id=g.purpose_id WHERE (paid>=? AND paid<?) OR (reversed_on>=? AND reversed_on<?) ORDER BY g.id DESC',[$from,$to,$from,$to]);
    return ['gifts'=>$list,'purposes'=>rows('SELECT * FROM shub_gift_purpose ORDER BY label'),
        'accounts'=>rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice DIV 100000000 IN (2,?) AND COALESCE(id_anagra,0)=0 ORDER BY codice',[(int)($admin_aziend['impven']/100000000)]),
        'treasury'=>rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice=? OR (codice DIV 1000000=? AND MOD(codice,1000000)>0) ORDER BY codice',[$admin_aziend['cassa_'],$admin_aziend['masban']])];
}
function giftWrite($a){
    global $link,$admin_aziend;
    if($a['action']==='gift_purpose'){
        $label=trim($a['label']??'');$account=(int)($a['account']??0);
        checkInput($label!==''&&mb_strlen($label)<=100&&is_bool($a['restricted']??null),'Inserire destinazione e natura del vincolo.');
        checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND codice DIV 100000000 IN (2,?) AND COALESCE(id_anagra,0)=0',[$account,(int)($admin_aziend['impven']/100000000)]),'Contropartita non valida.');
        checkInput(!one('SELECT id FROM shub_gift_purpose WHERE label=?',[$label]),'Destinazione già presente.');
        if($account%1000000===0){
            $master=$account;$title=$a['restricted']?'Liberalità vincolate':'Erogazioni liberali';
            $sub=one('SELECT codice FROM gaz_001clfoco WHERE codice>? AND codice<? AND descri=? AND COALESCE(id_anagra,0)=0',[$master,$master+1000000,$title]);
            if($sub)$account=(int)$sub['codice'];
            else{$account=(int)one('SELECT MAX(codice)+1 AS n FROM gaz_001clfoco WHERE codice>=? AND codice<?',[$master,$master+1000000])['n'];
                checkInput($account<$master+1000000,'Mastro senza sottoconti disponibili.');
                $link->execute_query('INSERT INTO gaz_001clfoco(codice,descri,adminid) VALUES(?,?,?)',[$account,$title,$_SESSION['user_name']]);}
        }
        $link->execute_query('INSERT INTO shub_gift_purpose(label,restricted,account) VALUES(?,?,?)',[$label,(int)$a['restricted'],$account]);
        return ['id'=>$link->insert_id];
    }
    $date=feeDate($a['date']??'');$rev=$a['action']==='gift_reverse';
    if($rev){
        $g=one('SELECT * FROM shub_gift WHERE id=?',[(int)($a['receipt']??0)]);
        checkInput($g&&!$g['reversal']&&$date>=$g['paid'],'Incasso assente, già stornato o data non valida.');
        $reason=trim($a['reason']??'');checkInput($reason!==''&&mb_strlen($reason)<=180,'Specificare il motivo dello storno.');
    }else{
        $name=trim($a['donor']??'');$tax=strtoupper(trim($a['tax']??''));$anon=$a['anonymous']??null;
        checkInput(is_bool($anon)&&($anon?($name===''&&$tax===''):($name!==''&&mb_strlen($name)<=100)),'Specificare il donatore oppure scegliere incasso anonimo.');
        checkInput($tax===''||preg_match('/^(?:\d{11}|[A-Z0-9]{16})$/D',$tax),'Formato del codice fiscale non valido.');
        $note=trim($a['note']??'');checkInput(mb_strlen($note)<=180,'Riferimento troppo lungo.');
        $person=null;if($tax!==''){
            $found=rows('SELECT id,ragso1,ragso2 FROM gaz_anagra WHERE codfis=?',[$tax]);
            checkInput(count($found)<=1,'Codice fiscale ambiguo in anagrafica.');
            if($found){$person=$found[0]['id'];$name=trim($found[0]['ragso1'].' '.$found[0]['ragso2']);}
        }
        $g=['amount'=>feeAmount($a['amount']??'')/100,'treasury'=>(int)($a['treasury']??0),'purpose_id'=>(int)($a['purpose']??0)];
    }
    $p=one('SELECT * FROM shub_gift_purpose WHERE id=?',[$g['purpose_id']]);checkInput($p,'Scegliere una destinazione configurata.');
    checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND (codice=? OR (codice DIV 1000000=? AND MOD(codice,1000000)>0))',[$g['treasury'],$admin_aziend['cassa_'],$admin_aziend['masban']]),'Conto di tesoreria non valido.');
    $id=tesmovInsert(['caucon'=>$rev?'SDO':'DON','descri'=>mb_substr(($rev?'Storno donazione: ':'Donazione: ').$p['label'],0,90),'datreg'=>$date,'datdoc'=>$date]);
    rigmocInsert(['id_tes'=>$id,'darave'=>$rev?'A':'D','codcon'=>$g['treasury'],'import'=>$g['amount']]);
    rigmocInsert(['id_tes'=>$id,'darave'=>$rev?'D':'A','codcon'=>$p['account'],'import'=>$g['amount']]);journal($id);
    if($rev){$link->execute_query('UPDATE shub_gift SET reversal=?,reversed_on=?,reason=? WHERE id=?',[$id,$date,$reason,$g['id']]);$link->execute_query('UPDATE gaz_001tesmov SET numdoc=? WHERE id_tes=?',['D-'.$g['id'],$id]);return ['entry'=>$id];}
    $link->execute_query('INSERT INTO shub_gift(purpose_id,person_id,donor,tax,note,paid,amount,treasury,entry_id) VALUES(?,?,?,?,?,?,?,?,?)',[$p['id'],$person,$name,$tax,$note,$date,$g['amount'],$g['treasury'],$id]);
    $receipt=$link->insert_id;
    $link->execute_query('UPDATE gaz_001tesmov SET numdoc=? WHERE id_tes=?',['D-'.$receipt,$id]);
    return ['receipt'=>$receipt,'entry'=>$id];
}
function giftReceipt($id){
    global $admin_aziend;
    $r=one('SELECT g.*,p.label,p.restricted,c.descri AS method FROM shub_gift g JOIN shub_gift_purpose p ON p.id=g.purpose_id JOIN gaz_001clfoco c ON c.codice=g.treasury WHERE g.id=?',[$id]);checkInput($r,'Ricevuta non disponibile.');
    $r['issuer']=$admin_aziend['ragso1'];$r['issuer_cf']=$admin_aziend['codfis'];$r['journal']=journal($r['entry_id']);return $r;
}
