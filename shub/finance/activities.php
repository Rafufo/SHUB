<?php
function activityList($year) {
    global $admin_aziend;
    checkInput($year>=2000&&$year<=2099,'Anno non valido.');
    $courses=rows('SELECT a.*,v.aliquo, (SELECT COUNT(*) FROM shub_booking b WHERE b.activity=a.id AND b.active=1) AS used FROM shub_activity a LEFT JOIN gaz_001aliiva v ON v.codice=a.vat WHERE YEAR(a.starts)=? ORDER BY a.starts,a.id',[$year]);
    $bookings=rows('SELECT b.*,a.title,a.price,d.numfat,d.id_con,r.amount AS refunded,r.entry AS refund_entry,r.credit AS refund_credit,r.reference AS refund_reference
        FROM shub_booking b JOIN shub_activity a ON a.id=b.activity LEFT JOIN gaz_001tesdoc d ON d.id_tes=b.invoice
        LEFT JOIN shub_booking_refund r ON r.booking=b.id WHERE YEAR(a.starts)=? ORDER BY b.id DESC',[$year]);
    foreach($bookings as &$b){
        if(!$b['invoice'])continue;
        $ref=referenceFor(sourceDoc($b['invoice']));$b['residual']=openAmount($ref);
        if($b['active'])$b['collected']=one("SELECT COALESCE(SUM(p.amount),0) AS amount FROM gaz_001paymov p
            JOIN gaz_001rigmoc r ON p.id_rigmoc_pay=r.id_rig JOIN gaz_001tesmov m ON m.id_tes=r.id_tes
            WHERE p.id_tesdoc_ref=? AND m.caucon IN ('RIM','BON')",[$ref])['amount'];
    }
    unset($b);
    return ['courses'=>$courses,'bookings'=>$bookings,
        'treasury'=>treasuryAccounts(),
        'payers'=>rows("SELECT c.codice,TRIM(CONCAT(a.ragso1,' ',a.ragso2)) AS name FROM gaz_001clfoco c JOIN gaz_anagra a ON a.id=c.id_anagra WHERE c.codice DIV 1000000=? ORDER BY name",[$admin_aziend['mascli']]),
        'accounts'=>rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice DIV 100000000=? AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0 ORDER BY descri',[(int)($admin_aziend['impven']/100000000)]),
        'vat'=>rows("SELECT codice,descri,aliquo FROM gaz_001aliiva WHERE tipiva='I' AND aliquo>0 ORDER BY codice"),
        'terms'=>rows("SELECT codice,descri FROM gaz_001pagame WHERE incaut=0 AND pagaut=0 AND tippag='O' AND numrat>0 ORDER BY codice")];
}
function activityWrite($a,$actor) {
    global $link,$admin_aziend;
    if($a['action']==='activity_create'){
        $title=trim($a['title']??'');$date=feeDate($a['starts']??'');
        $cap=filter_var($a['capacity']??null,FILTER_VALIDATE_INT);
        checkInput($title!==''&&strlen($title)<=90&&$cap>=1&&$cap<=100000,'Titolo o numero di posti non valido.');
        checkInput(in_array($a['mode']??'',['free','invoice'],true),'Scegliere la modalità della tariffa.');
        $price=$vat=$account=$term=null;
        if($a['mode']==='invoice'){
            $price=feeAmount($a['price']??'')/100;checkInput($price<=999999,'Prezzo oltre il limite del ciclo fatture.');
            $vat=(int)($a['vat']??0);$account=(int)($a['account']??0);$term=(int)($a['term']??0);
            checkInput(one("SELECT codice FROM gaz_001aliiva WHERE codice=? AND tipiva='I' AND aliquo>0",[$vat]),'Aliquota imponibile non valida.');
            checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND codice DIV 100000000=? AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0',[$account,(int)($admin_aziend['impven']/100000000)]),'Conto di ricavo non valido.');
            checkInput(one("SELECT codice FROM gaz_001pagame WHERE codice=? AND incaut=0 AND pagaut=0 AND tippag='O' AND numrat>0",[$term]),'Condizioni di pagamento non valide.');
        }
        $link->execute_query('INSERT INTO shub_activity(title,starts,capacity,price,vat,account,term) VALUES(?,?,?,?,?,?,?)',[$title,$date,$cap,$price??0,$vat,$account,$term]);return ['id'=>$link->insert_id];
    }
    if($a['action']==='activity_book'){
        $course=one('SELECT * FROM shub_activity WHERE id=?',[(int)($a['activity']??0)]);checkInput($course,'Attività inesistente.');
        $name=trim($a['participant']??'');$ref=strtoupper(trim($a['reference']??''));
        checkInput($name!==''&&mb_strlen($name)<=80&&preg_match('/^[A-Z0-9._-]{1,40}$/D',$ref),'Indicare partecipante e riferimento univoco (lettere, cifre, punto, trattino).');
        checkInput(!one('SELECT id FROM shub_booking WHERE activity=? AND person_ref=? AND active=1',[$course['id'],$ref]),'Partecipante già iscritto.');
        checkInput(one('SELECT COUNT(*) AS n FROM shub_booking WHERE activity=? AND active=1',[$course['id']])['n']<$course['capacity'],'Posti esauriti.');
        $payer=null;if($course['price']>0){$payer=(int)($a['payer']??0);checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND id_anagra>0 AND codice DIV 1000000=?',[$payer,$admin_aziend['mascli']]),'Scegliere il cliente intestatario della fattura.');}
        $link->execute_query('INSERT INTO shub_booking(activity,participant,person_ref,payer) VALUES(?,?,?,?)',[$course['id'],$name,$ref,$payer]);return ['id'=>$link->insert_id];
    }
    $b=one('SELECT b.*,a.price,a.title,a.term,a.account,a.vat FROM shub_booking b JOIN shub_activity a ON a.id=b.activity WHERE b.id=?',[(int)($a['booking']??0)]);checkInput($b&&$b['active'],'Prenotazione assente o annullata.');
    if($a['action']==='activity_refund')return refundActivity($a,$b,$actor);
    if($a['action']==='activity_cancel'){
        $reason=trim($a['reason']??'');checkInput($reason!==''&&mb_strlen($reason)<=150,'Specificare un motivo (massimo 150 caratteri).');
        $credit=null;
        if($b['invoice']){
            $original=detail($b['invoice']);$total=0;foreach($original['schedule'] as $r)if($r['kind']==='due')$total+=feeAmount($r['amount']);
            $remaining=(int)round((float)$original['residual']*100);
            if($remaining===$total){
                $credit=writeOperation(['action'=>'credit','source'=>$b['invoice'],'date'=>$a['date']??'','_fiscal_sales_block'=>$a['_fiscal_sales_block']??'',
                    'lines'=>[['description'=>'Annullamento iscrizione '.$b['id'],'quantity'=>'1','price'=>$b['price'],'account'=>$b['account'],'vat'=>$b['vat']]]],$actor)['id'];
            }else{
                $amount=one("SELECT COALESCE(SUM(p.amount),0) AS n FROM gaz_001tesdoc nc JOIN gaz_001rigmoc r ON r.id_tes=nc.id_con JOIN gaz_001paymov p ON p.id_rigmoc_pay=r.id_rig WHERE nc.tipdoc='FNC' AND nc.id_parent_doc=? AND p.id_tesdoc_ref=?",[$b['invoice'],referenceFor($original)])['n'];
                checkInput($remaining===0&&(int)round((float)$amount*100)===$total,'Incasso o rettifica parziale presente. Verificare la partita prima di annullare: nessun rimborso o storno eseguito.');
            }
        }
        $link->execute_query('UPDATE shub_booking SET active=NULL,cancel_reason=? WHERE id=?',[$reason,$b['id']]);return ['id'=>$b['id'],'credit'=>$credit];
    }
    checkInput($b['price']>0,'Iscrizione gratuita: nessuna fattura da generare.');
    if($b['invoice'])return ['id'=>(int)$b['invoice']];
    $r=writeOperation(['action'=>'issue','side'=>'sale','date'=>$a['date']??'','partner'=>$b['payer'],'term'=>$b['term'],'_fiscal_sales_block'=>$a['_fiscal_sales_block']??'',
        'lines'=>[['description'=>$b['title'],'quantity'=>'1','price'=>$b['price'],'account'=>$b['account'],'vat'=>$b['vat']]]],$actor);
    $link->execute_query('UPDATE shub_booking SET invoice=? WHERE id=?',[$r['id'],$b['id']]);return $r;
}

function refundActivity($a,$booking,$actor){
    global $link;
    checkInput($booking['invoice'] && !empty($a['confirmed']),'Serve un’iscrizione fatturata e un rimborso già eseguito.');
    $origin=detail($booking['invoice']);$ref=referenceFor($origin);
    $day=feeDate($a['date']??'');
    checkInput($day<=(new DateTimeImmutable('now',new DateTimeZone('Europe/Rome')))->format('Y-m-d'),'Indicare la data effettiva del rimborso.');
    $reason=grantText($a['reason']??'',150);$proof=grantText($a['reference']??'',100);
    $account=(string)($a['treasury']??'');
    checkInput(in_array($account,array_map('strval',array_column(treasuryAccounts(),'codice')),true),'Selezionare il conto di rimborso.');
    checkInput(!one("SELECT id_tes FROM gaz_001tesdoc WHERE id_parent_doc=? AND tipdoc='FNC'",[$booking['invoice']]),'Esiste già una nota di credito. Verificare la rettifica con la contabilità.');
    $collected=0;
    foreach($origin['schedule'] as $part){
        if($part['kind']==='settled'){
            checkInput(in_array($part['cause'],['RIM','BON'],true),'La partita contiene regolamenti diversi da un incasso ordinario.');
            checkInput($day>=$part['expiry'],'Data precedente a un incasso registrato.');
            $collected+=feeAmount($part['amount']);
        }
    }
    checkInput($collected>0 && feeAmount($a['amount']??'')===$collected,'Il rimborso deve corrispondere agli incassi effettivamente registrati.');
    $credit=writeOperation(['action'=>'credit','source'=>$booking['invoice'],'date'=>$day,'_fiscal_sales_block'=>$a['_fiscal_sales_block']??'',
        'lines'=>[['description'=>'Annullamento iscrizione '.$booking['id'],'quantity'=>'1','price'=>$booking['price'],
        'account'=>$booking['account'],'vat'=>$booking['vat']]]],$actor,null,$collected);
    checkInput((int)round(100*(float)openAmount($ref))===-$collected,'La nota di credito non coincide con il rimborso atteso.');
    $amount=number_format($collected/100,2,'.','');
    $entry=tesmovInsert(['caucon'=>'RCO','descri'=>'Rimborso iscrizione '.$booking['id'],'datreg'=>$day,'datdoc'=>$day,
        'numdoc'=>$origin['numfat'],'clfoco'=>$origin['clfoco']]);
    $customer=rigmocInsert(['id_tes'=>$entry,'darave'=>'D','codcon'=>$origin['clfoco'],'import'=>$amount]);
    rigmocInsert(['id_tes'=>$entry,'darave'=>'A','codcon'=>(int)$account,'import'=>$amount]);
    paymovInsert(['id_tesdoc_ref'=>$ref,'id_rigmoc_doc'=>$customer,'amount'=>$amount,'expiry'=>$day]);
    journal($entry);
    checkInput((float)openAmount($ref)===0.0,'La partita non quadra dopo il rimborso.');
    $link->execute_query('INSERT INTO shub_booking_refund VALUES(?,?,?,?,?,?)',[$booking['id'],$credit['id'],$entry,$amount,$day,$proof]);
    $link->execute_query('UPDATE shub_booking SET active=NULL,cancel_reason=? WHERE id=?',[$reason,$booking['id']]);
    return ['id'=>$booking['id'],'credit'=>$credit['id'],'entry'=>$entry,'amount'=>$amount];
}
