<?php
/*
 * CulturaETS — configurable public portal test.
 * public profile uses approved fields, sections configurable, no private data.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtProject.php');
require($M . '/CtEvent.php');
require($M . '/CtApi.php');
require($M . '/CtProjectEventApi.php');
require($M . '/CtPublicPortal.php');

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
$CID = 99981;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_portal_config', 'ct_events', 'ct_projects', 'ct_api_tokens') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Ente Cultura', $CID);

// public + private data
$pubProj = CtProject::create($A, array('title' => 'Festival', 'budget' => 9999, 'is_public' => 0))['id'];
$db->query("UPDATE ct_projects SET is_public=1 WHERE id=$pubProj");
CtProject::create($A, array('title' => 'Interno', 'budget' => 5000));
$ev = CtEvent::create($A, array('title' => 'Concerto', 'start_date' => '2025-07-01', 'cost' => 3000))['id'];
$db->query("UPDATE ct_events SET is_public=1 WHERE id=$ev");

// --- Configure: approved profile fields + selected sections ---
$cfg = CtPublicPortal::configure($A, array(
    'sections' => array('PROFILE', 'PROJECTS', 'ZZZ'), // ZZZ dropped
    'profile' => array('name' => 'Ente Cultura', 'description' => 'Promozione culturale', 'website' => 'https://ente.example', 'iban' => 'IT00X', 'internal_note' => 'segreto'),
));
check($cfg['ok'], 'portal configured');
$stored = CtPublicPortal::config($A);
check($stored['sections'] === array('PROFILE', 'PROJECTS'), 'invalid section (ZZZ) dropped');
check(isset($stored['profile']['name']) && isset($stored['profile']['website']), 'approved profile fields kept');
check(!isset($stored['profile']['iban']) && !isset($stored['profile']['internal_note']), 'non-approved profile fields dropped (no private data)');

// --- Assemble portal: only enabled sections ---
$portal = CtPublicPortal::portal($A);
check(isset($portal['profile']) && isset($portal['projects']), 'enabled sections present');
check(!isset($portal['events']) && !isset($portal['patrimony']), 'disabled sections absent');
check($portal['profile']['name'] === 'Ente Cultura', 'profile uses approved fields');

// --- Projects section is the public projection (no budget, only public items) ---
check($portal['projects']['total'] === 1, 'only the public project appears');
$flat = json_encode($portal);
check(strpos($flat, '9999') === false && strpos($flat, 'budget') === false, 'no budget/private data in portal');
check(strpos($flat, 'Interno') === false && strpos($flat, 'segreto') === false && strpos($flat, 'IT00X') === false, 'no private project or private profile fields leaked');

// --- Reconfigure to enable all sections ---
CtPublicPortal::configure($A, array('sections' => array('PROFILE', 'PROJECTS', 'EVENTS', 'PATRIMONY'), 'profile' => array('name' => 'Ente Cultura')));
$portal2 = CtPublicPortal::portal($A);
check(isset($portal2['events']) && $portal2['events']['total'] === 1, 'events section enabled shows public event');
check(isset($portal2['patrimony']['museum_records']) && isset($portal2['patrimony']['archive']), 'patrimony section assembled');
check(strpos(json_encode($portal2['events']), 'cost') === false, 'public events omit cost');

// --- No config -> empty portal ---
$B = CtOrganization::create('Vuoto', 99980);
$empty = CtPublicPortal::portal($B);
check($empty['sections'] === array() && !isset($empty['profile']), 'unconfigured portal exposes nothing');
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $B");

// cleanup
foreach (array('ct_portal_config', 'ct_events', 'ct_projects', 'ct_api_tokens') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "PUBLIC PORTAL TEST PASS\n" : "PUBLIC PORTAL TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
