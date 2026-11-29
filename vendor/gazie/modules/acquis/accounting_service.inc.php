<?php
/*
  --------------------------------------------------------------------------
  GAzie - Gestione Azienda
  Copyright (C) 2004-present - Antonio De Vincentiis Montesilvano (PE)
  (https://www.devincentiis.it)
  <https://gazie.sourceforge.net>
  --------------------------------------------------------------------------
  Questo programma e` free software;   e` lecito redistribuirlo  e/o
  modificarlo secondo i  termini della Licenza Pubblica Generica GNU
  come e` pubblicata dalla Free Software Foundation; o la versione 2
  della licenza o (a propria scelta) una versione successiva.

  Questo programma  e` distribuito nella speranza  che sia utile, ma
  SENZA   ALCUNA GARANZIA; senza  neppure  la  garanzia implicita di
  NEGOZIABILITA` o di  APPLICABILITA` PER UN  PARTICOLARE SCOPO.  Si
  veda la Licenza Pubblica Generica GNU per avere maggiori dettagli.

  Ognuno dovrebbe avere   ricevuto una copia  della Licenza Pubblica
  Generica GNU insieme a   questo programma; in caso  contrario,  si
  scriva   alla   Free  Software Foundation, 51 Franklin Street,
  Fifth Floor Boston, MA 02110-1335 USA Stati Uniti.
  --------------------------------------------------------------------------
 */
function getDocumentsAccounts($type = '___', $vat_section = 1, $date = false, $protoc = 999999999, $singleDocument = null, $selectedOpenItem = null) {
  global $gTables, $admin_aziend;
  $calc = new Compute;
  $type = substr($type, 0, 2);
  if ($date) {
    $p = ' AND protoc <= ' . $protoc . ' AND YEAR(datreg) = ' . substr($date, 0, 4);
    $d = ' AND datreg <= ' . $date;
  } else {
    $d = '';
    $p = '';
  }
  $from = $gTables['tesdoc'] . ' AS tesdoc
	LEFT JOIN ' . $gTables['pagame'] . ' AS pay ON tesdoc.pagame=pay.codice
	LEFT JOIN ' . $gTables['clfoco'] . ' AS supplier ON tesdoc.clfoco=supplier.codice
	LEFT JOIN ' . $gTables['anagra'] . ' AS anagraf ON supplier.id_anagra=anagraf.id
	LEFT JOIN ' . $gTables['country'] . ' AS country ON anagraf.country=country.iso';
  $where = "id_con = 0 AND seziva = $vat_section AND tipdoc LIKE '$type" . "_' $d $p";
  if ($singleDocument !== null) { $where .= ' AND tesdoc.id_tes=' . (int)$singleDocument; }
    $orderby = "datreg ASC, protoc ASC";
  $result = gaz_dbi_dyn_query('tesdoc.*,
                      pay.tippag,pay.numrat,pay.pagaut,pay.tipdec,pay.giodec,pay.tiprat,pay.mesesc,pay.giosuc,pay.id_bank,
                      supplier.codice, supplier.speban AS addebitospese, supplier.operation_type,
					CONCAT(anagraf.ragso1,\' \',anagraf.ragso2) AS ragsoc,CONCAT(anagraf.citspe,\' (\',anagraf.prospe,\')\') AS citta, anagraf.country, anagraf.fiscal_reg,
					country.istat_area', $from, $where, $orderby);
  $doc = [];
	$docrows=[];
  $ctrlp = 0;
  $carry = 0;
  $ivasplitpay = 0;
  $somma_spese = 0;
  $totimpdoc = 0;
  $rit = 0;
	$classv='default';
  while ($tes = gaz_dbi_fetch_array($result)) {
    if ($tes['protoc'] <> $ctrlp) { // la prima testata della fattura
      // azzero l'accumulatore dei righi
      $docrows=[];
      $title='Modifica';
      $accpaymov=[];
      $accpaymov['no']='Partita riferita a questa Nota Credito';
      switch ($tes['tipdoc']) {
        case "AFA":
        $bol=$admin_aziend['taxstamp_account'];
        $classv='success';
        break;
        case "AFT":
        $bol=$admin_aziend['taxstamp_account'];
        $classv='success disabled';
        $title='Puoi editare solo i DdT relativi';
        break;
        case "AFC":
        $bol=$admin_aziend['taxstamp_account'];
        $classv='danger';
        // per le note credito è necessario l'intervento dell'utente per scegliere quale partita(fattura) verrà chiusa da essa quindi riprendo tutte le eventuali partite ancora aperte/scadute del fornitore
        if ($singleDocument !== null && $selectedOpenItem !== null) {
            $accpaymov[$selectedOpenItem] = 'Partita del documento originario';
        } else {
$paymov = new Schedule();
        $paymov->getPartnerStatus($tes['clfoco']);
        foreach($paymov->PartnerStatus as $k0=>$v0){
          $vpm=0;
          $totf=0;
          foreach($v0 as $k1=>$v1){
            $totf+=$v1['op_val'];
            // accumulo solo se è aperta 0 o scaduta 3
            if($v1['status']==0||$v1['status']==3){$vpm+=($v1['op_val']-$v1['cl_val']);}
          }
          if($vpm>0){$accpaymov[$k0]=$v1['descri'].' € '.gaz_format_number($vpm).' residuo='.gaz_format_number($vpm);}
        }
        }
        break;
        case "AFD":
        $bol=$admin_aziend['taxstamp_account'];
        $classv='info';
        break;
        default:
        $bol=$admin_aziend['boleff'];
        $classv='default';
        break;
      }
    if ($ctrlp > 0 && ($doc[$ctrlp]['tes']['stamp'] >= 0.01 || $doc[$ctrlp]['tes']['taxstamp'] >= 0.01 )) { // non è il primo ciclo faccio il calcolo dei bolli del pagamento e lo aggiungo ai castelletti
      $calc->payment_taxstamp($calc->total_imp + $calc->total_vat + $carry - $rit - $ivasplitpay + $taxstamp, $doc[$ctrlp]['tes']['stamp'], $doc[$ctrlp]['tes']['round_stamp'] * $doc[$ctrlp]['tes']['numrat']);
      $calc->add_value_to_VAT_castle($doc[$ctrlp]['vat'], $taxstamp + $calc->pay_taxstamp, $admin_aziend['taxstamp_vat']);
      $doc[$ctrlp]['vat'] = $calc->castle;
      // aggiungo il castelleto conti
      if (!isset($doc[$ctrlp]['acc'][$bol])) {
          $doc[$ctrlp]['acc'][$bol]['import'] = 0;
      }
      $doc[$ctrlp]['acc'][$bol]['import'] += $taxstamp + $calc->pay_taxstamp;
    }
    $carry = 0;
    $ivasplitpay = 0;
    $cast_vat = [];
    $cast_acc = [];
    $totroundcastle = 0;
    $roundcastle = [];
    $somma_spese = 0;
    $totimpdoc = 0;
    $totimp_decalc = 0.00;
    $n_vat_decalc = 0;
    $spese_incasso = $tes['numrat'] * $tes['speban'];
    $taxstamp = 0;
    $rit = 0;
    } else {
      $spese_incasso = 0;
    }
    // aggiungo il bollo sugli esenti/esclusi se nel DdT c'è ma non è ancora stato mai aggiunto
    if ($tes['taxstamp'] >= 0.01 && $taxstamp < 0.01) {
      $taxstamp = $tes['taxstamp'];
    }
    if ($tes['virtual_taxstamp'] == 0 || $tes['virtual_taxstamp'] == 3) { //  se è a carico dell'emittente non lo aggiungo al castelletto IVA
      $taxstamp = 0.00;
    }
    if ($tes['traspo'] >= 0.01) {
      if (!isset($cast_acc[$admin_aziend['imptra']]['import'])) {
          $cast_acc[$admin_aziend['imptra']]['import'] = $tes['traspo'];
      } else {
          $cast_acc[$admin_aziend['imptra']]['import'] += $tes['traspo'];
      }
    }
    if ($spese_incasso >= 0.01) {
      if (!isset($cast_acc[$admin_aziend['impspe']]['import'])) {
          $cast_acc[$admin_aziend['impspe']]['import'] = $spese_incasso;
      } else {
          $cast_acc[$admin_aziend['impspe']]['import'] += $spese_incasso;
      }
    }
    if ($tes['spevar'] >= 0.01) {
      if (!isset($cast_acc[$admin_aziend['impvar']]['import'])) {
          $cast_acc[$admin_aziend['impvar']]['import'] = $tes['spevar'];
      } else {
          $cast_acc[$admin_aziend['impvar']]['import'] += $tes['spevar'];
      }
    }
    //recupero i dati righi per creare il castelletto
    $from = $gTables['rigdoc'] . ' AS rigdoc
                LEFT JOIN ' . $gTables['aliiva'] . ' AS aliiva
                ON rigdoc.codvat=aliiva.codice';
    $rs_rig = gaz_dbi_dyn_query('rigdoc.*,aliiva.tipiva AS tipiva', $from, "rigdoc.id_tes = " . $tes['id_tes'], "rigdoc.id_tes DESC");
    while ($r = gaz_dbi_fetch_array($rs_rig)) {
      if ($r['tiprig'] <= 1  || $r['tiprig'] == 4 || $r['tiprig'] == 90) { // se del tipo normale, forfait, cassa previdenziale, vendita cespite
        //calcolo importo rigo
        $importo = CalcolaImportoRigo($r['quanti'], $r['prelis'], array($r['sconto'], $tes['sconto']));
        if ($r['tiprig']==1||$r['tiprig']== 90) { // se di tipo forfait e vendita cespite
            $importo = CalcolaImportoRigo(1, $r['prelis'], $tes['sconto']);
        } elseif($r['tiprig']==4){ // cassa previdenziale sul database  trovo la percentuale sulla colonna provvigione
            $importo = round($r['prelis']*$r['provvigione']/100,2);
        }
        //creo il castelletto IVA
        if (!isset($cast_vat[$r['codvat']]['impcast'])) {
          $cast_vat[$r['codvat']]['impcast'] = 0;
          $cast_vat[$r['codvat']]['ivacast'] = 0;
          $cast_vat[$r['codvat']]['periva'] = $r['pervat'];
          $cast_vat[$r['codvat']]['tipiva'] = $r['tipiva'];
          $cast_vat[$r['codvat']]['impneg'] = 0;
          $cast_vat[$r['codvat']]['ivaneg'] = 0;
          $cast_vat[$r['codvat']]['roundcastle'] = 0;
        }
        if (FALSE && $importo<0.00) {
          $cast_vat[$r['codvat']]['impneg'] += $importo;
          $cast_vat[$r['codvat']]['ivaneg'] += round(($importo * $r['pervat']) / 100, 2);
        } else {
          $cast_vat[$r['codvat']]['impcast'] += $importo;
          $cast_vat[$r['codvat']]['ivacast'] += round(($importo * $r['pervat']) / 100, 2);
        }
        $totimpdoc += $importo;
        //creo il castelletto conti
        if (!isset($cast_acc[$r['codric']]['import'])) {
            $cast_acc[$r['codric']]['import'] = 0;
            $cast_acc[$r['codric']]['accneg'] = 0;
        }
        if (FALSE && $importo<0.00) {
            $cast_acc[$r['codric']]['accneg'] += $importo;
        } else {
          $cast_acc[$r['codric']]['import'] += $importo;
        }
        if ($r['status'] == 'ASS10') { // se è un rigo di incremento vendita cespite lo indico sull'array dei conti, ASS10 in status l'ho indicato con acquire_invoice quando ho chiesto di incrementare il valore del bene
          $cast_acc[$r['codric']]['type_mov'] = 10;
        }
        $rit += round($importo * $r['ritenuta'] / 100, 2);
        // aggiungo all'accumulatore l'eventuale iva non esigibile (split payment)
        if ($r['tipiva'] == 'T') {
            $ivasplitpay += round(($importo * $r['pervat']) / 100, 2);
        }
      } elseif ($r['tiprig'] == 3) {
        $carry += $r['prelis'];
      } elseif ($r['tiprig'] == 91) {
        $roundcastle[$r['codvat']] = $r['prelis'];
        $totroundcastle += $r['prelis'];
      }
   		$docrows[]=$r; // i righi mi serviranno per creare una autofattura "clone" ma con IVA valorizzata
    }
    // la presenza di scadenze provenienti dall'XML mi crea l'array che valorizzerà paymov
    $rspm = gaz_dbi_dyn_query('*', $gTables['expdoc'], " id_tes = " . $tes['id_tes']);
    $dtfa = new DateTime($tes['datfat']);
    while ($r = gaz_dbi_fetch_array($rspm)) {
      $doc[$tes['protoc']]['pay'][] = $r;
      $dtex = new DateTime($r['DataScadenzaPagamento']);
      if ($r['ModalitaPagamento'] == 'MP01' && $dtex <= $dtfa ) { // se ho una ModalitaPagamento contanti (MP01) e la scadenza coincide con la data della fattura non apro la partita e faccio la chiusura automatica per cassa
        $contanti = gaz_dbi_get_row($gTables['pagame'], 'fae_mode', 'MP01','AND pagaut > 100000000');
        $tes['pagaut']=($contanti)?$contanti['pagaut']:0;
      }
    }
    $doc[$tes['protoc']]['docrows'] = $docrows;
    $doc[$tes['protoc']]['accpaymov'] = $accpaymov;
    $doc[$tes['protoc']]['title'] = $title;
    $doc[$tes['protoc']]['classv'] = $classv;
    $doc[$tes['protoc']]['tes'] = $tes;
    $doc[$tes['protoc']]['acc'] = $cast_acc;
    $doc[$tes['protoc']]['totroundcastle'] = $totroundcastle;
    $doc[$tes['protoc']]['car'] = $carry;
    $doc[$tes['protoc']]['isp'] = $ivasplitpay;
    $doc[$tes['protoc']]['rit'] = $rit;
    $somma_spese += $tes['traspo'] + $spese_incasso + $tes['spevar'];
    $calc->add_value_to_VAT_castle($cast_vat, $somma_spese, $tes['expense_vat']);
    if (count($roundcastle)>=1){ // ci sono stati dei tiprig = 91 per arrotondamenti IVA su castelletto
      $calc->round_VAT_castle($calc->castle,$roundcastle);
    }
    if (count($calc->castle)==0){
        $vat = gaz_dbi_get_row($gTables['aliiva'], 'codice', $admin_aziend['preeminent_vat']);
        $vat['periva']=$vat['aliquo'];
        $vat['impcast']=0;
        $vat['imponi']=0;
        $vat['impneg']=0;
        $vat['ivacast']=0;
        $doc[$tes['protoc']]['vat']=array($vat['codice']=>$vat);
    } else {
        $doc[$tes['protoc']]['vat'] = $calc->castle;
    }
    $ctrlp = $tes['protoc'];
  }

  if ((!empty($doc[$ctrlp]) && $doc[$ctrlp]['tes']['stamp']>=0.01) || (!empty($taxstamp) && $taxstamp>=0.01)) { // a chiusura dei cicli faccio il calcolo dei bolli del pagamento e lo aggiungo ai castelletti
      $calc->payment_taxstamp($calc->total_imp + $calc->total_vat + $carry - $rit - $ivasplitpay + $taxstamp, $doc[$ctrlp]['tes']['stamp'], $doc[$ctrlp]['tes']['round_stamp'] * $doc[$ctrlp]['tes']['numrat']);
      // aggiungo al castelletto IVA
      $calc->add_value_to_VAT_castle($doc[$ctrlp]['vat'], $taxstamp + $calc->pay_taxstamp, $admin_aziend['taxstamp_vat']);
      $doc[$ctrlp]['vat'] = $calc->castle;
      // aggiungo il castelletto conti
      if (!isset($doc[$ctrlp]['acc'][$bol])) {
          $doc[$ctrlp]['acc'][$bol]['import'] = 0;
      }
      $doc[$ctrlp]['acc'][$bol]['import'] += $taxstamp + $calc->pay_taxstamp;
  }
  return $doc;
}

function computeTot($data) {
  $tax = 0;
  $vat = 0;
  foreach ($data as $k => $v) {
    if (!empty($vv['impneg'])) {
      $tax += $v['impcast']+$v['impneg'];
      $vat += round(($v['impcast']+$v['impneg']) * $v['periva']) / 100;
    } else {
      $tax += $v['impcast'];
      $vat += $v['ivacast'];
    }
  }
  $tot = $vat + $tax;
  return array('taxable' => $tax, 'vat' => $vat, 'tot' => $tot);
}


function gazPostSelectedDocuments($rs, $form, $script_transl) {
    global $gTables, $admin_aziend, $gazTimeFormatter, $link;
        foreach ($rs as $k => $v) {
          switch ($v['tes']['tipdoc']) {
            case "FAD":case "FAI":case "FAP":case "FND":case "FAA":case "FAF":
              $reg = 2;
              $op = 1;
              $da_c = 'A';
              $da_p = 'D';
              $kac = $admin_aziend['ivaven'];
              $krit = $admin_aziend['c_ritenute'];
            break;
            case "FNC":$reg = 2;
              $op = 2;
              $da_c = 'D';
              $da_p = 'A';
              $kac = $admin_aziend['ivaven'];
              $krit = $admin_aziend['c_ritenute'];
            break;
            case "VCO":$reg = 4;
              $op = 1;
              $da_c = 'A';
              $da_p = 'D';
              $kac = $admin_aziend['ivacor'];
              $krit = $admin_aziend['c_ritenute'];
            break;
            case "VRI":$reg = 4;
              $op = 1;
              $da_c = 'A';
              $da_p = 'D';
              $kac = $admin_aziend['ivacor'];
              $krit = $admin_aziend['c_ritenute'];
            break;
            case "AFA":case "AFT":$reg = 6;
              $op = 1;
              $da_c = 'D';
              $da_p = 'A';
              $kac = $admin_aziend['ivaacq'];
              $krit = $admin_aziend['c_ritenute_autonomi'];
            break;
              case 'AFC':$reg = 6;
                $op = 2;
                $da_c = 'A';
                $da_p = 'D';
                $kac = $admin_aziend['ivaacq'];
                $krit = $admin_aziend['c_ritenute_autonomi'];
              break;
              case 'AFD':$reg = 6;
                $op = 1;
                $da_c = 'D';
                $da_p = 'A';
                $kac = $admin_aziend['ivaacq'];
                $krit = $admin_aziend['c_ritenute_autonomi'];
              break;
              default:$reg = 0;
                $op = 0;
              break;
          }
          $tot = computeTot($v['vat']);
          // fine calcolo totali
          // inserisco la testata
          $newValue = array('caucon' => $v['tes']['tipdoc'],
              'descri' => $script_transl['doc_type_value'][$v['tes']['tipdoc']].' n.'.$v['tes']['numfat'],
              'id_doc' => $v['tes']['id_tes'],
              'datreg' => $v['tes']['datreg'],
              'seziva' => $v['tes']['seziva'],
              'protoc' => $v['tes']['protoc'],
              'numdoc' => $v['tes']['numfat'],
              'datdoc' => $v['tes']['datfat'],
              'clfoco' => $v['tes']['clfoco'],
              'regiva' => $reg,
              'operat' => $op
          );
          // controllo le date per inserire la giusta competenza di liquidazione
          $dr = new DateTime($v['tes']['datreg']);
          $df = new DateTime($v['tes']['datfat']);
          $diff = $df->diff($dr);
          if (($dr->format('Y')-$df->format('Y'))>0){ //  ATTENZIONE !!! Non sono sicuro se fa bene: è saltato l'anno	può essere liquidato in dichiarazione IVA ovvero nella liquidazione	del mese di ricevimento
            $newValue['datliq']=$v['tes']['datreg'];
          } elseif (($dr->format('m')-$df->format('m'))==1&&$diff->format('d')<=15){ // è saltato il mese e siamo nei primi quindici giorni
            $df->modify('last day of this month');
            $newValue['datliq']=$df->format('Y-m-d');
          } else {
            $newValue['datliq']=$v['tes']['datreg'];
          }
          $datliq=$newValue['datliq'];
          $tes_id =tesmovInsert($newValue);
          //inserisco i righi iva nel db
          $acc_reverse_charge=[];
          $imp_reverse_charge=0.00;
          $iva_reverse_charge=0.00;
          foreach ($v['vat'] as $k => $vv) {
            $vat = gaz_dbi_get_row($gTables['aliiva'], 'codice', $vv['codiva']);
            //aggiungo i valori mancanti all'array
            $vv['operation_type'] = $vat['operation_type'];
            $vv['descri_vat'] = $vat['descri'];
            $vv['id_tes'] = $tes_id;
            $vv['impost'] = round($vv['ivacast'],2);
            $iva_id = rigmoiInsert($vv);
            if (substr($vv['fae_natura'],0,2)=='N6' || $v['tes']['fiscal_reg'] == 'RF34' ) { // accumulo su matrice le aliquote che produrranno reverse charge usando come chiave l'id_rig del rigmoi appena inserito
              $vv['tesmov_id'] = $tes_id;
              $acc_reverse_charge[$iva_id] = $vv;
              $imp_reverse_charge += $vv['imponi'];
              $iva_reverse_charge += $vv['impost'];
            }
            if (!empty($vv['impneg']) && $vv['impneg']<0.00) {	// se ho un valore negativo sulla stessa aliquota creo uno storno
              $vv['impost'] = round($vv['impneg'] * $vv['periva']) / 100;
              $vv['imponi'] = $vv['impneg'];
              $iva_id = rigmoiInsert($vv);
              if (substr($vv['fae_natura'],0,3)=='N6.' || $v['tes']['fiscal_reg'] == 'RF34') {
                  $vv['tesmov_id'] = $tes_id;
                  $acc_reverse_charge[$iva_id] = $vv;
                  $imp_reverse_charge -= $vv['imponi'];
                  $iva_reverse_charge -= $vv['impost'];
              }
            }
          }
          $tot_reverse_charge = $imp_reverse_charge + $iva_reverse_charge;
          // calcolo le rate
          $rate = CalcolaScadenze($tot['tot'] - $v['rit'] - $iva_reverse_charge, substr($v['tes']['datfat'], 8, 2), substr($v['tes']['datfat'], 5, 2), substr($v['tes']['datfat'], 0, 4), $v['tes']['tipdec'], $v['tes']['giodec'], $v['tes']['numrat'], $v['tes']['tiprat'], $v['tes']['mesesc'], $v['tes']['giosuc']);
          // rateizzo anche l'iva split payment
          $rateisp = CalcolaScadenze($v['isp'], substr($v['tes']['datfat'], 8, 2), substr($v['tes']['datfat'], 5, 2), substr($v['tes']['datfat'], 0, 4), $v['tes']['tipdec'], $v['tes']['giodec'], $v['tes']['numrat'], $v['tes']['tiprat'], $v['tes']['mesesc'], $v['tes']['giosuc']);
          if ($tot['tot']>=0.01){
            $paymov_id =rigmocInsert(array('id_tes'=>$tes_id,'darave'=>$da_p,'codcon' =>$v['tes']['clfoco'],'import' =>($tot['tot'] - $v['rit'])));
          } elseif ($tot['tot']<=-0.01) {
            $paymov_id =rigmocInsert(array('id_tes'=>$tes_id,'darave'=>$da_c,'codcon' =>$v['tes']['clfoco'],'import' =>(-$tot['tot'] + $v['rit'])));
          }
          foreach ($v['acc'] as $acc_k => $acc_v) {
              if ($acc_v['import'] != 0) {
                if (isset($acc_v['type_mov'])) { // qui eseguo le registrazioni relative all'acquisto per incremento del valore del cespite inserendo anche i righi sulla tabella gaz_001azzets type_mov = 10
                  $asset = gaz_dbi_get_row($gTables['assets'], 'acc_fixed_assets', $acc_k, "AND type_mov = 1"); // riprendo l'asset
                  if ($asset) {
                    unset($asset['id']);
                    $asset['id_movcon'] = $tes_id;
                    $asset['type_mov'] = 10;
                    $asset['descri'] = 'FATTURA DI ACQUISTO '. $v['tes']['numfat'] . ' del ' . gaz_format_date($v['tes']['datfat']);
                    $asset['quantity'] = 1;
                    $asset['unimis'] = ''; // non lo conosco
                    $asset['pagame'] = $v['tes']['pagame'];
                    $asset['a_value'] = $acc_v['import'];
                    gaz_dbi_table_insert('assets', $asset);
                    // faccio l'update del riferimento sui righi IVA già inseriti indicando che riguarda l'incremento di valore di un bene ammortizzabile
                    gaz_dbi_put_row($gTables['rigmoi'], 'id_tes', $tes_id, 'operation_type', 'BENAMM');
                  }
                }
                $dacost=$da_c;
                if($acc_v['import']<0.00) {
                    $dacost = ($da_c=='A')?'D':'A';
                    $acc_v['import']=abs($acc_v['import']);
                }
                rigmocInsert(array('id_tes' => $tes_id, 'darave' => $dacost, 'codcon' => $acc_k, 'import' => $acc_v['import']));
                if ($acc_v['accneg']<0.00){ // ho dei righi negativi riferiti allo stesso conto
                  rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $acc_k, 'import' => -$acc_v['accneg']));
                }
              }
          }
            if ($tot['vat']>=0.01) {
              rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_c, 'codcon' => $kac, 'import' => $tot['vat']));
            } elseif ($tot['vat']<=-0.01) {
              rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $kac, 'import' => -$tot['vat']));
            }
            if ($v['rit'] > 0) {  // se ho una ritenuta d'acconto
                rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $krit, 'import' => $v['rit']));
            }
            if ($v['tes']['pagaut'] > 100000000 ) {  // se il pagamento prevede l'incasso automatico o sul tracciato XML avevo ModalitaPagamento=MP01
                rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_c, 'codcon' => $v['tes']['clfoco'], 'import' => ($tot['tot'] - $v['rit'] - $iva_reverse_charge)));
                rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $v['tes']['pagaut'], 'import' => ($tot['tot'] - $v['rit'] - $iva_reverse_charge)));
            } else { // altrimenti inserisco le partite aperte
              if (isset($v['pay'])&&count($v['pay'])>0){ // se ho i dati provenienti dal XML li uso
                foreach ($v['pay'] as $v_pay) {
                    // preparo l'array da inserire sui movimenti delle partite aperte
                    $paymov_value = array('id_tesdoc_ref' => substr($v['tes']['datreg'], 0, 4) . $reg . $v['tes']['seziva'] . str_pad($v['tes']['protoc'], 9, 0, STR_PAD_LEFT),
                        'id_rigmoc_doc' => $paymov_id,
                        'amount' => round($v_pay['ImportoPagamento'],2),
                        'expiry' => $v_pay['DataScadenzaPagamento']);
                    if ($op == 2) { // le note credito sono assimilabili ad un pagamento, ovvero ad una chiusura di partita pertanto modifico l'array prima di passarlo
                        unset($paymov_value['id_rigmoc_doc']);
                        $paymov_value['id_rigmoc_pay'] = $paymov_id;
					if (count($v['accpaymov'])>1 && isset($form["accpaymov_".$v['tes']['protoc']]) && $form["accpaymov_".$v['tes']['protoc']]!='no') { $paymov_value['id_tesdoc_ref'] = $form["accpaymov_".$v['tes']['protoc']];}
                    }
                    paymovInsert($paymov_value);
                }
              } else { // ... altrimenti uso le scadenze del metodo di pagamento del fornitore
                foreach ($rate['import'] as $k_rate => $v_rate) {
                    // preparo l'array da inserire sui movimenti delle partite aperte
                    $paymov_value = array('id_tesdoc_ref' => substr($v['tes']['datreg'], 0, 4) . $reg . $v['tes']['seziva'] . str_pad($v['tes']['protoc'], 9, 0, STR_PAD_LEFT),
                        'id_rigmoc_doc' => $paymov_id,
                        'amount' => $v_rate,
                        'expiry' => $rate['anno'][$k_rate] . '-' . $rate['mese'][$k_rate] . '-' . $rate['giorno'][$k_rate]);
                    if ($op == 2) { // le note credito sono assimilabili ad un pagamento, ovvero ad una chiusura di partita pertanto modifico l'array prima di passarlo
                        unset($paymov_value['id_rigmoc_doc']);
                        $paymov_value['id_rigmoc_pay'] = $paymov_id;
					if (count($v['accpaymov'])>1 && isset($form["accpaymov_".$v['tes']['protoc']]) && $form["accpaymov_".$v['tes']['protoc']]!='no') { $paymov_value['id_tesdoc_ref'] = $form["accpaymov_".$v['tes']['protoc']];}
                    }
                    paymovInsert($paymov_value);
                }
              }
            }
            // alla fine modifico le testate documenti introducendo il numero del movimento contabile
            gaz_dbi_put_query($gTables['tesdoc'], "tipdoc = '" . $v['tes']['tipdoc'] . "' AND datfat = '" . $v['tes']['datfat'] . "' AND seziva = " . $v['tes']['seziva'] . " AND protoc = " . $v['tes']['protoc'], "id_con", $tes_id);
            // movimenti di storno in caso di split payment
            if ($v['isp'] > 0) {
                // inserisco la testata del movimento di storno Split payment
                $newValue = array('caucon' => 'ISP',
                    'descri' => 'STORNO IVA SPLIT PAYMENT',
                    'id_doc' => $v['tes']['id_tes'],
                    'datreg' => $v['tes']['datreg'],
                    'seziva' => $v['tes']['seziva'],
                    'protoc' => $v['tes']['protoc'],
                    'numdoc' => $v['tes']['numfat'],
                    'datdoc' => $v['tes']['datfat'],
                    'clfoco' => $v['tes']['clfoco'],
                    'regiva' => '',
                    'operat' => ''
                );
                $tes_id =tesmovInsert($newValue);
                rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $kac, 'import' => $v['isp']));
                rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_c, 'codcon' => $admin_aziend['split_payment'], 'import' => $v['isp']));
                rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $admin_aziend['split_payment'], 'import' => $v['isp']));
                $paymov_id =rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_c, 'codcon' => $v['tes']['clfoco'], 'import' => $v['isp']));
                // chiudo le partite aperte dell'iva split payment
                foreach ($rateisp['import'] as $k_rate => $v_rate) { // preparo l'array da inserire sui movimenti delle partite aperte
                    $paymov_value = array('id_tesdoc_ref' => substr($v['tes']['datreg'], 0, 4) . $reg . $v['tes']['seziva'] . str_pad($v['tes']['protoc'], 9, 0, STR_PAD_LEFT),
                        'id_rigmoc_pay' => $paymov_id,
                        'amount' => $v_rate,
                        'expiry' => $rate['anno'][$k_rate] . '-' . $rate['mese'][$k_rate] . '-' . $rate['giorno'][$k_rate]);
					if (count($v['accpaymov'])>1 && isset($form["accpaymov_".$v['tes']['protoc']]) && $form["accpaymov_".$v['tes']['protoc']]!='no') { $paymov_value['id_tesdoc_ref'] = $form["accpaymov_".$v['tes']['protoc']];}
                    paymovInsert($paymov_value);
                }
            }
    if ( abs($tot_reverse_charge) >= 0.01 ) {
      // ho accumulato un reverse charge creo un movimento contabile e IVA per documento di vendita sul sezionale scelto in configurazione azienda, entro il 2023 inserirò da qui anche i dati in gaz_NNNtesdoc e rigdoc per poter generare il relativo XML da trasmette all'AdE

      // per prima cosa dovrò controllare se c'è il cliente con la stessa anagrafica
      $anagrafica = new Anagrafica();
      $partner = $anagrafica->getPartner($v['tes']['clfoco']);
      $rc_cli = gaz_dbi_get_row($gTables['clfoco'], "codice LIKE '" . $admin_aziend['mascli'] . "%' AND id_anagra ", $partner['id']);
      $fiscal_rapresentative_country=false;
      if ($rc_cli) { // ho già il cliente
        if ($partner['fiscal_rapresentative_id']>0) { // ho il rappresentante fiscale in italia
          $fiscal_rapresentative_country = gaz_dbi_get_row($gTables['anagra'], "id", $partner['fiscal_rapresentative_id'])['country'];
        }
      } else { // non ho il cliente lo dovrò creare sul piano dei conti
          $new_cli = $anagrafica->getPartnerData($partner['id']);
          $rc_cli['codice'] = $anagrafica->anagra_to_clfoco($new_cli, $admin_aziend['mascli'],$v['tes']['pagame']);
      }
      // inserisco la testata del movimento di storno reverse charge
      $rs_ultimo_protoc = gaz_dbi_dyn_query("*", $gTables['tesmov'], "YEAR(datreg) = ".substr($v['tes']['datreg'],0,4)." AND regiva = 2 AND seziva = ".$admin_aziend['reverse_charge_sez'],  "protoc DESC", 0, 1);
      $ultimo_protoc = gaz_dbi_fetch_array($rs_ultimo_protoc);
      $protoc = 1;
      if ($ultimo_protoc) {
          $protoc = $ultimo_protoc['protoc']+1;
      }
			if ($v['tes']['tipdoc'] == 'AFC') {
				$newValue = array('caucon' => 'FNC',
					'descri' => 'NOTA CREDITO REVERSE CHARGE',
					'id_doc' => $v['tes']['id_tes'],
					'datreg' => $v['tes']['datreg'],
					'datliq' => $datliq,
					'seziva' => $admin_aziend['reverse_charge_sez'],
					'protoc' => $protoc,
					'numdoc' => $v['tes']['numfat'],
					'datdoc' => $v['tes']['datfat'],
					'clfoco' => $rc_cli['codice'],
					'regiva' => 2,
					'operat' => 2
				);
			} else {
				$newValue = array('caucon' => 'FAI',
					'descri' => 'FATTURA REVERSE CHARGE',
					'id_doc' => $v['tes']['id_tes'],
					'datreg' => $v['tes']['datreg'],
					'datliq' => $datliq,
					'seziva' => $admin_aziend['reverse_charge_sez'],
					'protoc' => $protoc,
					'numdoc' => $v['tes']['numfat'],
					'datdoc' => $v['tes']['datfat'],
					'clfoco' => $rc_cli['codice'],
					'regiva' => 2,
					'operat' => 1
				);
			}
      $rctes_id =tesmovInsert($newValue);
			// inserisco un documento fittizio in tesdoc al fine di generare un XML dal registro con il sezionale (normalmente 9) del Reverse Charge
			// stabilisco il tipo di documento per lo SdI (TD16,TD17,TD18,TD19,TD20) e lo insterisco sulla colonna status di tesdoc
			$status='TD16'; // operazioni interne (italiani)
			if ($v['tes']['country']<>'IT') {
				$status='TD17'; // acquisto servizi dall'estero
        if ($vv['operation_type']<>'SERVIZ'&& $v['tes']['istat_area']==11) {
          $status='TD18';
        }
        // se il fornitore ha una partita IVA italiana pur essendo straniero diventa TD19
        require_once("../../library/include/check.inc.php");
        $cf_pi = new check_VATno_TAXcode();
        $r_pi = $cf_pi->check_VAT_reg_no($partner['pariva'], 'IT');
        if (empty($r_pi)) {
          $status='TD19';
        }
			} else if ($v['tes']['fiscal_reg'] == 'RF34') {
        $status='TD01';
      }
			$tesdocVal = ['tipdoc' => 'XFA',
				'template' => 'FatturaAcquisto',
				'id_con' => $rctes_id,
				'datreg' => $v['tes']['datreg'],
				'seziva' => $admin_aziend['reverse_charge_sez'],
				'protoc' => $protoc,
				'numdoc' => $protoc, // nelle autofatture utilizzo il numero di protocollo del sezionale al fine di avere sequezialità, il numero reale dato dal fornitore è scritto sulla descrizione del rigo
				'numfat' => $v['tes']['numfat'],
				'datemi' => $v['tes']['datfat'],
				'datfat' => $v['tes']['datfat'],
				'initra' => $v['tes']['datfat'],
				'clfoco' => $v['tes']['clfoco'],
				'pagame' => $v['tes']['pagame'],
				'regiva' => 2,
				'operat' => 1,
				'status' => $status
			];

			if ($v['tes']['tipdoc'] == 'AFC') {
				$tesdocVal['tipdoc'] = 'XNC';
				$tesdocVal['operat'] = 2;
			}
			$last_id_tes_tesdoc=tesdocInsert($tesdocVal);

			$rigdocVal = ['id_tes'=> $last_id_tes_tesdoc];
      $rigdocVal['descri']=(isset($rigdocVal['descri']))?$rigdocVal['descri']:'';
			$rigdocVal['descri'] .= 'ACQUISTO n.'.$v['tes']['numfat'].' del '.gaz_format_date($v['tes']['datfat']);
      // inserisco i righi IVA
      $acc_iva=0.00;
      $acc_imp=0.00;
      foreach( $acc_reverse_charge as $krc=>$vrc ) {
        $acc_iva+=$vrc['impost'];
        $acc_imp+=$vrc['impcast'];
        // vado ad indicare l'id del movimento padre sul rigo iva
        $vrc['reverse_charge_idtes'] = $vrc['tesmov_id'];
        $vrc['id_tes'] = $rctes_id;
        rigmoiInsert($vrc);
        /*
        // sul documento inserisco un rigo per ogni aliquota riportante il totale imponibile del Reverse Charge
        $rigdocVal['descri'] .= ' '.$vrc['descri_vat'];
        $rigdocVal['codvat'] = $vrc['codiva'];
        $rigdocVal['prelis'] = $v['tes']['tipdoc']=='AFC'?-abs($vrc['impcast']):$vrc['impcast'];
        $rigdocVal['pervat'] = $vrc['periva'];*/
      }
      foreach ($v['docrows'] as $kdr => $vdr) {
        $rigdocVal['tiprig'] = $vdr['tiprig'];
        $rigdocVal['descri'] = $vdr['descri'];
        $rigdocVal['quanti'] = $vdr['quanti'];
        $rigdocVal['unimis'] = $vdr['unimis'];
        $rigdocVal['codvat'] = $vdr['codvat'];
        $rigdocVal['prelis'] = $v['tes']['tipdoc']=='AFC'?-abs($vdr['prelis']):$vdr['prelis'];
        $rigdocVal['sconto'] = $vdr['sconto'];
        $rigdocVal['pervat'] = $vdr['pervat'];
        rigdocInsert($rigdocVal);
      }

			if ($v['tes']['tipdoc'] == 'AFC') {
				// inserisco i tre righi contabili della fattura che vanno sul registro IVA vendite
				rigmocInsert(array('id_tes' => $rctes_id, 'darave' => 'A', 'codcon' => $rc_cli['codice'], 'import' => $acc_imp + $acc_iva));
				rigmocInsert(array('id_tes' => $rctes_id, 'darave' => 'D', 'codcon' => $rc_cli['codice'], 'import' => $acc_imp));
				rigmocInsert(array('id_tes' => $rctes_id, 'darave' => 'D', 'codcon' => $admin_aziend['ivaven'], 'import' => $acc_iva));

				// infine creo un movimento di storno dell'IVA
				rigmocInsert(array('id_tes' => $rctes_id, 'darave' => 'A', 'codcon' => $v['tes']['clfoco'], 'import' => $acc_iva));
				rigmocInsert(array('id_tes' => $rctes_id, 'darave' => 'D', 'codcon' => $rc_cli['codice'], 'import' => $acc_iva));
			} else {
				// inserisco i tre righi contabili della fattura che vanno sul registro IVA vendite
				rigmocInsert(array('id_tes' => $rctes_id, 'darave' => 'D', 'codcon' => $rc_cli['codice'], 'import' => $acc_imp + $acc_iva));
				rigmocInsert(array('id_tes' => $rctes_id, 'darave' => 'A', 'codcon' => $rc_cli['codice'], 'import' => $acc_imp));
				rigmocInsert(array('id_tes' => $rctes_id, 'darave' => 'A', 'codcon' => $admin_aziend['ivaven'], 'import' => $acc_iva));

				// infine creo un movimento di storno dell'IVA
				rigmocInsert(array('id_tes' => $rctes_id, 'darave' => 'D', 'codcon' => $v['tes']['clfoco'], 'import' => $acc_iva));
				rigmocInsert(array('id_tes' => $rctes_id, 'darave' => 'A', 'codcon' => $rc_cli['codice'], 'import' => $acc_iva));
			}
      // faccio l'update del riferimento sui righi inseriti per il movimento padre
      gaz_dbi_put_row($gTables['rigmoi'], 'id_tes', $tes_id, 'reverse_charge_idtes', $rctes_id);
    }

    }

}
