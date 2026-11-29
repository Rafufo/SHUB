<?php
// Restricted domestic purchase profile. Read original bytes twice (preview/commit).
function purchaseXml($a) {
    global $admin_aziend;
    $raw=base64_decode($a['xml']??'',true);
    checkInput(is_string($raw)&&strlen($raw)>0&&strlen($raw)<=524288,'Seleziona un XML non firmato fino a 512 KiB.');
    $dom=new DOMDocument();$old=libxml_use_internal_errors(true);
    try {$ok=$dom->loadXML($raw,LIBXML_NONET);} finally {libxml_clear_errors();libxml_use_internal_errors($old);}
    checkInput($ok&&!$dom->doctype,'XML non leggibile o contenente DTD.');
    $root=$dom->documentElement;
    checkInput($root->localName==='FatturaElettronica'&&$root->namespaceURI==='http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2'&&$root->getAttribute('versione')==='FPR12','Sono supportate fatture ordinarie FPR12 in XML.');
    $x=new DOMXPath($dom);
    checkInput(!$dom->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#','Signature')->length,'Firma XML presente: questo percorso accetta solo XML non firmati.');
    $nodes=fn($p,$n)=>$x->query($p,$n);
    $val=function($p,$n,$optional=false)use($nodes){$l=$nodes($p,$n);if($optional&&$l->length===0)return '';checkInput($l->length===1,'Campo XML mancante o ripetuto: '.$p);return trim($l[0]->textContent);};
    $body=$nodes('FatturaElettronicaBody',$root);checkInput($body->length===1,'Importa un documento alla volta; lotti non supportati.');$b=$body[0];
    $header=$nodes('FatturaElettronicaHeader',$root);checkInput($header->length===1,'Intestazione XML mancante.');$h=$header[0];
    $buyer='CessionarioCommittente/DatiAnagrafici/';
    checkInput($val($buyer.'IdFiscaleIVA/IdPaese',$h)==='IT'&&$val($buyer.'IdFiscaleIVA/IdCodice',$h)===(string)$admin_aziend['pariva'],'La partita IVA del destinatario non coincide con quella dell’ente.');
    $cf=$val($buyer.'CodiceFiscale',$h,true);checkInput(!$cf||!$admin_aziend['codfis']||strcasecmp($cf,$admin_aziend['codfis'])===0,'Codice fiscale destinatario discordante.');
    $s='CedentePrestatore/DatiAnagrafici/';$addr='CedentePrestatore/Sede/';
    checkInput($val($s.'IdFiscaleIVA/IdPaese',$h)==='IT'&&$val($addr.'Nazione',$h)==='IT','È supportato il fornitore italiano.');
    $vat=$val($s.'IdFiscaleIVA/IdCodice',$h);checkInput(preg_match('/^\d{11}$/D',$vat),'Partita IVA fornitore non valida.');
    $name=$val($s.'Anagrafica/Denominazione',$h,true)?:trim($val($s.'Anagrafica/Nome',$h).' '.$val($s.'Anagrafica/Cognome',$h));
    $supplier=['name'=>$name,'vat_number'=>$vat,'tax'=>$val($s.'CodiceFiscale',$h,true)?:$vat,'city'=>$val($addr.'Comune',$h),'zip'=>$val($addr.'CAP',$h),'province'=>$val($addr.'Provincia',$h),'address'=>trim($val($addr.'Indirizzo',$h).' '.$val($addr.'NumeroCivico',$h,true))];
    $g='DatiGenerali/DatiGeneraliDocumento/';
    checkInput($val($g.'TipoDocumento',$b)==='TD01'&&$val($g.'Divisa',$b)==='EUR','Questo percorso importa solo TD01 in euro.');
    checkInput(!$nodes('.//DatiRitenuta|.//DatiBollo|.//DatiCassaPrevidenziale|.//ScontoMaggiorazione|.//Arrotondamento|.//Natura|.//Ritenuta|.//SpeseAccessorie|.//TipoCessionePrestazione',$b)->length,'Il documento contiene componenti fiscali non supportate: nessuna registrazione.');
    $number=$val($g.'Numero',$b);$date=$val($g.'Data',$b);
    $day=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    checkInput(strlen($number)>0&&strlen($number)<=20&&$day&&$day->format('Y-m-d')===$date,'Numero o data documento non validi.');
    $decimal=function($v,$digits=2){checkInput(preg_match('/^\d{1,8}(?:\.\d{1,8})?$/D',$v),'Valore numerico XML non valido.');if(str_contains($v,'.'))$v=rtrim(rtrim($v,'0'),'.');checkInput(!str_contains($v,'.')||strlen(explode('.',$v)[1])<=$digits,'Precisione non gestita per questa fattura.');return $v;};
    $cents=fn($v)=>(int)round((float)$decimal($v)*100);
    $lines=[];$bases=[];$summary=[];$total=0;
    foreach($nodes('DatiBeniServizi/DettaglioLinee',$b) as $line){
        $qty=$val('Quantita',$line,true);$q=$decimal($qty===''?'1':$qty);$price=$decimal($val('PrezzoUnitario',$line));$rate=$decimal($val('AliquotaIVA',$line));
        $net=$cents($val('PrezzoTotale',$line));checkInput($net>0&&$net===(int)round((float)$q*(float)$price*100),'Totale della riga XML incoerente.');
        $code=one("SELECT codice FROM gaz_001aliiva WHERE aliquo=? AND tipiva='I' ORDER BY codice LIMIT 1",[$rate]);checkInput($code&&$rate>0,'Aliquota IVA non associata a un codice imponibile.');
        $bases[$rate]=($bases[$rate]??0)+$net;$lines[]=['description'=>$val('Descrizione',$line),'quantity'=>$q,'price'=>$price,'vat'=>$code['codice'],'rate'=>$rate];
    }
    checkInput(count($lines)>0&&count($lines)<=100,'Numero di righe non supportato.');
    foreach($nodes('DatiBeniServizi/DatiRiepilogo',$b) as $r){
        checkInput(in_array($val('EsigibilitaIVA',$r,true),['','I'],true),'Esigibilità IVA non ordinaria.');
        $rate=$decimal($val('AliquotaIVA',$r));$net=$cents($val('ImponibileImporto',$r));$tax=$cents($val('Imposta',$r));
        checkInput(!isset($summary[$rate])&&($bases[$rate]??-1)===$net&&$tax===(int)round($net*(float)$rate/100),'Il riepilogo IVA non coincide con le righe.');
        $summary[$rate]=[$net,$tax];$total+=$net+$tax;
    }
    checkInput(count($summary)===count($bases),'Riepilogo IVA incompleto.');
    $declared=$val($g.'ImportoTotaleDocumento',$b,true);checkInput($declared===''||$cents($declared)===$total,'Totale documento discordante.');
    $payments=[];$sum=0;
    foreach($nodes('DatiPagamento/DettaglioPagamento',$b) as $r){
        $due=$val('DataScadenzaPagamento',$r);$day=DateTimeImmutable::createFromFormat('!Y-m-d',$due);
        checkInput($day&&$day->format('Y-m-d')===$due,'Data scadenza non valida.');
        $amount=$cents($val('ImportoPagamento',$r));checkInput($amount>0,'Rata non positiva.');
        $method=$val('ModalitaPagamento',$r);$terms=$val('../CondizioniPagamento',$r);
        checkInput($method==='MP05'&&in_array($terms,['TP01','TP02'],true),'Sono supportati bonifici a saldo o a rate.');
        $payments[]=['method'=>$method,'terms'=>$terms,'date'=>$due,'amount'=>number_format($amount/100,2,'.','')];$sum+=$amount;
    }
    checkInput($payments&&count($payments)<=100&&$sum===$total,'Scadenze assenti o diverse dal totale: nessuna registrazione.');
    return compact('number','date','supplier','lines','summary','payments')+['total'=>number_format($total/100,2,'.',''),'sha256'=>hash('sha256',$raw)];
}

function importPurchaseXml($a,$actor){
    global $link;
    $p=purchaseXml($a);$choices=$a['accounts']??[];
    checkInput(is_array($choices)&&count($choices)===count($p['lines']),'Verificare il conto di costo per ogni riga.');
    foreach($p['lines'] as $i=>&$line)$line['account']=$choices[$i];unset($line);
    $found=writeOperation(['action'=>'partner','side'=>'purchase']+$p['supplier'],$actor);
    $result=writeOperation(['action'=>'issue','side'=>'purchase','partner'=>$found['partner'],'term'=>18,'lines'=>$p['lines'],'number'=>$p['number'],'date'=>$a['registration_date']??$p['date'],'document_date'=>$p['date']],$actor,$p['payments']);
    $d=detail($result['id']);$actual=[];
    foreach($d['vat'] as $v)$actual[(string)(float)$v['periva']]=[(int)round(100*$v['imponi']),(int)round(100*$v['impost'])];
    ksort($actual);ksort($p['summary']);checkInput($actual===$p['summary'],'Gli importi calcolati in contabilità non coincidono con l’XML.');
    $expected=array_map(fn($r)=>$r['date'].':'.$r['amount'],$p['payments']);
    $booked=array_map(fn($r)=>$r['expiry'].':'.$r['amount'],$d['schedule']);
    sort($expected);sort($booked);
    checkInput($expected===$booked,'Le scadenze calcolate in contabilità non coincidono con l’XML.');
    $link->execute_query('UPDATE gaz_001tesdoc SET fattura_elettronica_original_content=?,fattura_elettronica_original_name=? WHERE id_tes=?',[base64_decode($a['xml'],true),'fattura-'.$p['sha256'].'.xml',$result['id']]);
    return $result;
}
