<?php
/*
 * CulturaETS — open-data export + API discovery test.
 * JSON/CSV export for allowed datasets, rights/visibility gate, machine-readable discovery.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtProject.php');
require($M . '/CtApi.php');
require($M . '/CtProjectEventApi.php');
require($M . '/CtMuseumArchiveApi.php');
require($M . '/CtOpenData.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

$db = CtDb::conn();
$CID = 99979;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = " . (int) $o['id']);
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$A = CtOrganization::create('Ente', $CID);

$pub = CtProject::create($A, array('title' => 'Festival, con virgola', 'budget' => 8888, 'status' => 'ACTIVE', 'period_start' => '2025-06-01'))['id'];
$db->query("UPDATE ct_projects SET is_public=1 WHERE id=$pub");
CtProject::create($A, array('title' => 'Interno', 'budget' => 5000));

// --- JSON export (public projection only) ---
$json = CtOpenData::export($A, 'projects', 'json');
check($json['ok'] && $json['format'] === 'json' && $json['count'] === 1, 'JSON export returns only public projects');
$decoded = json_decode($json['content'], true);
check($decoded[0]['title'] === 'Festival, con virgola', 'JSON content correct');
check(strpos($json['content'], '8888') === false && strpos($json['content'], 'budget') === false, 'rights/visibility gate: no private fields exported');
check(strpos($json['content'], 'Interno') === false, 'non-public project not exported');

// --- CSV export ---
$csv = CtOpenData::export($A, 'projects', 'csv');
check($csv['ok'] && $csv['format'] === 'csv' && $csv['mime'] === 'text/csv', 'CSV export produced');
$lines = explode("\n", trim($csv['content']));
check(strpos($lines[0], 'title') !== false && strpos($lines[0], 'status') !== false, 'CSV has a header row');
check(strpos($lines[1], '"Festival, con virgola"') !== false, 'CSV quotes fields containing commas');
check(count($lines) === 2, 'CSV has header + one public row');

// --- Validation ---
check(CtOpenData::export($A, 'secret_dataset', 'json')['error'] === 'unknown_dataset', 'unknown dataset rejected');
check(CtOpenData::export($A, 'projects', 'xml')['error'] === 'unknown_format', 'unknown format rejected');

// --- Empty dataset ---
$em = CtOpenData::export($A, 'events', 'csv');
check($em['ok'] && $em['count'] === 0 && $em['content'] === '', 'empty dataset -> empty CSV');

// --- Discovery (machine-readable) ---
$disc = CtOpenData::discovery($A);
check(isset($disc['api']['version']) && is_array($disc['datasets']), 'discovery lists API + datasets');
$names = array_map(function ($d) { return $d['name']; }, $disc['datasets']);
check(in_array('projects', $names, true) && in_array('museum_assets', $names, true) && in_array('archive', $names, true), 'discovery advertises all allowed datasets');
check(in_array('json', $disc['datasets'][0]['formats'], true) && in_array('csv', $disc['datasets'][0]['formats'], true), 'discovery advertises JSON+CSV formats');
check(json_encode($disc) !== false, 'discovery document is JSON-serializable (machine-readable)');

// cleanup
mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "EXPORT TEST PASS\n" : "EXPORT TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
