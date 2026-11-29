<?php
/*
 * CulturaETS — visura extraction + versioned snapshots test.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtVisura.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}
function ollamaReturning($json)
{
    return new CtOllamaClient(array('url' => 'http://ollama:11434'), function ($m, $u, $b, $c, $t) use ($json) {
        return array('response' => $json);
    });
}
function pdf($t)
{
    $p = tempnam(sys_get_temp_dir(), 'v') . '.pdf';
    file_put_contents($p, "%PDF-1.4\n" . $t . "\n%%EOF\n");
    return $p;
}

$db = CtDb::conn();
$CID = 990170;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    foreach (array('ct_visura_snapshots', 'ct_document_text', 'ct_document_versions', 'ct_documents') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = " . (int) $o['id']);
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Visura Org', $CID);

// --- First visura: extract specified fields when present ---
$json1 = '{"denominazione":"Ente Alfa APS","rea":"BA-123456","codice_fiscale":"01234567897","natura_giuridica":"associazione","sede":"Bari","data":"2024-03-01"}';
$r1 = CtVisura::ingest($org, pdf('visura 1'), 'visura1.pdf', 'u', ollamaReturning($json1));
check($r1['ok'] && $r1['version_id'] > 0 && $r1['snapshot_id'] > 0, 'first visura ingested (snapshot 1)');
check($r1['data']['rea'] === 'BA-123456' && $r1['data']['codice_fiscale'] === '01234567897', 'extracted specified fields present');

// missing field stays null
$json1b = '{"denominazione":"Ente Alfa APS","rea":null,"codice_fiscale":"01234567897"}';
$rmiss = CtVisura::ingest($org, pdf('visura miss'), 'vmiss.pdf', 'u', ollamaReturning($json1b));
check($rmiss['data']['rea'] === null && $rmiss['data']['data'] === null, 'missing fields stay null');

// --- Raw source retained (document version file exists) ---
$vrow = mysqli_fetch_assoc(mysqli_query($db, "SELECT stored_path FROM ct_document_versions WHERE id = " . (int) $r1['version_id']));
check($vrow && is_file($vrow['stored_path']), 'raw visura file retained on disk');

// --- Multiple visure produce versioned snapshots ---
$json2 = '{"denominazione":"Ente Alfa APS","rea":"BA-123456","codice_fiscale":"01234567897","sede":"Bari","data":"2025-06-01"}';
$r2 = CtVisura::ingest($org, pdf('visura 2'), 'visura2.pdf', 'u', ollamaReturning($json2));
$snaps = CtVisura::snapshots($org);
check(count($snaps) === 3, 'three versioned snapshots');
check($snaps[0]['snapshot_no'] === 3 && $snaps[2]['snapshot_no'] === 1, 'snapshot numbers versioned');

// --- Latest confirmed default ---
check(CtVisura::latestConfirmed($org) === null, 'no confirmed snapshot yet (default none)');
CtVisura::confirm($r1['snapshot_id']);
check(CtVisura::latestConfirmed($org)['snapshot_no'] === 1, 'latest confirmed is snapshot 1');
CtVisura::confirm($r2['snapshot_id']);
$latest = CtVisura::latestConfirmed($org);
check($latest['snapshot_no'] === 3 && $latest['data']['data'] === '2025-06-01', 'latest confirmed default is newest confirmed (snapshot 3)');

// cleanup
foreach (array('ct_visura_snapshots', 'ct_document_text', 'ct_document_versions', 'ct_documents') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $org");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");
$sd = realpath(__DIR__ . '/../vendor/gazie/modules/culturets/classes/../../../../..') . '/storage/organization/' . $org;
if (is_dir($sd)) {
    exec('rm -rf ' . escapeshellarg($sd));
}

echo ($failures === 0 ? "VISURA TEST PASS\n" : "VISURA TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
