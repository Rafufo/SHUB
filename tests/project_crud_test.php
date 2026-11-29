<?php
/*
 * CulturaETS — project CRUD test.
 * project tenant-scoped; status/period/responsible/budget; no duplicate existing project entity
 * (optional link to a GAzie commessa instead of a parallel accounting entity).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtProject.php');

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
$A = 990400;
$B = 990401;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $o");
}

// --- Create with all fields ---
$r = CtProject::create($A, array(
    'title' => 'Festival Cultura 2025',
    'description' => 'Rassegna estiva',
    'period_start' => '2025-06-01',
    'period_end' => '2025-09-30',
    'responsible' => 'Mario Rossi',
    'status' => 'ACTIVE',
    'budget' => 15000.50,
    'funder' => 'Fondazione X',
));
check($r['ok'] && $r['id'] > 0, 'project created');
$pid = $r['id'];
$p = CtProject::find($A, $pid);
check($p && $p['title'] === 'Festival Cultura 2025' && $p['status'] === 'ACTIVE', 'title/status persisted');
check($p['period_start'] === '2025-06-01' && $p['period_end'] === '2025-09-30', 'period persisted');
check($p['responsible'] === 'Mario Rossi' && (float) $p['budget'] === 15000.50, 'responsible/budget persisted');

// --- Validation ---
check(CtProject::create($A, array('title' => ''))['error'] === 'missing_title', 'missing title rejected');
check(CtProject::create($A, array('title' => 'X', 'status' => 'NOPE'))['error'] === 'invalid_status', 'invalid status rejected');
check(CtProject::create($A, array('title' => 'X', 'budget' => 'abc'))['error'] === 'invalid_budget', 'non-numeric budget rejected');
check(CtProject::create($A, array('title' => 'X', 'period_start' => '2025-13-40'))['error'] === 'invalid_date', 'invalid date rejected');
check(CtProject::create($A, array('title' => 'X', 'period_start' => '2025-09-01', 'period_end' => '2025-06-01'))['error'] === 'invalid_period', 'end-before-start rejected');

// --- Update + setStatus ---
check(CtProject::update($A, $pid, array('budget' => 20000, 'responsible' => 'Lucia Bianchi'))['ok'], 'project updated');
$p2 = CtProject::find($A, $pid);
check((float) $p2['budget'] === 20000.0 && $p2['responsible'] === 'Lucia Bianchi', 'update persisted');
check(CtProject::setStatus($A, $pid, 'CLOSED') && CtProject::find($A, $pid)['status'] === 'CLOSED', 'status transitioned to CLOSED');
check(CtProject::setStatus($A, $pid, 'BOGUS') === false, 'invalid status transition rejected');

// --- No duplicate accounting entity: optional link to a GAzie commessa ---
check(CtProject::find($A, $pid)['gazie_commessa_id'] === null, 'project has no commessa link by default (metadata only)');
check(CtProject::linkCommessa($A, $pid, 4321), 'project linked to an existing GAzie commessa');
check((int) CtProject::find($A, $pid)['gazie_commessa_id'] === 4321, 'commessa link reused (no parallel accounting entity created)');
check(CtProject::linkCommessa($A, $pid, null) && CtProject::find($A, $pid)['gazie_commessa_id'] === null, 'commessa link can be cleared');

// --- Tenant scoping ---
CtProject::create($B, array('title' => 'Progetto B'));
check(count(CtProject::listForOrg($A)) === 1 && count(CtProject::listForOrg($B)) === 1, 'projects listed per tenant');
check(CtProject::find($B, $pid) === null, 'cannot read another tenant project by id');
check(CtProject::update($B, $pid, array('title' => 'hijack'))['error'] === 'not_found', 'cannot update another tenant project');
check(CtProject::delete($B, $pid) === false, 'cannot delete another tenant project');

// --- Delete ---
check(CtProject::delete($A, $pid) === true && CtProject::find($A, $pid) === null, 'project deleted (tenant-scoped)');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $o");
}

echo ($failures === 0 ? "PROJECT CRUD TEST PASS\n" : "PROJECT CRUD TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
