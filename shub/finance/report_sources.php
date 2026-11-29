<?php
// Stable keys are GAzie ids in the company's own book. Labels are display-only.
function reportSources() {
    global $admin_aziend;
    return [
        'gift'=>rows('SELECT id,label FROM shub_gift_purpose ORDER BY label,id'),
        'award'=>rows('SELECT id,CONCAT(project," · ",funder," · ",act_ref) AS label FROM shub_award ORDER BY project,id'),
        'activity'=>rows('SELECT id,CONCAT(title," · ",starts) AS label FROM shub_activity WHERE price>0 ORDER BY starts DESC,id'),
        'account'=>rows('SELECT codice AS id,CONCAT(codice," · ",descri) AS label FROM gaz_001clfoco
            WHERE codice DIV 100000000 IN (?,?) AND MOD(codice,1000000)>0 AND COALESCE(id_anagra,0)=0 ORDER BY codice',
            [(int)($admin_aziend['impven']/100000000),(int)($admin_aziend['impacq']/100000000)]),
    ];
}

function reportInvoice($id) {
    $row=one("SELECT t.id_tes AS id, CONCAT(IF(t.tipdoc='FAI','Vendita','Acquisto'),' n. ',t.numfat,' · ',t.datfat,' · ',c.descri) AS label
        FROM gaz_001tesdoc t JOIN gaz_001clfoco c ON c.codice=t.clfoco
        WHERE t.tipdoc IN ('FAI','AFA') AND t.id_con>0 AND t.id_tes=?",[$id]);
    checkInput($row,'Fattura contabilizzata non trovata.');
    $row['detail']=invoiceReportLines([$id])[$id] ?? [];
    return $row;
}

// Read each invoice once, even when it has several partial settlements.
function invoiceReportLines($ids) {
    $result=[];
    foreach(array_chunk($ids,300) as $batch) {
        $marks=implode(',',array_fill(0,count($batch),'?'));
        $lines=rows("SELECT d.id_tes,d.id_rig,d.nrow,d.tiprig,d.descri,d.codric,d.codvat,
                    d.quanti,d.prelis,d.sconto,t.sconto AS header_discount
            FROM gaz_001rigdoc d JOIN gaz_001tesdoc t ON t.id_tes=d.id_tes
            WHERE d.id_tes IN ($marks) ORDER BY d.id_tes,d.nrow,d.id_rig",$batch);
        foreach($lines as $line) {
            $id=$line['id_tes'];
            $net=CalcolaImportoRigo($line['quanti'],$line['prelis'],[$line['sconto'],$line['header_discount']]);
            $result[$id]['lines'][]=['id'=>(int)$line['id_rig'],'number'=>(int)$line['nrow'],
                'type'=>(int)$line['tiprig'],'description'=>$line['descri'],'account'=>(int)$line['codric'],
                'vat'=>(int)$line['codvat'],'net'=>(int)round($net*100)];
        }
        $tax=rows("SELECT t.id_tes,v.codiva AS vat,SUM(v.imponi) AS base,SUM(v.impost) AS tax
            FROM gaz_001tesdoc t JOIN gaz_001rigmoi v ON v.id_tes=t.id_con
            WHERE t.id_tes IN ($marks) GROUP BY t.id_tes,v.codiva",$batch);
        foreach($tax as $v) {
            $result[$v['id_tes']]['tax'][]=['vat'=>(int)$v['vat'],'base'=>(int)round($v['base']*100),
                'tax'=>(int)round($v['tax']*100)];
        }
    }
    return $result;
}
