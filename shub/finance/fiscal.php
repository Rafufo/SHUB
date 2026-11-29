<?php
function fiscalRegister($year) {
    global $admin_aziend;
    checkInput($year>=2026 && $year<=9998,'Anno fiscale non valido.');
    $start=$year.'-01-01';$end=$year.'-12-31';
    $data=rows("SELECT r.id_rig AS line,t.id_tes AS entry,t.regiva AS register,t.seziva AS section,t.protoc AS protocol,
        t.datreg AS registered,t.datliq AS period_date,t.numdoc AS number,t.operat AS operation,
        r.codiva AS code,r.periva AS rate,COALESCE(a.tipiva,'') AS vat_kind,r.reverse_charge_idtes AS reverse_link,
        r.operation_type,IF(t.operat=2,-r.imponi,r.imponi) AS base,IF(t.operat=2,-r.impost,r.impost) AS tax
        FROM gaz_001tesmov t JOIN gaz_001rigmoi r ON r.id_tes=t.id_tes
        LEFT JOIN gaz_001aliiva a ON a.codice=r.codiva
        WHERE t.datliq BETWEEN ? AND ? OR (t.datreg BETWEEN ? AND ? AND (t.datliq IS NULL OR t.datliq<'2005-01-01'))
        ORDER BY t.datliq,t.regiva,t.seziva,t.protoc,r.id_rig",[$start,$end,$start,$end]);
    return fiscalIssuer()+['lines'=>$data];
}

function fiscalIssuer() {
    global $admin_aziend;
    return ['issuer'=>trim($admin_aziend['ragso1'].' '.($admin_aziend['ragso2']??'')),
        'tax_code'=>$admin_aziend['codfis'],'vat_number'=>$admin_aziend['pariva']];
}

function fiscalPayroll($year) {
    checkInput($year>=2026 && $year<=9998,'Anno fiscale non valido.');
    $start=$year.'-01-01';$end=$year.'-12-31';
    $batches=rows("SELECT b.id,b.period,b.reference,b.posted,b.entry_id,b.snapshot
        FROM shub_staff_batch b WHERE b.reversal IS NULL AND
        (b.period BETWEEN ? AND ? OR EXISTS (SELECT 1 FROM shub_staff_due WHERE batch=b.id AND due BETWEEN ? AND ?)
        OR EXISTS (SELECT 1 FROM shub_staff_due d
         JOIN shub_staff_payment p ON p.due_id=d.id WHERE d.batch=b.id AND p.reversal IS NULL AND p.posted BETWEEN ? AND ?))
        ORDER BY b.period,b.entry_id",[$start,$end,$start,$end,$start,$end]);
    foreach($batches as &$batch){
        $snapshot=json_decode($batch['snapshot'],true,512,JSON_THROW_ON_ERROR);
        $batch['lines']=$snapshot['lines'];unset($batch['snapshot']);
        $batch['dues']=rows(staffDues().' AND d.batch=? ORDER BY d.id',[$batch['id']]);
        $batch['payments']=rows("SELECT p.posted,p.amount,p.reference,p.entry_id,p.due_id
            FROM shub_staff_payment p JOIN shub_staff_due d ON d.id=p.due_id
            WHERE d.batch=? AND p.reversal IS NULL ORDER BY p.posted,p.id",[$batch['id']]);
    }
    unset($batch);
    return fiscalIssuer()+['batches'=>$batches];
}

function fiscalInvoices($year) {
    checkInput($year>=2026 && $year<=9998,'Anno fiscale non valido.');
    return rows("SELECT d.id_tes AS id,d.id_con AS entry,d.tipdoc,d.numfat,d.datfat,
        COALESCE(NULLIF(TRIM(CONCAT_WS(' ',a.ragso1,a.ragso2)),''),c.descri) AS partner,
        d.fattura_elettronica_original_name AS filename,(OCTET_LENGTH(d.fattura_elettronica_original_content)>0) AS has_xml
        FROM gaz_001tesdoc d LEFT JOIN gaz_001clfoco c ON c.codice=d.clfoco LEFT JOIN gaz_anagra a ON a.id=c.id_anagra
        WHERE d.id_con>0 AND d.tipdoc IN ('FAI','FNC','AFA','AFC') AND d.datfat BETWEEN ? AND ?
        ORDER BY d.datfat DESC,d.id_tes DESC",[$year.'-01-01',$year.'-12-31']);
}
