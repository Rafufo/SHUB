<?php
function projectSources(){
    return [
        'activity'=>rows("SELECT a.id,a.title,a.starts,a.capacity,
            (SELECT COUNT(*) FROM shub_booking b WHERE b.activity=a.id AND b.active=1) AS enrolled
            FROM shub_activity a ORDER BY a.starts DESC,a.id DESC"),
        'grant'=>rows("SELECT a.id,a.project AS title,a.act_ref,a.funder,a.awarded,a.amount AS initial_amount,".grantLimit()." AS amount,
            ".grantReceived()." AS received,".grantReturned()." AS returned,
            (SELECT COALESCE(SUM(c.amount),0) FROM shub_award_cost c WHERE c.award=a.id AND c.withdrawn_by IS NULL) AS costs
            FROM shub_award a ORDER BY a.awarded DESC,a.id DESC")
    ];
}

function comparableInvoicePayment($source,$doc,$reference){
    if(!$reference || (float)$source['base_net']<=0 || one("SELECT id_tes FROM gaz_001tesdoc WHERE tipdoc='AFC' AND id_parent_doc=?",[$doc['id_tes']]))return null;
    $vat=one('SELECT SUM(imponi+impost) AS gross FROM gaz_001rigmoi WHERE id_tes=?',[$doc['id_con']]);
    $payments=rows("SELECT p.amount,r.id_tes AS entry FROM gaz_001paymov p JOIN gaz_001rigmoc r ON r.id_rig=p.id_rigmoc_pay
        JOIN gaz_001tesmov t ON t.id_tes=r.id_tes WHERE p.id_tesdoc_ref=? AND t.caucon='PFB'",[$reference]);
    if(count($payments)!==1 || staffCents($payments[0]['amount'])!==staffCents($vat['gross']))return null;
    $cash=one('SELECT COUNT(*) AS n FROM gaz_001paymov p JOIN gaz_001rigmoc r ON r.id_rig=p.id_rigmoc_pay WHERE r.id_tes=?',[$payments[0]['entry']]);
    return (int)$cash['n']===1 && (float)openAmount($reference)===0.0 ? (int)$payments[0]['entry'] : null;
}

function projectPaymentSources(){
    // Keep direct payments identifiable after reversal. An advance covers a claim
    // only through a live offset; each such link points to the original cash entry.
    return array_merge(rows("SELECT DISTINCT r.id_tes AS entry,'invoice' AS kind,CAST(d.id_tes AS CHAR) AS source_key
        FROM gaz_001paymov p JOIN gaz_001rigmoc r ON r.id_rig=p.id_rigmoc_pay
        JOIN gaz_001paymov original ON original.id_tesdoc_ref=p.id_tesdoc_ref AND original.id_rigmoc_doc>0
        JOIN gaz_001rigmoc rr ON rr.id_rig=original.id_rigmoc_doc
        JOIN gaz_001tesdoc d ON d.id_con=rr.id_tes AND d.tipdoc='AFA' WHERE p.id_rigmoc_pay>0"),
        rows("SELECT p.entry_id AS entry,'staff' AS kind,CONCAT(d.batch,':',d.tax_code) AS source_key
        FROM shub_staff_payment p JOIN shub_staff_due d ON d.id=p.due_id"),
        rows("SELECT entry_id AS entry,'volunteer' AS kind,claim AS source_key
        FROM shub_volunteer_move WHERE kind='payment'
        UNION
        SELECT advance.entry_id,'volunteer',applied.claim
        FROM shub_volunteer_move applied JOIN shub_volunteer_move advance ON advance.id=applied.advance_id
        WHERE applied.kind='offset' AND applied.reversal IS NULL AND advance.reversal IS NULL"));
}
function projectCostCatalog(){
    $sources=[];
    foreach(rows(grantCostSources().' ORDER BY d.id_tes DESC') as $s){
        $d=sourceDoc($s['id_tes']);$ref=one('SELECT DISTINCT p.id_tesdoc_ref AS ref FROM gaz_001rigmoc r JOIN gaz_001paymov p ON p.id_rigmoc_doc=r.id_rig WHERE r.id_tes=?',[$d['id_con']]);
        $remaining=$ref?openAmount($ref['ref']):null;
        $sources[]=['kind'=>'invoice','key'=>(string)$s['id_tes'],'label'=>'Fattura '.$s['numfat'].' · '.$s['supplier'],
            'starts'=>$s['datfat'],'ends'=>$s['datfat'],'amount'=>$s['base_net'],'legacy'=>$s['allocated'],
            'paid'=>$remaining!==null&&(float)$remaining<=0,'entry'=>$d['id_con'],'has_xml'=>(bool)$d['has_xml'],
            'shared_payment'=>comparableInvoicePayment($s,$d,$ref['ref']??null)];
    }
    $dues=rows(staffDues());$balances=[];
    foreach($dues as $d){$key=$d['batch'].':'.$d['tax_code'];$balances[$key]=($balances[$key]??0)+staffCents($d['remaining']);}
    foreach(rows('SELECT id,period,snapshot,entry_id FROM shub_staff_batch WHERE reversal IS NULL ORDER BY period DESC') as $b){
        $snapshot=json_decode($b['snapshot'],true);
        foreach($snapshot['lines'] as $r){
            $key=$b['id'].':'.$r['tax_code'];
            $sources[]=['kind'=>'staff','key'=>$key,'label'=>$r['name'].' · '.$snapshot['reference'],
                'starts'=>$b['period'],'ends'=>(new DateTimeImmutable($b['period']))->format('Y-m-t'),
                'amount'=>number_format((staffCents($r['gross'])+staffCents($r['employer']))/100,2,'.',''),
                'legacy'=>'0.00','paid'=>isset($balances[$key])&&$balances[$key]===0,'entry'=>$b['entry_id']];
        }
    }
    $settlements=[];
    foreach(rows("SELECT m.claim,m.kind,m.posted,m.amount,m.entry_id,advance.entry_id AS advance_entry
        FROM shub_volunteer_move m LEFT JOIN shub_volunteer_move advance ON advance.id=m.advance_id
        WHERE m.kind IN ('payment','offset') AND m.reversal IS NULL ORDER BY m.posted,m.id") as $move){
        $settlements[$move['claim']][]=$move;
    }
    $volunteers=rows(volunteerClaims().' WHERE c.reversal IS NULL ORDER BY c.approved DESC,c.id');
    foreach($volunteers as &$claim){
        $claim['settlements']=$settlements[$claim['id']]??[];
    }
    unset($claim);
    return projectSources()+['sources'=>$sources,'volunteer_claims'=>$volunteers,'payments'=>projectPaymentSources(),
        'legacy'=>rows('SELECT * FROM shub_award_cost WHERE withdrawn_by IS NULL ORDER BY id')];
}
