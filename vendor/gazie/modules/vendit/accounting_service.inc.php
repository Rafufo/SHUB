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
    $type = substr($type, 0, 1);
    if ($date) {
        $p = ' AND protoc <= ' . $protoc . ' AND YEAR(datfat) <= ' . substr($date, 0, 4);
        $d = ' AND datfat <= ' . $date;
    } else {
        $d = '';
        $p = '';
    }
    $from = $gTables['tesdoc'] . ' AS tesdoc
             LEFT JOIN ' . $gTables['pagame'] . ' AS pay
             ON tesdoc.pagame=pay.codice
             LEFT JOIN ' . $gTables['clfoco'] . ' AS customer
             ON tesdoc.clfoco=customer.codice
             LEFT JOIN ' . $gTables['anagra'] . ' AS anagraf
             ON customer.id_anagra=anagraf.id';
    $where = "id_con = 0 AND seziva = $vat_section AND tipdoc LIKE '$type" . "__' $d $p";
    if ($singleDocument !== null) { $where .= ' AND tesdoc.id_tes=' . (int)$singleDocument; }
    $orderby = "datfat ASC, protoc ASC";
    $result = gaz_dbi_dyn_query('tesdoc.*,
                        pay.tippag,pay.numrat,pay.incaut,pay.tipdec,pay.giodec,pay.tiprat,pay.mesesc,pay.giosuc,pay.id_bank,
                        customer.codice,
                        customer.speban AS addebitospese,
                        CONCAT(anagraf.ragso1,\' \',anagraf.ragso2) AS ragsoc,CONCAT(anagraf.citspe,\' (\',anagraf.prospe,\')\') AS citta', $from, $where, $orderby);
    $doc = [];
    $ctrlp = 0;
    $carry = 0;
    $ivasplitpay = 0;
    $somma_spese = 0;
    $totimpdoc = 0;
    $rit = 0;
	$classv='default';
    while ($tes = gaz_dbi_fetch_array($result)) {
        if ($tes['protoc'] <> $ctrlp) { // la prima testata della fattura
            $tes['contanti']=false;
			$title='Modifica';
			$accpaymov=[];
			$accpaymov['no']='Partita riferita a questa Nota Credito';
            switch ($tes['tipdoc']) {
                case "FAI":case "FAP":case "FAA":case "FAF":
				$bol=$admin_aziend['boleff'];
				$classv='success';
				break;
				case "FAD":
				$bol=$admin_aziend['boleff'];
				$classv='success disabled';
				$title='Puoi editare solo i DdT relativi';
				break;
				case "FNC":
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
				case "FND":
				$bol=$admin_aziend['boleff'];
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
        $from = $gTables['rigdoc'] . ' AS rs
                    LEFT JOIN ' . $gTables['aliiva'] . ' AS vat
                    ON rs.codvat=vat.codice';
        $rs_rig = gaz_dbi_dyn_query('rs.*,vat.tipiva AS tipiva', $from, "rs.id_tes = " . $tes['id_tes'], "id_tes DESC");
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
                }
                $cast_vat[$r['codvat']]['impcast'] += $importo;
                $cast_vat[$r['codvat']]['ivacast'] += round(($importo * $r['pervat']) / 100, 2);
                $totimpdoc += $importo;
                //creo il castelletto conti
                if (!isset($cast_acc[$r['codric']]['import'])) {
                    $cast_acc[$r['codric']]['import'] = 0;
                }
                $cast_acc[$r['codric']]['import'] += $importo;
                if ($r['tiprig'] == 90) { // se è una vendita cespite lo indico sull'array dei conti
                    $cast_acc[$r['codric']]['asset'] = 1;
                }
                $rit += round($importo * $r['ritenuta'] / 100, 2);
                // aggiungo all'accumulatore l'eventuale iva non esigibile (split payment)
                if ($r['tipiva'] == 'T') {
                    $ivasplitpay += round(($importo * $r['pervat']) / 100, 2);
                }
            } elseif ($r['tiprig'] == 3) {
                $carry += $r['prelis'];
            }
        }
        $doc[$tes['protoc']]['accpaymov'] = $accpaymov;
        $doc[$tes['protoc']]['title'] = $title;
        $doc[$tes['protoc']]['classv'] = $classv;
        $doc[$tes['protoc']]['tes'] = $tes;
        $doc[$tes['protoc']]['acc'] = $cast_acc;
        $doc[$tes['protoc']]['car'] = $carry;
        $doc[$tes['protoc']]['isp'] = $ivasplitpay;
        $doc[$tes['protoc']]['rit'] = $rit;
        $somma_spese += $tes['traspo'] + $spese_incasso + $tes['spevar'];
        $calc->add_value_to_VAT_castle($cast_vat, $somma_spese, $tes['expense_vat']);
        $doc[$tes['protoc']]['vat'] = $calc->castle;
        $ctrlp = $tes['protoc'];
    }
    if (($doc && $doc[$ctrlp]['tes']['stamp'] >= 0.01) || (isset($taxstamp)&&$taxstamp >= 0.01)) { // a chiusura dei cicli faccio il calcolo dei bolli del pagamento e lo aggiungo ai castelletti
        $calc->payment_taxstamp($calc->total_imp + $calc->total_vat + $carry - $rit - $ivasplitpay + $taxstamp, $doc[$ctrlp]['tes']['stamp'], $doc[$ctrlp]['tes']['round_stamp'] * $doc[$ctrlp]['tes']['numrat']);
        // aggiungo al castelletto IVA
        $calc->add_value_to_VAT_castle($doc[$ctrlp]['vat'], $taxstamp + $calc->pay_taxstamp, $admin_aziend['taxstamp_vat']);
        $doc[$ctrlp]['vat'] = $calc->castle;
        // aggiungo il castelleto conti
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
        $tax += $v['impcast'];
        $vat += round($v['impcast'] * $v['periva']) / 100;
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
                // calcolo le rate al fine di inserire le partite aperte
                $rate = CalcolaScadenze($tot['tot'] - $v['rit'], substr($v['tes']['datfat'], 8, 2), substr($v['tes']['datfat'], 5, 2), substr($v['tes']['datfat'], 0, 4), $v['tes']['tipdec'], $v['tes']['giodec'], $v['tes']['numrat'], $v['tes']['tiprat'], $v['tes']['mesesc'], $v['tes']['giosuc']);
                // rateizzo anche l'iva split payment
                $rateisp = CalcolaScadenze($v['isp'], substr($v['tes']['datfat'], 8, 2), substr($v['tes']['datfat'], 5, 2), substr($v['tes']['datfat'], 0, 4), $v['tes']['tipdec'], $v['tes']['giodec'], $v['tes']['numrat'], $v['tes']['tiprat'], $v['tes']['mesesc'], $v['tes']['giosuc']);
                // inserisco la testata
                $newValue = array('caucon' => $v['tes']['tipdoc'],
                    'descri' => $script_transl['doc_type_value'][$v['tes']['tipdoc']],
                    'id_doc' => $v['tes']['id_tes'],
                    'datreg' => $v['tes']['datfat'],
                    'seziva' => $v['tes']['seziva'],
                    'protoc' => $v['tes']['protoc'],
                    'numdoc' => $v['tes']['numfat'],
                    'datdoc' => $v['tes']['datfat'],
                    'clfoco' => $v['tes']['clfoco'],
                    'regiva' => $reg,
                    'operat' => $op
                );
				/* CONTROLLO SE IN CONFIGURAZIONE AZIENDA MI POSSO AVVALERE DELL'ART.32 IVA PER CASSA,
				SE SI, PROSPONGO DI 12 MESI LA LIQUIDAZIONE */
				if ($admin_aziend['vat_susp']==1&&$v['tes']['incaut']<100000000){ /* ma si dovrà implementare un sistema di
				controllo dei pagamenti della stessa ai fini di anticipare la data di liquidazione alla
				data di pagamento della fatturae solo se non c'è un pagamento contestuale*/
					$df = new DateTime($v['tes']['datfat']);
					$df->modify('+1 year');
					$newValue['datliq']=$df->format('Y-m-d');
					if ($v['tes']['tippag']=='B'||$v['tes']['tippag']=='T'||$v['tes']['tippag']=='V'){ // se sono riba/tratte/MAV alla data della prima scadenza
						$newValue['datliq']=$rate['anno'][0] . '-' . $rate['mese'][0] . '-' . $rate['giorno'][0];
					}
				} else {
					$newValue['datliq']=$v['tes']['datfat'];
				}
                tesmovInsert($newValue);
                $tes_id = gaz_dbi_last_id();
                //inserisco i righi iva nel db
                foreach ($v['vat'] as $k => $vv) {
                    $vat = gaz_dbi_get_row($gTables['aliiva'], 'codice', $k);
                    //aggiungo i valori mancanti all'array
                    $vv['tipiva'] = $vat['tipiva'];
                    $vv['codiva'] = $k;
                    $vv['id_tes'] = $tes_id;
                    $vv['impost'] = round($vv['impcast'] * $vv['periva']) / 100;
                    rigmoiInsert($vv);
                }
                //inserisco i righi contabili nel db
                if ($v['tes']['tipdoc'] == 'VCO') {  // se è uno scontrino cassa anzichè cliente
                    $v['tes']['clfoco'] = $admin_aziend['cassa_'];
                }
                $paymov_id = rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $v['tes']['clfoco'], 'import' => ($tot['tot'] - $v['rit'])));
                // memorizzo l'id del rigo cliente
                foreach ($v['acc'] as $acc_k => $acc_v) {
                    if ($acc_v['import'] != 0) {
                        if (isset($acc_v['asset'])) { // qui eseguo tutte le registrazioni relative alla vendita del cespite con relativa rilevazione della eventuale plus/minusvalenza
                            $asset = gaz_dbi_get_row($gTables['assets'], 'acc_fixed_assets', $acc_k, "AND type_mov = '1'"); // riprendo l'asset
                            // calcolo il costo storico
                            $rs = gaz_dbi_dyn_query($gTables['rigmoc'] . ".*, import*(darave='D') AS dare,import*(darave='A') AS avere", $gTables['rigmoc'], " codcon = " . $acc_k);
                            $saldo_costo_storico = 0;
                            while ($r = gaz_dbi_fetch_array($rs)) {
                                $saldo_costo_storico += $r['dare'];
                                $saldo_costo_storico -= $r['avere'];
                            }
                            // calcolo il fondo ammortamento
                            $rs = gaz_dbi_dyn_query($gTables['rigmoc'] . ".*, import*(darave='D') AS dare,import*(darave='A') AS avere", $gTables['rigmoc'], " codcon = " . $asset['acc_found_assets']);
                            $saldo_fondo_ammortamento = 0;
                            while ($r = gaz_dbi_fetch_array($rs)) {
                                $saldo_fondo_ammortamento += $r['dare'];
                                $saldo_fondo_ammortamento -= $r['avere'];
                            }
                            // calcolo il residuo che dovrebbe essere in dare (+)
                            $rest = $saldo_costo_storico + $saldo_fondo_ammortamento;
                            $plus_minus = round($acc_v['import'] - $rest, 2);
                            // intanto storno il costo storico ed il fondo ammortamento
                            rigmocInsert(array('id_tes' => $tes_id, 'darave' => 'A', 'codcon' => $acc_k, 'import' => $saldo_costo_storico));
                            rigmocInsert(array('id_tes' => $tes_id, 'darave' => 'D', 'codcon' => $asset['acc_found_assets'], 'import' => abs($saldo_fondo_ammortamento)));
                            // quindi si possono verificare due condizioni: vendita ad un prezzo inferiore al residuo (minusvalenza) oppure  superiore (plusvalenza)
                            if ($plus_minus >= 0.01) { // c'è una plusvalenza
                                rigmocInsert(array('id_tes' => $tes_id, 'darave' => 'A', 'codcon' => $admin_aziend['capital_gains_account'], 'import' => $plus_minus));
                            } elseif ($plus_minus <= -0.01) { // è una minusvalenza
                                rigmocInsert(array('id_tes' => $tes_id, 'darave' => 'D', 'codcon' => $admin_aziend['capital_loss_account'], 'import' => abs($plus_minus)));
                            } else { // è pari non plusvalenza ne minusvalenza
                            }
                            // infine inserisco il rigo sulla tabella degli assets
                            unset($asset['id']);
                            $asset['id_movcon'] = $tes_id;
                            $asset['type_mov'] = 90;
                            $asset['descri'] = 'ALIENAZIONE DEL BENE';
                            $asset['pagame'] = $v['tes']['pagame'];
                            $asset['a_value'] = $acc_v['import'];
                            gaz_dbi_table_insert('assets', $asset);
                        } else {
                            rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_c, 'codcon' => $acc_k, 'import' => $acc_v['import']));
                        }
                    }
                }
                if ($tot['vat'] > 0) {
                    rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_c, 'codcon' => $kac, 'import' => $tot['vat']));
                }
                if ($v['rit'] > 0) {  // se ho una ritenuta d'acconto
                    rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $krit, 'import' => $v['rit']));
                }
                if ($v['tes']['incaut'] > 100000000) {  // se il pagamento prevede l'incasso automatico
                    rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_c, 'codcon' => $v['tes']['clfoco'], 'import' => ($tot['tot'] - $v['rit'])));
                    rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $v['tes']['incaut'], 'import' => ($tot['tot'] - $v['rit'])));
                } else { // altrimenti inserisco le partite aperte
                    foreach ($rate['import'] as $k_rate => $v_rate) {
                        // preparo l'array da inserire sui movimenti delle partite aperte
                        $paymov_value = array('id_tesdoc_ref' => substr($v['tes']['datfat'], 0, 4) . $reg . $v['tes']['seziva'] . str_pad($v['tes']['protoc'], 9, 0, STR_PAD_LEFT),
                            'id_rigmoc_doc' => $paymov_id,
                            'amount' => $v_rate,
                            'expiry' => $rate['anno'][$k_rate] . '-' . $rate['mese'][$k_rate] . '-' . $rate['giorno'][$k_rate]);
                        if ($op == 2) { /* le note credito sono assimilabili ad un pagamento,
                          ovvero ad una chiusura di partita
                          pertanto modifico l'array prima di passarlo */
                            unset($paymov_value['id_rigmoc_doc']);
                            $paymov_value['id_rigmoc_pay'] = $paymov_id;
							if (count($v['accpaymov'])>1 && isset($form["accpaymov_".$v['tes']['protoc']]) && $form["accpaymov_".$v['tes']['protoc']]!='no') { $paymov_value['id_tesdoc_ref'] = $form["accpaymov_".$v['tes']['protoc']];}
                        }
                        paymovInsert($paymov_value);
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
                        'datreg' => $v['tes']['datfat'],
                        'seziva' => $v['tes']['seziva'],
                        'protoc' => $v['tes']['protoc'],
                        'numdoc' => $v['tes']['numfat'],
                        'datdoc' => $v['tes']['datfat'],
                        'clfoco' => $v['tes']['clfoco'],
                        'regiva' => '',
                        'operat' => ''
                    );
                    tesmovInsert($newValue);
                    $tes_id = gaz_dbi_last_id();
                    rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $kac, 'import' => $v['isp']));
                    rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_c, 'codcon' => $admin_aziend['split_payment'], 'import' => $v['isp']));
                    rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_p, 'codcon' => $admin_aziend['split_payment'], 'import' => $v['isp']));
                    rigmocInsert(array('id_tes' => $tes_id, 'darave' => $da_c, 'codcon' => $v['tes']['clfoco'], 'import' => $v['isp']));
                    // memorizzo l'id del rigo cliente
                    $paymov_id = gaz_dbi_last_id();
                    // chiudo le partite aperte dell'iva split payment
                    foreach ($rateisp['import'] as $k_rate => $v_rate) {
                        // preparo l'array da inserire sui movimenti delle partite aperte
                        $paymov_value = array('id_tesdoc_ref' => substr($v['tes']['datfat'], 0, 4) . $reg . $v['tes']['seziva'] . str_pad($v['tes']['protoc'], 9, 0, STR_PAD_LEFT),
                            'id_rigmoc_pay' => $paymov_id,
                            'amount' => $v_rate,
                            'expiry' => $rate['anno'][$k_rate] . '-' . $rate['mese'][$k_rate] . '-' . $rate['giorno'][$k_rate]);
							if (count($v['accpaymov'])>1 && isset($form["accpaymov_".$v['tes']['protoc']]) && $form["accpaymov_".$v['tes']['protoc']]!='no') { $paymov_value['id_tesdoc_ref'] = $form["accpaymov_".$v['tes']['protoc']];}
                        paymovInsert($paymov_value);
                    }
                }
            }

}
