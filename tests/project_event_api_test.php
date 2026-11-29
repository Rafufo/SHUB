<?php
/*
 * CulturaETS — project/event API test.
 * tenant CRUD/read where permitted, public only published fields, filters.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtApi.php');
require($M . '/CtProject.php');
require($M . '/CtEvent.php');
require($M . '/CtProjectEventApi.php');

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
$A = 990720;
foreach (array('ct_api_rate_counters') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE token_id IN (SELECT id FROM ct_api_tokens WHERE org_id=$A)");
}
foreach (array('ct_api_tokens', 'ct_events', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}

$p1 = CtProject::create($A, array('title' => 'Festival Pubblico', 'budget' => 10000, 'funder' => 'Regione', 'status' => 'ACTIVE', 'period_start' => '2025-06-01'))['id'];
$p2 = CtProject::create($A, array('title' => 'Progetto Interno', 'budget' => 5000, 'status' => 'PLANNED'))['id'];
$e1 = CtEvent::create($A, array('title' => 'Concerto', 'start_date' => '2025-07-01', 'cost' => 3000, 'revenue' => 4000))['id'];

// tokens: read token (projects.read+events.read), manage token
$readTok = CtApi::issueToken($A, 'reader', array('projects.read', 'events.read'), 1000)['token'];
$manageTok = CtApi::issueToken($A, 'manager', array('projects.manage', 'events.manage', 'projects.read'), 1000)['token'];
$noScopeTok = CtApi::issueToken($A, 'noscope', array('other.read'), 1000)['token'];

// --- Tenant read requires scope + returns full fields ---
$tp = CtProjectEventApi::listProjects($readTok);
check($tp['ok'] && $tp['total'] === 2, 'tenant lists all projects');
$hasBudget = false;
foreach ($tp['items'] as $it) {
    if (array_key_exists('budget', $it)) {
        $hasBudget = true;
    }
}
check($hasBudget, 'tenant projection includes internal fields (budget)');
check(CtProjectEventApi::listProjects($noScopeTok)['error']['code'] === 'insufficient_scope', 'read without scope denied');

// --- Publish toggle (manage scope) ---
check(CtProjectEventApi::setPublic($readTok, 'project', $p1, true)['error']['code'] === 'insufficient_scope', 'publish needs manage scope');
check(!empty(CtProjectEventApi::setPublic($manageTok, 'project', $p1, true)['ok']), 'project made public with manage scope');
CtProjectEventApi::setPublic($manageTok, 'event', $e1, true);

// --- Public projection: only public items + published fields ---
$pp = CtProjectEventApi::publicProjects($A);
check($pp['total'] === 1 && (int) $pp['items'][0]['id'] === $p1, 'public projects returns only the public one');
check(!array_key_exists('budget', $pp['items'][0]) && !array_key_exists('funder', $pp['items'][0]), 'public projection omits budget/funder');
check(array_key_exists('title', $pp['items'][0]) && array_key_exists('period_start', $pp['items'][0]), 'public projection includes published fields');

$pe = CtProjectEventApi::publicEvents($A);
check($pe['total'] === 1 && !array_key_exists('cost', $pe['items'][0]) && !array_key_exists('revenue', $pe['items'][0]), 'public events omit cost/revenue');

// non-public project excluded
$flat = json_encode($pp);
check(strpos($flat, 'Progetto Interno') === false, 'non-public project not exposed publicly');

// --- Filters ---
check(CtProjectEventApi::listProjects($readTok, array('status' => 'ACTIVE'))['total'] === 1, 'tenant status filter');
check(CtProjectEventApi::publicProjects($A, array('q' => 'Festival'))['total'] === 1, 'public text filter');
check(CtProjectEventApi::listEvents($readTok, array('date_from' => '2025-08-01'))['total'] === 0, 'event date filter');

// --- Bad token ---
check(CtProjectEventApi::listProjects('badtoken')['error']['status'] === 401, 'invalid token -> 401');

// cleanup
mysqli_query($db, "DELETE FROM ct_api_rate_counters WHERE token_id IN (SELECT id FROM ct_api_tokens WHERE org_id=$A)");
foreach (array('ct_api_tokens', 'ct_events', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}

echo ($failures === 0 ? "PROJECT/EVENT API TEST PASS\n" : "PROJECT/EVENT API TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
