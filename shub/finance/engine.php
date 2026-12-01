<?php
// CLI entry point for the GAzie accounting routines.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
function failInput($message) { throw new DomainException($message); }
function checkInput($valid, $message) { if (!$valid) failInput($message); }
function rows($sql, $params=[]) {
    global $link;
    return $link->execute_query($sql,$params)->fetch_all(MYSQLI_ASSOC);
}
function one($sql,$params=[]) { return rows($sql,$params)[0] ?? null; }
function saveOriginalXml($id, $filename, $xml) {
    global $link;
    $postgres = $link instanceof LedgerDatabase;
    $content = $postgres ? "decode(?, 'base64')" : '?';
    $link->execute_query("UPDATE gaz_001tesdoc SET fattura_elettronica_original_content=$content,fattura_elettronica_original_name=? WHERE id_tes=?",
        [$postgres ? base64_encode($xml) : $xml, $filename, $id]);
}
function moneyInput($value,$decimals,$max) {
    checkInput(is_scalar($value) && preg_match('/^\d{1,8}(\.\d{1,'.$decimals.'})?$/D',(string)$value) && (float)$value>0 && (float)$value<=$max,'Importo o quantità non validi.');
    return (string)$value;
}
function journal($id) {
    $lines=rows('SELECT r.darave,r.codcon,c.descri,r.import FROM gaz_001rigmoc r LEFT JOIN gaz_001clfoco c ON c.codice=r.codcon WHERE r.id_tes=? ORDER BY r.id_rig',[$id]);
    $balance=one("SELECT COUNT(*) AS n,SUM(IF(darave='D',import,-import)) AS diff FROM gaz_001rigmoc WHERE id_tes=?",[$id]);
    if($balance['n']<2 || $balance['diff']!=0) throw new RuntimeException('Movimento non quadrato');
    return $lines;
}
function sourceDoc($id) {
    $d=one('SELECT id_tes,tipdoc,numfat,datfat,clfoco,id_con,pagame,protoc,id_parent_doc,datreg,(OCTET_LENGTH(fattura_elettronica_original_content)>0) AS has_xml FROM gaz_001tesdoc WHERE id_tes=? AND tipdoc IN (\'FAI\',\'AFA\',\'FNC\',\'AFC\')',[$id]);
    checkInput($d && $d['id_con']>0,'Documento contabilizzato non trovato.');
    return $d;
}
function referenceFor($doc) {
    $r=one('SELECT DISTINCT p.id_tesdoc_ref AS ref FROM gaz_001rigmoc r JOIN gaz_001paymov p ON p.id_rigmoc_doc=r.id_rig WHERE r.id_tes=?',[$doc['id_con']]);
    checkInput($r && preg_match('/^\d+$/D',$r['ref']),'Partita originaria non disponibile.');
    return $r['ref'];
}
function openAmount($ref) {
    return one('SELECT SUM(IF(id_rigmoc_doc>0,amount,-amount)) AS remaining FROM gaz_001paymov WHERE id_tesdoc_ref=?',[$ref])['remaining'];
}
function openInstallments($docId=null) {
    $documentFilter = $docId === null ? '' : 'AND t.id_tes=?';
    return rows("WITH closed_items AS (
            SELECT id_tesdoc_ref,SUM(amount) AS closed FROM gaz_001paymov WHERE id_rigmoc_doc=0 AND id_rigmoc_pay>0 GROUP BY id_tesdoc_ref
        ), installments AS (
            SELECT t.id_tes,t.tipdoc,t.numfat,c.descri AS partner,p.id,p.expiry,p.amount,
              SUM(p.amount) OVER(PARTITION BY p.id_tesdoc_ref ORDER BY p.expiry,p.id ROWS UNBOUNDED PRECEDING) AS cumulative,
              COALESCE(s.closed,0) AS closed
            FROM gaz_001paymov p JOIN gaz_001rigmoc r ON r.id_rig=p.id_rigmoc_doc
            JOIN gaz_001tesdoc t ON t.id_con=r.id_tes JOIN gaz_001clfoco c ON c.codice=t.clfoco
            LEFT JOIN closed_items s ON s.id_tesdoc_ref=p.id_tesdoc_ref WHERE t.tipdoc IN ('FAI','AFA') $documentFilter
        ) SELECT id AS installment,id_tes,tipdoc,numfat,partner,expiry,amount,LEAST(amount,cumulative-closed) AS residual
          FROM installments WHERE cumulative>closed ORDER BY expiry,id", $docId === null ? [] : [$docId]);
}
function catalog() {
    global $admin_aziend;
    return [
        'defaults'=>['sale'=>$admin_aziend['impven'],'purchase'=>$admin_aziend['impacq']],
        'accounts'=>rows("SELECT codice,descri,IF(codice DIV 100000000=?,'sale','purchase') AS side FROM gaz_001clfoco WHERE codice DIV 100000000 IN (?,?) AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0 ORDER BY codice",[(int)($admin_aziend['impven']/100000000),(int)($admin_aziend['impven']/100000000),(int)($admin_aziend['impacq']/100000000)]),
        'treasury'=>rows('SELECT codice,descri FROM gaz_001clfoco WHERE codice=? OR (codice DIV 1000000=? AND MOD(codice,1000000)>0) ORDER BY codice=? DESC,codice',[$admin_aziend['cassa_'],$admin_aziend['masban'],$admin_aziend['cassa_']]),
        'dues'=>openInstallments(),
        'partners'=>rows("SELECT c.codice,TRIM(CONCAT(a.ragso1,' ',a.ragso2)) AS name,IF(c.codice DIV 1000000=?,'sale','purchase') AS side FROM gaz_001clfoco c JOIN gaz_anagra a ON a.id=c.id_anagra WHERE c.codice DIV 1000000 IN (?,?) ORDER BY name",[$admin_aziend['mascli'],$admin_aziend['mascli'],$admin_aziend['masfor']]),
        'vat'=>rows("SELECT codice,descri,aliquo FROM gaz_001aliiva WHERE tipiva='I' AND aliquo>0 ORDER BY aliquo"),
        'terms'=>rows("SELECT codice,descri,numrat FROM gaz_001pagame WHERE incaut=0 AND pagaut=0 AND tippag='O' AND numrat>0 ORDER BY codice"),
        'quotes'=>rows("SELECT q.*,t.datemi,t.numdoc,o.numdoc AS order_number,o.datemi AS order_date,c.descri AS partner FROM shub_quote q JOIN gaz_001tesbro t ON t.id_tes=q.quote_id LEFT JOIN gaz_001tesbro o ON o.id_tes=q.order_id JOIN gaz_001clfoco c ON c.codice=t.clfoco ORDER BY t.datemi DESC,t.id_tes DESC"),
        'order_invoices'=>rows("SELECT DISTINCT b.order_id,b.invoice,t.numfat,t.datfat FROM shub_order_billing b JOIN gaz_001tesdoc t ON t.id_tes=b.invoice ORDER BY b.invoice"),
        'quote_lines'=>rows("SELECT r.id_tes,r.id_rig,IF(q.invoice IS NOT NULL AND r.id_tes=q.order_id,0,r.quanti-COALESCE((SELECT SUM(quantity) FROM shub_order_billing WHERE line_id=r.id_rig),0)) AS remaining,r.descri,r.quanti,r.prelis,r.pervat FROM gaz_001rigbro r JOIN shub_quote q ON r.id_tes IN (q.quote_id,q.order_id) ORDER BY r.id_tes,r.nrow"),
        'documents'=>rows("SELECT t.id_tes,t.tipdoc,t.numfat,t.datfat,t.id_con,COALESCE(NULLIF(TRIM(CONCAT_WS(' ',a.ragso1,a.ragso2)),''),c.descri) AS partner,
            (SELECT SUM(v.imponi+v.impost) FROM gaz_001rigmoi v WHERE v.id_tes=t.id_con) AS total,
            EXISTS(SELECT 1 FROM gaz_001rigmoc r JOIN gaz_001paymov p ON p.id_rigmoc_doc=r.id_rig WHERE r.id_tes=t.id_con) AS has_schedule FROM gaz_001tesdoc t LEFT JOIN gaz_001clfoco c ON c.codice=t.clfoco LEFT JOIN gaz_anagra a ON a.id=c.id_anagra WHERE t.tipdoc IN ('FAI','AFA','FNC','AFC') ORDER BY t.datfat DESC,t.id_tes DESC"),
    ];
}
function detail($id) {
    $d=sourceDoc($id);
    if(in_array($d['tipdoc'],['FAI','FNC'],true))$d['destination']=one('SELECT a.fe_cod_univoco AS code FROM gaz_anagra a JOIN gaz_001clfoco c ON c.id_anagra=a.id WHERE c.codice=?',[$d['clfoco']])['code']??'';
    $d['lines']=rows('SELECT descri,quanti,prelis,pervat,codric,codvat FROM gaz_001rigdoc WHERE id_tes=? ORDER BY nrow',[$id]);
    $d['journal']=journal($d['id_con']);
    $d['vat']=rows('SELECT imponi,impost,periva FROM gaz_001rigmoi WHERE id_tes=? ORDER BY id_rig',[$d['id_con']]);
    if(in_array($d['tipdoc'],['AFA','FAI'],true)) {
        $ref=referenceFor($d);$d['residual']=openAmount($ref);
        $d['schedule']=rows("SELECT p.expiry,p.amount,CASE WHEN m.caucon='RCO' THEN 'refund' WHEN p.id_rigmoc_doc>0 THEN 'due' ELSE 'settled' END AS kind,r.id_tes AS entry,m.caucon AS cause,m.descri FROM gaz_001paymov p JOIN gaz_001rigmoc r ON r.id_rig=IF(p.id_rigmoc_doc>0,p.id_rigmoc_doc,p.id_rigmoc_pay) JOIN gaz_001tesmov m ON m.id_tes=r.id_tes WHERE p.id_tesdoc_ref=? ORDER BY p.id",[$ref]);
        foreach($d['schedule'] as &$part){if($part['kind']==='settled')$part['journal']=journal($part['entry']);}
    }
    return $d;
}
require_once __DIR__.'/purchase_xml.php';
require_once __DIR__.'/sales_xml.php';
require_once __DIR__.'/fees.php';
require_once __DIR__.'/members.php';
require_once __DIR__.'/nature.php';
require_once __DIR__.'/gifts.php';
require_once __DIR__.'/activities.php';
require_once __DIR__.'/grants.php';
require_once __DIR__.'/loans.php';
require_once __DIR__.'/treasury.php';
require_once __DIR__.'/closing.php';
require_once __DIR__.'/volunteers.php';
require_once __DIR__.'/personnel.php';
require_once __DIR__.'/projects.php';
require_once __DIR__.'/agenda.php';
function writeOperation($a,$actor,$installments=null,$refundCents=0) {
    global $admin_aziend,$gTables,$link;
    $action=$a['action'];
    if(in_array($action,['quote_bill','quote_cancel','quote_order','order_bill','order_cancel'],true)){
        $q=one('SELECT q.*,t.datemi,t.clfoco,t.pagame FROM shub_quote q JOIN gaz_001tesbro t ON t.id_tes=q.quote_id WHERE quote_id=?',[(int)($a['quote']??0)]);
        checkInput($q&&!$q['invoice']&&!$q['cancelled'],'Preventivo non disponibile.');
        $order=!empty($q['order_id']);
        checkInput($order===in_array($action,['order_bill','order_cancel'],true),'Lo stato del documento è cambiato. Riaprire il registro.');
        $source=$order?one("SELECT id_tes,datemi,clfoco,pagame FROM gaz_001tesbro WHERE id_tes=? AND tipdoc='VOR'",[$q['order_id']]):$q;
        if($action==='quote_order'){
            $date=feeDate($a['date']??'');
            checkInput($date>=$q['datemi'],'La data ordine precede il preventivo.');
            $number=1+(int)one("SELECT MAX(numdoc) AS n FROM gaz_001tesbro WHERE tipdoc='VOR' AND YEAR(datemi)=YEAR(?)",[$date])['n'];
            $id=tesbroInsert(['seziva'=>1,'tipdoc'=>'VOR','numdoc'=>$number,'datemi'=>$date,'clfoco'=>$q['clfoco'],
                'pagame'=>$q['pagame'],'id_parent_doc'=>$q['quote_id'],'status'=>'GENERATO','template'=>'Ordine']);
            foreach(rows('SELECT nrow,tiprig,descri,unimis,quanti,prelis,codvat,pervat,codric FROM gaz_001rigbro WHERE id_tes=? ORDER BY nrow',[$q['quote_id']]) as $row)
                rigbroInsert(['id_tes'=>$id]+$row);
            $link->execute_query('UPDATE shub_quote SET order_id=? WHERE quote_id=?',[$id,$q['quote_id']]);
            return ['order'=>$id,'number'=>$number];
        }
        if(in_array($action,['quote_cancel','order_cancel'],true)){
            $link->execute_query('UPDATE shub_quote SET cancelled=1 WHERE quote_id=?',[$q['quote_id']]);
            return ['quote'=>$q['quote_id']];
        }
        checkInput(feeDate($a['date']??'')>=$source['datemi'],'La fattura precede il documento commerciale.');
        $lines=rows('SELECT r.id_rig,r.descri AS description,CAST(r.quanti AS DECIMAL(12,2)) AS quantity,CAST(r.prelis AS DECIMAL(12,2)) AS price,r.codvat AS vat,r.codric AS account,r.pervat,v.aliquo FROM gaz_001rigbro r LEFT JOIN gaz_001aliiva v ON v.codice=r.codvat WHERE r.id_tes=? ORDER BY r.nrow',[$order?$q['order_id']:$q['quote_id']]);
        $complete=true;
        if($order){
            $used=array_column(rows('SELECT line_id,SUM(quantity) AS quantity FROM shub_order_billing WHERE order_id=? GROUP BY line_id',[$q['order_id']]),'quantity','line_id');
            $selected=$a['quantities']??null;
            checkInput($selected===null || is_array($selected),'Quantità non valide.');
            $billLines=[];
            foreach($lines as $line){
                $id=$line['id_rig'];
                $left=(int)round(100*$line['quantity'])-(int)round(100*($used[$id]??0));
                $qty=$selected===null?$left:loanCents($selected[$id]??0);
                if($selected!==null)unset($selected[$id]);
                checkInput($qty<=$left,'Quantità superiore al residuo della riga.');
                if($qty<$left)$complete=false;
                if(!$qty)continue;
                $line['quantity']=number_format($qty/100,2,'.','');
                $billLines[]=$line;
            }
            checkInput(empty($selected) && $billLines,'Seleziona quantità positive sulle righe di questo ordine.');
            $lines=$billLines;
        }
        foreach($lines as $l)checkInput($l['aliquo']!==null && $l['pervat']==$l['aliquo'],'Aliquota IVA modificata: verificare il preventivo.');
        $bill=writeOperation(['action'=>'issue','side'=>'sale','date'=>$a['date'],'partner'=>$source['clfoco'],'term'=>$source['pagame'],'lines'=>$lines,
            '_fiscal_sales_block'=>$a['_fiscal_sales_block']??''],$actor);
        if($order)foreach($lines as $line){
            $link->execute_query('INSERT INTO shub_order_billing(order_id,line_id,invoice,quantity) VALUES(?,?,?,?)',
                [$q['order_id'],$line['id_rig'],$bill['id'],$line['quantity']]);
        }
        if($complete)$link->execute_query('UPDATE shub_quote SET invoice=? WHERE quote_id=?',[$bill['id'],$q['quote_id']]);
        return $bill;
    }
    if($action==='close_year')return closeYear($a);
    if($action==='closing_adjustment')return closeAdjustment($a);
    if(str_starts_with($action,'volunteer_'))return volunteerWrite($a);
    if(str_starts_with($action,'staff_'))return staffWrite($a);
    if(str_starts_with($action,'member_'))return writeMembers($a);
    if(in_array($action,['nature_post','nature_reverse'],true))return natureWrite($a);
    if($action==='treasury_transfer')return treasuryTransfer($a);
    if(in_array($action,['loan_open','loan_pay','loan_reverse'],true))return loanWrite($a);
    if(in_array($action,['grant_award','grant_collect','grant_reverse','grant_cost','grant_unassign','grant_change','grant_return','grant_return_reverse'],true))return grantWrite($a);
    if(in_array($action,['activity_create','activity_book','activity_bill','activity_cancel','activity_refund'],true))return activityWrite($a,$actor);
    if(in_array($action,['gift_purpose','gift_collect','gift_reverse'],true))return giftWrite($a);
    if(in_array($action,['fee_member','fee_plan','fee_assign','fee_collect','fee_reverse'],true))return feeWrite($a);
    if($action==='export_xml')return makeSalesXml($a);
    if($action==='import_xml')return importPurchaseXml($a,$actor);
    if($action==='partner'){
        $sale=($a['side']??'')==='sale';
        checkInput(in_array($a['side']??'',['sale','purchase'],true),'Scegli cliente o fornitore.');
        $name=trim($a['name']??'');$tax=strtoupper(trim($a['tax']??''));$vat=trim($a['vat_number']??'');
        checkInput($name!==''&&mb_strlen($name)<=50,'Denominazione richiesta (max 50 caratteri).');
        checkInput(preg_match('/^(?:[0-9]{11}|[A-Z0-9]{16})$/D',$tax),'Codice fiscale non valido.');
        checkInput($vat===''||preg_match('/^[0-9]{11}$/D',$vat),'Partita IVA italiana non valida.');
        $address=trim($a['address']??'');$city=trim($a['city']??'');$zip=$a['zip']??'';$province=strtoupper($a['province']??'');
        checkInput($address!==''&&mb_strlen($address)<=60&&$city!==''&&mb_strlen($city)<=60&&preg_match('/^\d{5}$/D',$zip)&&preg_match('/^[A-Z]{2}$/D',$province),'Completa indirizzo, comune, CAP e provincia.');
        $master=$sale?$admin_aziend['mascli']:$admin_aziend['masfor'];
        $matches=rows("SELECT id,ragso1,codfis,pariva FROM gaz_anagra WHERE codfis=? OR (?<>'' AND pariva=?)",[$tax,$vat,$vat]);
        checkInput(count($matches)<2,'Identificativi associati a controparti differenti.');
        if($matches){$found=$matches[0];checkInput($tax===$found['codfis']&&($vat===''||$vat===$found['pariva']),'Identificativi fiscali discordanti.');
            $id=$found['id'];$name=$found['ragso1'];
        }else{
            gaz_dbi_insert_anagra(['ragso1'=>$name,'codfis'=>$tax,'pariva'=>$vat,'indspe'=>$address,'citspe'=>$city,'capspe'=>$zip,'prospe'=>$province,'country'=>'IT','id_currency'=>1,'id_language'=>1]);
            $id=gaz_dbi_last_id();
        }
        $existing=one('SELECT codice FROM gaz_001clfoco WHERE id_anagra=? AND codice DIV 1000000=?',[$id,$master]);
        $code=$existing?$existing['codice']:(new Anagrafica())->anagra_to_clfoco(['ragso1'=>$name,'id_anagra'=>$id],$master,3);
        return ['partner'=>(int)$code,'side'=>$sale?'sale':'purchase'];
    }
    $date=$a['date']??'';
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    checkInput($parsed && $parsed->format('Y-m-d')===$date,'Data non valida.');
    $year=(int)$parsed->format('Y');checkInput($year>=2000 && $year<=2099,'Esercizio non valido.');
    $src=null;
    if($action==='settle'||$action==='credit'){
        $src=sourceDoc((int)($a['source']??0));checkInput(in_array($src['tipdoc'],['FAI','AFA'],true),'Seleziona una fattura.');
        checkInput($date >= $src['datfat'],'La data precede la fattura.');
        $ref=referenceFor($src);$available=openAmount($ref);
    }
    if($action==='settle'){
        $amount=moneyInput($a['amount']??'',2,99999999);checkInput((float)$amount<=(float)$available,'Importo superiore al residuo.');
        if(isset($a['installment'])){
            $next=openInstallments($src['id_tes'])[0]??null;
            checkInput($next && (string)$next['installment']===(string)$a['installment']
                && feeAmount($amount)<=feeAmount($next['residual']),
                'La rata o il residuo sono cambiati. Aggiorna lo scadenzario.');
        }
        $sale=$src['tipdoc']==='FAI';
        $account=(int)($a['treasury']??$admin_aziend['cassa_']);
        $cash=$account===$admin_aziend['cassa_'] || $account===(int)$admin_aziend['cassa_'];
        checkInput($cash||one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND codice DIV 1000000=? AND MOD(codice,1000000)>0',[$account,$admin_aziend['masban']]),'Conto di tesoreria non valido.');
        $entry=tesmovInsert(['caucon'=>$sale?($cash?'RIM':'BON'):($cash?'PFC':'PFB'),'descri'=>($sale?'Incasso':'Pagamento').' fattura '.$src['numfat'],'datreg'=>$date,'datdoc'=>$date,'numdoc'=>$src['numfat'],'clfoco'=>$src['clfoco']]);
        $r=rigmocInsert(['id_tes'=>$entry,'darave'=>$sale?'A':'D','codcon'=>$src['clfoco'],'import'=>$amount]);
        rigmocInsert(['id_tes'=>$entry,'darave'=>$sale?'D':'A','codcon'=>$account,'import'=>$amount]);
        paymovInsert(['id_tesdoc_ref'=>$ref,'id_rigmoc_pay'=>$r,'amount'=>$amount,'expiry'=>$date]);
        journal($entry);
        return ['id'=>(int)$src['id_tes'],'entry'=>(int)$entry];
    }
    checkInput(in_array($action,['issue','credit','quote_create'],true),'Operazione non prevista.');
    $sale=$src?$src['tipdoc']==='FAI':($a['side']??'')==='sale';
    if(!$src)checkInput(in_array($a['side']??'',['purchase','sale'],true),'Ciclo non valido.');
    $quote=$action==='quote_create';
    if($sale&&!$quote)checkInput(empty($a['_fiscal_sales_block']),$a['_fiscal_sales_block']??'');
    checkInput(!$quote||$sale,'Il preventivo deve essere di vendita.');
    $type=$sale?($src?'FNC':'FAI'):($src?'AFC':'AFA');
    $docDate=$a['document_date']??$date;
    $parsedDoc=DateTimeImmutable::createFromFormat('!Y-m-d',$docDate);
    checkInput($parsedDoc && $parsedDoc->format('Y-m-d')===$docDate && $docDate<=$date && (!$sale||$docDate===$date),'Data documento incompatibile con la registrazione.');
    $partner=(int)($src?$src['clfoco']:($a['partner']??0));$term=(int)($src?$src['pagame']:($a['term']??0));
    checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND id_anagra>0 AND codice DIV 1000000=?',[$partner,$sale?$admin_aziend['mascli']:$admin_aziend['masfor']]),'Controparte non valida.');
    checkInput(one("SELECT codice FROM gaz_001pagame WHERE codice=? AND pagaut=0 AND incaut=0 AND tippag='O' AND numrat>0",[$term]),'Condizioni di pagamento non supportate.');
    $types=$sale?"'FAI','FNC'":"'AFA','AFC'";
    $last=$quote?one("SELECT MAX(numdoc) AS n,NULL AS lastdate FROM gaz_001tesbro WHERE tipdoc='VPR' AND YEAR(datemi)=?",[$year]):one("SELECT MAX(protoc) AS n,MAX(datreg) AS lastdate FROM gaz_001tesdoc WHERE seziva=1 AND YEAR(datreg)=? AND tipdoc IN ($types)",[$year]);
    checkInput(!$last['lastdate']||$date >= $last['lastdate'],'Data precedente all’ultimo documento del registro.');
    $number=(int)$last['n']+1;$external=$sale?(string)$number:trim($a['number']??'');
    checkInput(strlen($external)>0 && strlen($external)<=20,'Indicare il numero del documento fornitore (max 20 caratteri).');
    if(!$sale)checkInput(!one('SELECT id_tes FROM gaz_001tesdoc WHERE clfoco=? AND tipdoc=? AND numfat=? AND YEAR(datfat)=?',[$partner,$type,$external,(int)$parsedDoc->format('Y')]),'Documento fornitore già registrato.');
    $lines=$a['lines']??[];checkInput(is_array($lines)&&count($lines)>0&&count($lines)<=100,'Inserire da 1 a 100 righe.');
    $id=$quote?tesbroInsert(['seziva'=>1,'tipdoc'=>'VPR','numdoc'=>$number,'datemi'=>$docDate,'clfoco'=>$partner,'pagame'=>$term,'template'=>'Preventivo']):tesdocInsert(['seziva'=>1,'tipdoc'=>$type,'datemi'=>$docDate,'datreg'=>$date,'datfat'=>$docDate,'numdoc'=>$number,'numfat'=>$external,'protoc'=>$number,'clfoco'=>$partner,'pagame'=>$term,'id_parent_doc'=>$src?$src['id_tes']:0,'template'=>$sale?'FatturaImmediata':'FatturaAcquisto']);
    $maximumNet=0;
    foreach($lines as $i=>$r){
        $description=trim($r['description']??'');checkInput($description!==''&&strlen($description)<=100,'Descrizione richiesta (max 100 byte).');
        $quantity=moneyInput($r['quantity']??'',2,99999);$price=moneyInput($r['price']??'',2,999999);
        $vat=one("SELECT codice,aliquo FROM gaz_001aliiva WHERE codice=? AND tipiva='I' AND aliquo>0",[(int)($r['vat']??0)]);
        checkInput($vat,'Codice IVA ordinaria non valido.');
        checkInput((float)$price*(float)$quantity<100000000,'Riga fuori limite.');
        $maximumNet+=round((float)$price*(float)$quantity,2);
        checkInput($maximumNet<100000000,'Totale documento fuori limite.');
        $defaultAccount=$sale?$admin_aziend['impven']:$admin_aziend['impacq'];
        $account=(int)($r['account']??$defaultAccount);
        checkInput(one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND codice DIV 100000000=? AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0',[$account,(int)($defaultAccount/100000000)]),'Conto di costo o ricavo non valido.');
        if($src)checkInput(one('SELECT id_rig FROM gaz_001rigdoc WHERE id_tes=? AND codvat=? AND codric=?',[$src['id_tes'],$vat['codice'],$account]),'La rettifica deve usare aliquota e conto di una riga della fattura originaria.');
        $insertLine=$quote?'rigbroInsert':'rigdocInsert';
        $insertLine(['id_tes'=>$id,'tiprig'=>0,'nrow'=>$i+1,'descri'=>$description,'unimis'=>'N','quanti'=>$quantity,'prelis'=>$price,'codvat'=>$vat['codice'],'pervat'=>$vat['aliquo'],'codric'=>$account]);
    }
    if($quote){
        $link->execute_query('INSERT INTO shub_quote(quote_id) VALUES(?)',[$id]);
        return ['quote'=>$id,'number'=>$number];
    }
    if($installments!==null){
        foreach($installments as $r)$link->execute_query('INSERT INTO gaz_001expdoc(id_tes,CondizioniPagamento,ModalitaPagamento,DataScadenzaPagamento,ImportoPagamento,GiorniTerminiPagamento) VALUES(?,?,?,?,?,0)',[$id,$r['terms'],$r['method'],$r['date'],$r['amount']]);
    }
    $module=$sale?'vendit':'acquis';chdir(__DIR__.'/../../vendor/gazie/modules/'.$module);
    require 'accounting_service.inc.php';require 'lang.italian.php';
    $docs=getDocumentsAccounts($sale?'F':'AF',1,false,999999999,$id,$src?$ref:null);
    checkInput(count($docs)===1,'Impossibile contabilizzare il documento selezionato.');
    $form=[];if($src)$form['accpaymov_'.$number]=$ref;
    gazPostSelectedDocuments($docs,$form,$strScript['accounting_documents.php']);
    $d=detail($id);if($src){
        $close=one('SELECT SUM(p.amount) AS amount FROM gaz_001paymov p JOIN gaz_001rigmoc r ON r.id_rig=p.id_rigmoc_pay WHERE r.id_tes=? AND p.id_tesdoc_ref=?',[$d['id_con'],$ref]);
        checkInput($close['amount']>0 && (int)round(100*(float)$close['amount'])<=(int)round(100*(float)$available)+$refundCents,
            'La nota di credito supera il residuo o non chiude la partita selezionata.');
    }
    return ['id'=>(int)$id,'entry'=>(int)$d['id_con']];
}
try{
    $a=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $_SERVER['REQUEST_URI']='/modules/shub/finance';$_SERVER['PHP_SELF']='/modules/shub/finance';
    chdir(__DIR__.'/../../vendor/gazie/modules/vendit');
    require '../../config/config/gconfig.php';$Host=getenv('SHUB_BOOK_HOST')?:'127.0.0.1';$User=getenv('SHUB_BOOK_USER')?:'shub_lab';$Password=getenv('SHUB_LAB_PASSWORD');$Database=getenv('SHUB_BOOK_DB')?:'gazie';
    $postgres = getenv('SHUB_BOOK_BACKEND') === 'postgresql';
    if ($postgres) {
        require __DIR__.'/postgresql/driver.php';
    } else {
        ini_set('mysqli.default_port',getenv('SHUB_BOOK_PORT')?:'3317');
        require '../../library/include/mysqli.lib.php';
    }
    require '../../library/include/function.inc.php';require '../../library/include/calsca.inc.php';
    foreach(['tesbro','rigbro','tesdoc','rigdoc','tesmov','rigmoc','rigmoi','paymov','clfoco','aliiva','pagame','expdoc','assets','artico','company_config','caucon'] as $t)$gTables[$t]='gaz_001'.$t;
    foreach(['anagra','aziend','country','config'] as $t)$gTables[$t]='gaz_'.$t;
    $admin_aziend=one('SELECT * FROM gaz_aziend WHERE codice=1');$admin_aziend['lang']='italian';
    $actor=$a['actor'];$_SESSION['user_name']=$actor;$_SESSION['company_id']=1;
    $gazTimeFormatter=new IntlDateFormatter('it_IT',IntlDateFormatter::FULL,IntlDateFormatter::FULL,'Europe/Rome');
    if($a['action']==='catalog')$out=catalog();
    elseif($a['action']==='book_identity')$out=['name'=>$admin_aziend['ragso1'],'tax'=>$admin_aziend['codfis'],'vat'=>$admin_aziend['pariva']];
    elseif($a['action']==='grant_entry'){$r=one('SELECT entry_id,reversal FROM shub_award_payment WHERE id=?',[(int)$a['id']]);checkInput($r,'Incasso non disponibile.');$out=['original'=>journal($r['entry_id']),'reverse'=>$r['reversal']?journal($r['reversal']):[]];}
    elseif($a['action']==='desk_dues')$out=openInstallments();
    elseif($a['action']==='agenda')$out=agendaCatalog();
    elseif($a['action']==='report_sources'){require_once __DIR__.'/report_sources.php';$out=reportSources();}
    elseif($a['action']==='report_invoice'){require_once __DIR__.'/report_sources.php';$out=reportInvoice((int)$a['id']);}
    elseif($a['action']==='public_support'){require_once __DIR__.'/public_support.php';$out=publicSupport($a);}
    elseif($a['action']==='five_mille_ledger'){
        require_once __DIR__.'/five_mille.php';
        $link->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
        $out=fiveMilleLedger($a);
        $link->commit();
    }
    elseif($a['action']==='cash_report'){require_once __DIR__.'/cash_report.php';$link->begin_transaction();$out=cashReportData((int)$a['year']);$link->commit();}
    elseif($a['action']==='project_sources'){require_once __DIR__.'/projects.php';$link->begin_transaction();$out=projectSources();$link->commit();}
    elseif($a['action']==='project_costs'){$link->begin_transaction();$out=projectCostCatalog();$link->commit();}
    elseif($a['action']==='book_report'){require_once __DIR__.'/reports.php';$out=bookReport($a);}
    elseif(in_array($a['action'],['fiscal_register','fiscal_payroll','fiscal_invoices'],true)){
        require_once __DIR__.'/fiscal.php';$link->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
        $out=match($a['action']){
            'fiscal_register'=>fiscalRegister((int)$a['year']),
            'fiscal_payroll'=>fiscalPayroll((int)$a['year']),
            'fiscal_invoices'=>fiscalInvoices((int)$a['year']),
        };$link->commit();
    }
    elseif($a['action']==='annual_accrual'){
        require_once __DIR__.'/reports.php';$link->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
        $out=annualAccrual($a);$link->commit();
    }
    elseif($a['action']==='closing_history')$out=rows("SELECT id_tes,datreg,descri,caucon FROM gaz_001tesmov WHERE caucon IN ('CHI','APE') ORDER BY datreg DESC,id_tes DESC");
    elseif($a['action']==='closing_accounts')$out=adjustmentAccounts();
    elseif($a['action']==='closing_origin')$out=adjustmentOrigin((int)$a['entry']);
    elseif($a['action']==='closing_preview'){$p=closingPlan($a['date']);$out=['preview'=>hash('sha256',json_encode($p)),'start'=>$p['from'],'opening'=>$p['opening'],'result'=>$p['result']];}
    elseif($a['action']==='period_ledger'){require_once __DIR__.'/ledger.php';$link->begin_transaction();$out=periodLedger($a);$link->commit();}
    elseif($a['action']==='volunteers')$out=volunteerCatalog($a);
    elseif($a['action']==='volunteer_overview')$out=['claims'=>rows(volunteerClaims().' WHERE c.reversal IS NULL ORDER BY c.due,c.id')];
    elseif($a['action']==='staff_catalog')$out=staffCatalog();
    elseif($a['action']==='staff_detail'){
        $id=volunteerId($a['batch']??'');
        $out=['batch'=>one('SELECT * FROM shub_staff_batch WHERE id=?',[$id]),
            'payments'=>rows('SELECT p.*,d.name,d.kind FROM shub_staff_payment p JOIN shub_staff_due d ON d.id=p.due_id WHERE d.batch=? ORDER BY p.posted,p.id',[$id])];
    }
    elseif($a['action']==='treasury_accounts')$out=treasuryAccounts();
    elseif($a['action']==='treasury')$out=treasuryCatalog();
    elseif($a['action']==='loans')$out=loanCatalog();
    elseif($a['action']==='loan_entry'){$m=one('SELECT entry_id,reversal FROM shub_loan_move WHERE id=?',[(int)$a['id']]);checkInput($m,'Movimento non disponibile.');$out=['original'=>journal($m['entry_id']),'reverse'=>$m['reversal']?journal($m['reversal']):[]];}
    elseif($a['action']==='grants')$out=grantCatalog();
    elseif($a['action']==='activities')$out=activityList((int)$a['year']);
    elseif($a['action']==='crm_bookings'){
        $reference=$a['reference']??'';
        checkInput(is_string($reference)&&preg_match('/^[A-Z0-9._-]{1,40}$/D',$reference),'Riferimento partecipante non valido.');
        $out=rows('SELECT b.id,b.active,b.invoice,a.title,a.starts FROM shub_booking b JOIN shub_activity a ON a.id=b.activity
            WHERE b.person_ref=? ORDER BY a.starts DESC,b.id DESC LIMIT 100',[$reference]);
    }
    elseif($a['action']==='gifts')$out=giftCatalog((int)$a['year']);
    elseif($a['action']==='gift_receipt')$out=giftReceipt((int)$a['id']);
    elseif($a['action']==='fees')$out=feesCatalog((int)$a['year']);
    elseif($a['action']==='member_register'){
        $link->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
        $out=memberRegister();
        $link->commit();
    }
    elseif($a['action']==='nature_entry'){
        $link->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
        $id=(int)($a['id']??0);$day=feeDate($a['date']??'');
        $entry=one('SELECT datreg,datdoc FROM gaz_001tesmov WHERE id_tes=?',[$id]);
        checkInput(!one('SELECT entry FROM shub_nature_posting WHERE entry=? OR reversal=?',[$id,$id]),'Scrittura generata per un’altra registrazione: usa il suo collegamento automatico.');
        checkInput($entry && $entry['datreg']>=$day && substr($entry['datreg'],0,4)===substr($day,0,4)
            && in_array($day,[$entry['datdoc'],$entry['datreg']],true),'Scrittura assente o data non coerente con il trasferimento.');
        $lines=journal($id);$accounts=array_column(treasuryAccounts(),'codice');$signed=0;
        foreach($lines as $row){
            checkInput(!in_array($row['codcon'],$accounts) && one('SELECT codice FROM gaz_001clfoco WHERE codice=? AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0',[$row['codcon']]),
                'La scrittura deve essere di competenza, senza pagamenti o partite cliente/fornitore.');
            if($row['darave']==='D')$signed+=feeAmount($row['import']);
        }
        checkInput($signed===feeAmount($a['amount']??''),'Il valore non coincide con la scrittura.');
        $out=['id'=>$id];$link->commit();
    }
    elseif($a['action']==='nature_catalog')$out=['accounts'=>natureAccounts(),'postings'=>rows('SELECT gift,entry,reversal FROM shub_nature_posting')];
    elseif($a['action']==='fee_receipt')$out=feeReceipt((int)$a['id']);
    elseif($a['action']==='original_xml'){ $d=sourceDoc((int)$a['id']);checkInput($d['has_xml'],'Originale XML non disponibile.');$out=['filename'=>one('SELECT fattura_elettronica_original_name AS n FROM gaz_001tesdoc WHERE id_tes=?',[$d['id_tes']])['n'],'xml'=>base64_encode(one('SELECT fattura_elettronica_original_content AS original FROM gaz_001tesdoc WHERE id_tes=?',[$d['id_tes']])['original'])]; }
    elseif($a['action']==='preview_xml')$out=purchaseXml($a);
    elseif($a['action']==='sdi_retry_xml'){
        $link->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
        $out=makeSalesXml($a,true);
        $link->commit();
    }
    elseif($a['action']==='detail')$out=detail((int)$a['id']);
    else{
        $key=$a['key']??'';checkInput(is_string($key)&&preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D',$key),'Identificativo richiesta mancante.');
        $request=$a;unset($request['_fiscal_sales_block']);
        $signature=hash('sha256',json_encode($request));
        if ($postgres) {
            $link->begin_write();
        } else {
            checkInput(one("SELECT GET_LOCK('shub_lab_company_1',10) AS l")['l']==1,'Azienda occupata, riprova.');
            $link->begin_transaction();
        }
        $existing=one('SELECT digest,result FROM shub_requests WHERE token=?',[$key]);
        if($existing){checkInput(hash_equals($existing['digest'],$signature),'Identificativo già usato per una richiesta diversa.');$out=json_decode($existing['result'],true);}
        else{
            $cutoff=one("SELECT MAX(datreg) AS day FROM gaz_001tesmov WHERE caucon='CHI'")['day'];
            $last=$cutoff ? one('SELECT COALESCE(MAX(id_tes),0) AS id FROM gaz_001tesmov')['id'] : 0;
            $out=writeOperation($a,$actor);
            if($cutoff)checkInput(!one('SELECT id_tes FROM gaz_001tesmov WHERE id_tes>? AND datreg<=? LIMIT 1',[$last,$cutoff]),'Periodo contabile chiuso.');
            $link->execute_query('INSERT INTO shub_requests VALUES(?,?,?)',[$key,$signature,json_encode($out)]);}
        $link->commit();
    }
    ob_end_clean();echo json_encode(['ok'=>true,'result'=>$out],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){
    if(isset($link) && ($link instanceof mysqli || $link instanceof LedgerDatabase)) $link->rollback();
    ob_end_clean();fwrite(STDERR,get_class($e).': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL);
    echo json_encode(['ok'=>false,'error'=>$e instanceof DomainException?$e->getMessage():'Operazione contabile non completata.'],JSON_INVALID_UTF8_SUBSTITUTE);exit(1);
}
