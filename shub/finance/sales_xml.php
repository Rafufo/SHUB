<?php
// Generate a local, immutable FPR12 from the posted GAzie voucher.
function makeSalesXml($a, $retry=false) {
    global $admin_aziend,$link;
    $d=detail((int)($a['id']??0));
    checkInput(in_array($d['tipdoc'],['FAI','FNC'],true),'Serve una fattura o nota di credito di vendita contabilizzata.');
    if($d['has_xml']&&!$retry)return ['id'=>(int)$d['id_tes']];
    checkInput(!$retry||$d['has_xml'],'Per il nuovo tentativo serve il file originario.');
    $profile=$a['issuer_profile']??[];
    checkInput(($profile['regime']??'')==='RF01','Il responsabile deve confermare il profilo di emissione ordinario RF01.');
    $seller=$admin_aziend;
    foreach(['indspe','capspe','citspe','prospe'] as $field)$seller[$field]=$profile[$field]??'';
    $seller['country']='IT';
    $buyer=one('SELECT a.* FROM gaz_anagra a JOIN gaz_001clfoco c ON c.id_anagra=a.id WHERE c.codice=?',[$d['clfoco']]);
    checkInput($buyer&&$buyer['country']==='IT','È supportato il cliente italiano privato.');
    $code=strtoupper(trim($a['destination']??''));
    checkInput((bool)preg_match('/^[A-Z0-9]{7}$/D',$code)&&$code!=='XXXXXXX','Indicare il codice destinatario privati di 7 caratteri.');
    $vatId=(string)$seller['pariva'];
    checkInput((bool)preg_match('/^\d{11}$/D',$vatId),'Partita IVA del cedente mancante o non valida.');
    if($retry){
        $progress=$a['progress']??'';
        checkInput(is_string($progress)&&preg_match('/^Z[A-Z0-9]{4}$/D',$progress),'Progressivo del nuovo tentativo non valido.');
    }else{
        $progress=strtoupper(base_convert((string)$d['id_tes'],10,36));
        checkInput(strlen($progress)<=5,'Progressivo locale esaurito.');
        $progress=str_pad($progress,5,'0',STR_PAD_LEFT);
        checkInput(!str_starts_with($progress,'Z'),'Progressivo nativo riservato ai reinvii.');
    }
    $doc=new DOMDocument('1.0','UTF-8');$doc->formatOutput=true;
    $root=$doc->createElementNS('http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2','p:FatturaElettronica');$doc->appendChild($root);$root->setAttribute('versione','FPR12');
    $add=function($parent,$tag,$value=null)use($doc){$n=$doc->createElement($tag);$parent->appendChild($n);if($value!==null)$n->appendChild($doc->createTextNode((string)$value));return $n;};
    $ident=function($parent,$tag,$value)use($add){$i=$add($parent,$tag);$add($i,'IdPaese','IT');$add($i,'IdCodice',$value);};
    $header=$add($root,'FatturaElettronicaHeader');$tx=$add($header,'DatiTrasmissione');
    $ident($tx,'IdTrasmittente',$vatId);$add($tx,'ProgressivoInvio',$progress);$add($tx,'FormatoTrasmissione','FPR12');$add($tx,'CodiceDestinatario',$code);
    if($code==='0000000'&&!empty($buyer['pec_email']))$add($tx,'PECDestinatario',$buyer['pec_email']);
    foreach([['CedentePrestatore',$seller],['CessionarioCommittente',$buyer]] as [$role,$party]){
        $holder=$add($header,$role);$an=$add($holder,'DatiAnagrafici');
        $vat=trim((string)$party['pariva']);$cf=trim((string)$party['codfis']);
        if($vat==='0')$vat='';checkInput($vat!==''||$cf!=='','Identificativi fiscali mancanti: '.$role);
        if($vat!==''){checkInput((bool)preg_match('/^\d{11}$/D',$vat),'Partita IVA non valida: '.$role);$ident($an,'IdFiscaleIVA',$vat);}
        if($cf!=='')$add($an,'CodiceFiscale',$cf);
        $add($add($an,'Anagrafica'),'Denominazione',trim($party['ragso1'].' '.($party['ragso2']??'')));
        if($role==='CedentePrestatore')$add($an,'RegimeFiscale',$profile['regime']);
        $seat=$add($holder,'Sede');
        foreach(['Indirizzo'=>'indspe','CAP'=>'capspe','Comune'=>'citspe','Provincia'=>'prospe','Nazione'=>'country'] as $tag=>$key){
            checkInput(trim($party[$key]??'')!=='','Sede incompleta: '.$role.' / '.$tag);$add($seat,$tag,$party[$key]);
        }
    }
    $fmt=fn($n)=>number_format((float)$n,2,'.','');
    $cents=fn($v)=>(int)round(100*(float)$v);
    $tot=0;$reported=[];
    foreach($d['vat'] as $r){$rate=$fmt($r['periva']);checkInput(!isset($reported[$rate]),'Riepilogo IVA multiplo per aliquota non supportato.');checkInput($r['periva']>0 && $cents($r['impost'])===(int)round($cents($r['imponi'])*(float)$r['periva']/100),'IVA registrata non coerente con imponibile e aliquota.');$reported[$rate]=$cents($r['imponi']);$tot+=$reported[$rate]+$cents($r['impost']);}
    $b=$add($root,'FatturaElettronicaBody');$gen=$add($b,'DatiGenerali');$gd=$add($gen,'DatiGeneraliDocumento');
    $add($gd,'TipoDocumento',$d['tipdoc']==='FAI'?'TD01':'TD04');$add($gd,'Divisa','EUR');$add($gd,'Data',$d['datfat']);$add($gd,'Numero',$d['numfat']);$add($gd,'ImportoTotaleDocumento',$fmt($tot/100));
    if($d['tipdoc']==='FNC'){ $origin=sourceDoc($d['id_parent_doc']);checkInput($origin['tipdoc']==='FAI'&&$origin['clfoco']===$d['clfoco'],'Fattura originaria incoerente.');$related=$add($gen,'DatiFattureCollegate');$add($related,'IdDocumento',$origin['numfat']);$add($related,'Data',$origin['datfat']);}
    $items=$add($b,'DatiBeniServizi');$computed=[];
    foreach($d['lines'] as $i=>$r){
        $rate=$fmt($r['pervat']);$net=$cents((float)$r['quanti']*(float)$r['prelis']);$computed[$rate]=($computed[$rate]??0)+$net;
        $l=$add($items,'DettaglioLinee');foreach(['NumeroLinea'=>$i+1,'Descrizione'=>$r['descri'],'Quantita'=>$fmt($r['quanti']),'PrezzoUnitario'=>$fmt($r['prelis']),'PrezzoTotale'=>$fmt($net/100),'AliquotaIVA'=>$rate] as $k=>$v)$add($l,$k,$v);
    }
    ksort($computed);ksort($reported);checkInput($computed===$reported,'Le righe non coincidono con gli imponibili registrati.');
    foreach($d['vat'] as $r){$l=$add($items,'DatiRiepilogo');foreach(['AliquotaIVA'=>$fmt($r['periva']),'ImponibileImporto'=>$fmt($r['imponi']),'Imposta'=>$fmt($r['impost']),'EsigibilitaIVA'=>'I'] as $k=>$v)$add($l,$k,$v);}
    if($d['tipdoc']==='FAI'){
        $rates=array_values(array_filter($d['schedule'],fn($r)=>$r['kind']==='due'));$sum=0;
        $method=one('SELECT fae_mode FROM gaz_001pagame WHERE codice=?',[$d['pagame']])['fae_mode']??'';
        checkInput((bool)preg_match('/^MP[0-9]{2}$/D',$method),'Condizione di pagamento priva di codice FatturaPA.');
        $pay=$add($b,'DatiPagamento');$add($pay,'CondizioniPagamento',count($rates)>1?'TP01':'TP02');
        foreach($rates as $r){$l=$add($pay,'DettaglioPagamento');$add($l,'ModalitaPagamento',$method);$add($l,'DataScadenzaPagamento',$r['expiry']);$add($l,'ImportoPagamento',$fmt($r['amount']));$sum+=$cents($r['amount']);}
        checkInput($tot===$sum,'Le rate originarie non quadrano con il totale.');
    }
    $old=libxml_use_internal_errors(true);
    try{$valid=$doc->schemaValidate(__DIR__.'/schema/ordinary.xsd');$error=libxml_get_last_error();}finally{libxml_clear_errors();libxml_use_internal_errors($old);}
    checkInput($valid,'XML non conforme allo schema: '.trim($error->message??'controllare le anagrafiche.'));
    $file='IT'.$vatId.'_'.$progress.'.xml';
    if($retry)return ['id'=>(int)$d['id_tes'],'filename'=>$file,'xml'=>base64_encode($doc->saveXML())];
    $link->execute_query('UPDATE gaz_001tesdoc SET fattura_elettronica_original_content=?,fattura_elettronica_original_name=? WHERE id_tes=?',[$doc->saveXML(),$file,$d['id_tes']]);
    return ['id'=>(int)$d['id_tes']];
}
