<?php
function fiveMilleLedger($a) {
    global $admin_aziend;
    $cash=(int)$admin_aziend['cassa_'];
    $bank=(int)$admin_aziend['masban'];
    $begin=feeDate($a['from']);
    $end=feeDate($a['to']);
    $credits=($a['kind']==='credits');
    $direction=$credits?'D':'A';
    $opposite=$credits?'A':'D';
    // A mixed cash entry cannot identify a single external receipt/payment reliably.
    $treasury="(r.codcon=? OR (r.codcon DIV 1000000=? AND MOD(r.codcon,1000000)>0))";
    $select=$credits?"r.darave='D' AND r.codcon DIV 1000000=? AND MOD(r.codcon,1000000)>0":"r.darave='D' AND NOT $treasury";
    $params=[$begin,$end,$cash,$bank,$direction,$direction,$credits?$bank:$cash];
    if(!$credits)$params[]=$bank;
    $movements=rows("WITH money AS (
        SELECT r.id_tes,COUNT(*) AS legs,MIN(r.darave) AS lo,MAX(r.darave) AS hi,
          MIN(r.codcon) AS account,SUM(r.import) AS liquid
        FROM gaz_001rigmoc r JOIN gaz_001tesmov t ON t.id_tes=r.id_tes
        WHERE t.datreg BETWEEN ? AND ? AND t.caucon NOT IN ('CHI','APE','GIR','RCF','SRF') AND $treasury
        GROUP BY r.id_tes HAVING MIN(r.darave)=? AND MAX(r.darave)=?
    ) SELECT r.id_rig AS line_id,t.id_tes AS entry,t.datreg AS day,t.descri AS label,
        r.import AS amount,r.codcon AS account,t.numdoc AS document,
        (m.legs=1 AND m.account DIV 1000000=$bank) AS bank_payment
        FROM money m JOIN gaz_001tesmov t ON t.id_tes=m.id_tes JOIN gaz_001rigmoc r ON r.id_tes=m.id_tes
        WHERE $select AND r.import>0
        AND NOT EXISTS(SELECT 1 FROM gaz_001rigmoc other
          WHERE other.id_tes=t.id_tes AND other.codcon<>$cash
          AND NOT(other.codcon DIV 1000000=$bank AND MOD(other.codcon,1000000)>0) AND other.darave<>'$opposite')
        AND NOT EXISTS(SELECT 1 FROM shub_award_payment ap WHERE ap.reversal IS NOT NULL AND (ap.entry_id=t.id_tes OR ap.reversal=t.id_tes))
        AND NOT EXISTS(SELECT 1 FROM shub_staff_payment sp WHERE sp.reversal IS NOT NULL AND (sp.entry_id=t.id_tes OR sp.reversal=t.id_tes))
        AND NOT EXISTS(SELECT 1 FROM shub_volunteer_move vm WHERE vm.reversal IS NOT NULL AND (vm.entry_id=t.id_tes OR vm.reversal=t.id_tes))
        ORDER BY t.datreg DESC,r.id_rig DESC",$params);
    if(!$credits){
        $mapping=[];foreach(projectPaymentSources() as $r)$mapping[$r['entry']][]=['kind'=>$r['kind'],'source_key'=>$r['source_key']];
        $assigned=array_column(rows('SELECT DISTINCT doc FROM shub_award_cost WHERE withdrawn_by IS NULL'),'doc');
        foreach($movements as &$m){
            $m['source_keys']=$mapping[$m['entry']]??[];$m['other_funding']=false;
            foreach($m['source_keys'] as $s)if($s['kind']==='invoice'&&in_array($s['source_key'],$assigned))$m['other_funding']=true;
            if(count($m['source_keys'])===1 && $m['source_keys'][0]['kind']==='invoice' && $m['bank_payment']){
                $source=one(grantCostSources().' AND d.id_tes=?',[(int)$m['source_keys'][0]['source_key']]);
                $doc=$source?sourceDoc($source['id_tes']):null;
                if($doc && comparableInvoicePayment($source,$doc,referenceFor($doc))===(int)$m['entry'])
                    $m['shared_invoice']=['key'=>(string)$source['id_tes'],'amount'=>$source['base_net'],'legacy'=>$source['allocated']];
            }
        }unset($m);
    }
    return ['rows'=>$movements,'issuer'=>[
        'name'=>trim($admin_aziend['ragso1'].' '.($admin_aziend['ragso2'] ?? '')),
        'tax'=>$admin_aziend['codfis'],'city'=>$admin_aziend['citspe'],'province'=>$admin_aziend['prospe'],
        'street'=>$admin_aziend['indspe'],'zip'=>$admin_aziend['capspe'],'phone'=>$admin_aziend['telefo'] ?? '',
        'email'=>$admin_aziend['e_mail'] ?? '','pec'=>$admin_aziend['pec_email'] ?? '']];
}
