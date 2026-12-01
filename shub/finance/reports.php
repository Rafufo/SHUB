<?php
function annualAccrual($a) {
    global $admin_aziend;
    $year=(int)$a['year'];
    checkInput($year>=2026 && $year<=9998,'Esercizio non valido.');
    $reports=[];
    foreach([$year,$year-1] as $y){
        $start=$y.'-01-01';$end=$y.'-12-31';
        $reports[$y]=[
            'balances'=>rows("SELECT r.codcon AS account,c.descri AS label,
                SUM(IF(r.darave='D',r.import,-r.import)) AS amount
                FROM gaz_001rigmoc r JOIN gaz_001tesmov t ON t.id_tes=r.id_tes
                LEFT JOIN gaz_001clfoco c ON c.codice=r.codcon
                WHERE t.datreg<=? AND r.codcon DIV 100000000 NOT IN (3,4)
                AND NOT(t.datreg=? AND t.caucon='CHI')
                GROUP BY r.codcon,c.descri HAVING SUM(IF(r.darave='D',r.import,-r.import))<>0 ORDER BY r.codcon",[$end,$end]),
            'flows'=>rows("SELECT r.codcon AS account,c.descri AS label,t.caucon AS cause,
                t.id_tes AS entry,r.id_rig AS line,t.datreg AS day,IF(r.darave='D',r.import,-r.import) AS amount
                FROM gaz_001rigmoc r JOIN gaz_001tesmov t ON t.id_tes=r.id_tes
                LEFT JOIN gaz_001clfoco c ON c.codice=r.codcon
                WHERE t.datreg BETWEEN ? AND ? AND t.caucon NOT IN ('CHI','APE')
                AND r.codcon DIV 100000000 IN (3,4) AND r.import<>0
                ORDER BY r.codcon,t.caucon,t.datreg,t.id_tes,r.id_rig",[$start,$end]),
            'unbalanced'=>rows("SELECT t.id_tes AS entry FROM gaz_001tesmov t
                LEFT JOIN gaz_001rigmoc r ON r.id_tes=t.id_tes
                WHERE t.datreg BETWEEN ? AND ? AND t.caucon NOT IN ('CHI','APE')
                GROUP BY t.id_tes HAVING COUNT(r.id_rig)<2 OR SUM(IF(r.darave='D',r.import,-r.import))<>0
                ORDER BY t.id_tes LIMIT 100",[$start,$end]),
        ];
    }
    return ['reports'=>$reports,'issuer'=>trim($admin_aziend['ragso1'].' '.($admin_aziend['ragso2'] ?? '')),
            'tax_code'=>$admin_aziend['codfis'],'cash_account'=>$admin_aziend['cassa_'],'bank_prefix'=>$admin_aziend['masban']];
}

function bookReport($a) {
    $start=feeDate($a['from']);
    $end=feeDate($a['to']);
    checkInput($start <= $end,'Periodo non valido.');
    if ($a['report']==='balance') {
        return rows("SELECT r.codcon,c.descri,
            SUM(IF(t.datreg < ?,IF(r.darave='D',r.import,-r.import),0)) AS opening,
            SUM(IF(t.datreg >= ? AND r.darave='D',r.import,0)) AS debit,
            SUM(IF(t.datreg >= ? AND r.darave='A',r.import,0)) AS credit
            FROM gaz_001rigmoc r JOIN gaz_001tesmov t ON t.id_tes=r.id_tes
            LEFT JOIN gaz_001clfoco c ON c.codice=r.codcon WHERE t.datreg<=?
            AND NOT(t.caucon='CHI' AND (t.datreg=? OR r.codcon DIV 100000000 IN (3,4)))
            GROUP BY r.codcon,c.descri ORDER BY r.codcon",[$start,$start,$start,$end,$end]);
    }
    if ($a['report']==='journal') {
        return rows("SELECT t.datreg,t.id_tes,t.caucon,t.descri,t.numdoc,r.codcon,c.descri AS account,
            IF(r.darave='D',r.import,0) AS debit,IF(r.darave='A',r.import,0) AS credit
            FROM gaz_001tesmov t JOIN gaz_001rigmoc r ON r.id_tes=t.id_tes
            LEFT JOIN gaz_001clfoco c ON c.codice=r.codcon WHERE t.datreg BETWEEN ? AND ?
            ORDER BY t.datreg,t.id_tes,r.id_rig",[$start,$end]);
    }
    checkInput($a['report']==='vat','Prospetto sconosciuto.');
    return rows("SELECT t.datreg,t.regiva,t.seziva,t.protoc,t.numdoc,t.id_tes,c.descri AS partner,
        v.codiva,v.periva,CASE t.operat WHEN 1 THEN v.imponi WHEN 2 THEN -v.imponi ELSE 0 END AS base,
        CASE t.operat WHEN 1 THEN v.impost WHEN 2 THEN -v.impost ELSE 0 END AS tax
        FROM gaz_001tesmov t JOIN gaz_001rigmoi v ON v.id_tes=t.id_tes
        LEFT JOIN gaz_001clfoco c ON c.codice=t.clfoco WHERE t.datreg BETWEEN ? AND ?
        ORDER BY t.regiva,t.seziva,t.datreg,t.protoc,t.id_tes,v.id_rig",[$start,$end]);
}
