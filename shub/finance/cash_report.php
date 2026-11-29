<?php
function cashReportData($year) {
    global $admin_aziend;
    checkInput($year>=1901 && $year<=9998,'Esercizio non valido.');
    $first=($year-1).'-01-01';$end=$year.'-12-31';
    $cash=$admin_aziend['cassa_'];$bank=$admin_aziend['masban'];
    $cashCode="(r.codcon=? OR (r.codcon DIV 1000000=? AND MOD(r.codcon,1000000)>0))";
    $lines=rows("WITH cash_entries AS (
        SELECT DISTINCT r.id_tes FROM gaz_001rigmoc r JOIN gaz_001tesmov t ON t.id_tes=r.id_tes
        WHERE t.datreg BETWEEN ? AND ? AND t.caucon NOT IN ('CHI','APE') AND $cashCode
    ), invoice_refs AS (
        SELECT DISTINCT p.id_tesdoc_ref,t.id_tes
        FROM gaz_001paymov p JOIN gaz_001rigmoc origin ON origin.id_rig=p.id_rigmoc_doc
        JOIN gaz_001tesdoc t ON t.id_con=origin.id_tes AND t.tipdoc IN ('FAI','AFA')
    ), settled_invoice AS (
        SELECT pay.id_rigmoc_pay,MIN(origin.id_tes) AS invoice,MIN(pay.id_tesdoc_ref) AS ref
        FROM cash_entries x JOIN gaz_001rigmoc r ON r.id_tes=x.id_tes
        JOIN gaz_001paymov pay ON pay.id_rigmoc_pay=r.id_rig AND pay.id_rigmoc_doc=0
        LEFT JOIN invoice_refs origin ON origin.id_tesdoc_ref=pay.id_tesdoc_ref
        GROUP BY pay.id_rigmoc_pay,r.import
        HAVING COUNT(origin.id_tes)=COUNT(*) AND COUNT(DISTINCT origin.id_tes)=1 AND SUM(pay.amount)=r.import AND COUNT(DISTINCT pay.id_tesdoc_ref)=1
    ), account_lines AS (
        SELECT d.id_tes, JSON_ARRAYAGG(d.codric) AS accounts
        FROM gaz_001rigdoc d JOIN (SELECT DISTINCT invoice FROM settled_invoice) i ON i.invoice=d.id_tes
        GROUP BY d.id_tes
        HAVING MIN(CASE WHEN d.tiprig=0 AND d.codric>0 THEN 1 ELSE 0 END)=1
    ), payment_history AS (
        SELECT p.id_tesdoc_ref,p.id_rigmoc_pay,t.datreg,t.id_tes,SUM(p.amount) AS amount,
            MAX(CASE WHEN correction.id_tes IS NOT NULL OR r.id_rig IS NULL OR p.amount<=0 THEN 1 ELSE 0 END) AS adjusted
        FROM gaz_001paymov p JOIN (SELECT DISTINCT ref FROM settled_invoice) refs ON refs.ref=p.id_tesdoc_ref
        LEFT JOIN gaz_001rigmoc r ON r.id_rig=p.id_rigmoc_pay LEFT JOIN gaz_001tesmov t ON t.id_tes=r.id_tes
        LEFT JOIN gaz_001tesdoc correction ON correction.id_con=t.id_tes AND correction.tipdoc IN ('AFC','FNC')
        WHERE p.id_rigmoc_doc=0
        GROUP BY p.id_tesdoc_ref,p.id_rigmoc_pay,t.datreg,t.id_tes
    ), payment_offsets AS (
        SELECT id_rigmoc_pay,id_tesdoc_ref,
          SUM(amount) OVER timeline - amount AS previous_paid, MAX(adjusted) OVER timeline AS adjusted
        FROM payment_history
        WINDOW timeline AS (PARTITION BY id_tesdoc_ref ORDER BY datreg,id_tes,id_rigmoc_pay ROWS UNBOUNDED PRECEDING)
    ), invoice_dues AS (
        SELECT p.id_tesdoc_ref,SUM(p.amount) AS total FROM gaz_001paymov p
        JOIN (SELECT DISTINCT ref FROM settled_invoice) refs ON refs.ref=p.id_tesdoc_ref
        WHERE p.id_rigmoc_doc>0 GROUP BY p.id_tesdoc_ref
    ) SELECT t.id_tes,t.datreg,t.caucon,t.descri,r.id_rig,r.codcon,c.descri AS account,
        gift.purpose_id AS gift,CASE WHEN gift.id IS NOT NULL THEN IF(gift.treasury=?,'Cassa','Banca') END AS gift_channel,COALESCE(part.award,ar.award) AS award,si.invoice,booking.activity,al.accounts,po.previous_paid,po.adjusted,du.total AS due_total,
        CASE WHEN sd.id IS NOT NULL THEN sd.area WHEN vm.kind='payment' THEN vm.area WHEN fee.id IS NOT NULL THEN 'A'
             WHEN l.debt_account=r.codcon THEN 'F' WHEN l.interest_account=r.codcon THEN 'D' END AS automatic_area,
        IF(r.darave='A',r.import,-r.import) AS flow
        FROM cash_entries x JOIN gaz_001tesmov t ON t.id_tes=x.id_tes JOIN gaz_001rigmoc r ON r.id_tes=x.id_tes
        LEFT JOIN shub_gift gift ON gift.entry_id=t.id_tes OR gift.reversal=t.id_tes
        LEFT JOIN shub_award_payment ap ON ap.entry_id=t.id_tes OR ap.reversal=t.id_tes
        LEFT JOIN shub_award_part part ON part.id=ap.part
        LEFT JOIN shub_award_return ar ON ar.entry_id=t.id_tes OR ar.reversal=t.id_tes
        LEFT JOIN settled_invoice si ON si.id_rigmoc_pay=r.id_rig
        LEFT JOIN payment_offsets po ON po.id_rigmoc_pay=r.id_rig AND po.id_tesdoc_ref=si.ref
        LEFT JOIN invoice_dues du ON du.id_tesdoc_ref=si.ref
        LEFT JOIN shub_booking booking ON booking.invoice=si.invoice
        LEFT JOIN account_lines al ON al.id_tes=si.invoice
        LEFT JOIN shub_volunteer_move vm ON vm.entry_id=t.id_tes OR vm.reversal=t.id_tes
        LEFT JOIN shub_staff_payment sp ON sp.entry_id=t.id_tes OR sp.reversal=t.id_tes
        LEFT JOIN shub_staff_due sd ON sd.id=sp.due_id
        LEFT JOIN shub_fee_receipt fee ON fee.entry_id=t.id_tes OR fee.reversal=t.id_tes
        LEFT JOIN shub_loan_move m ON m.entry_id=t.id_tes OR m.reversal=t.id_tes
        LEFT JOIN shub_loan l ON l.id=m.loan
        LEFT JOIN gaz_001clfoco c ON c.codice=r.codcon WHERE NOT $cashCode
        ORDER BY t.datreg,t.id_tes,r.id_rig",[$first,$end,$cash,$bank,$cash,$cash,$bank]);
    $liquidity=[];
    foreach([$year-2,$year-1,$year] as $y){
        $asOf=$y.'-12-31';
        $liquidity[$y]=rows("SELECT IF(r.codcon=?,'Cassa','Depositi bancari e postali') AS label,
            SUM(IF(r.darave='D',r.import,-r.import)) AS amount
            FROM gaz_001rigmoc r JOIN gaz_001tesmov t ON t.id_tes=r.id_tes
            WHERE t.datreg<=? AND NOT(t.datreg=? AND t.caucon='CHI') AND $cashCode GROUP BY label ORDER BY label",
            [$cash,$asOf,$asOf,$cash,$bank]);
    }
    require_once __DIR__.'/report_sources.php';
    $invoiceIds=array_values(array_unique(array_filter(array_column($lines,'invoice'))));
    $invoices=invoiceReportLines($invoiceIds);
    return ['invoices'=>$invoices,'issuer'=>trim($admin_aziend['ragso1'].' '.($admin_aziend['ragso2'] ?? '')),'tax_code'=>$admin_aziend['codfis'],'lines'=>$lines,'liquidity'=>$liquidity];
}
