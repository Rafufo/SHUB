<?php
/*
 * CulturaETS — project objectives test.
 * output/outcome/impact levels, project relationship, CRUD/audit.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtObjective.php');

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
$A = 990410;
$B = 990411;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_project_objectives WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_audit_log WHERE org_id = $o");
}
$projA = CtProject::create($A, array('title' => 'Progetto A'))['id'];
$projB = CtProject::create($B, array('title' => 'Progetto B'))['id'];

function auditCount($db, $org, $action)
{
    $r = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_audit_log WHERE org_id = $org AND action = '$action'"));
    return (int) $r[0];
}

// --- Create objectives at each level ---
$o1 = CtObjective::create($A, $projA, array('title' => 'Realizzare 10 laboratori', 'level' => 'OUTPUT', 'target_date' => '2025-12-31', 'weight' => 1.5), 'owner@a');
$o2 = CtObjective::create($A, $projA, array('title' => 'Aumentare partecipazione', 'level' => 'outcome'), 'owner@a');
$o3 = CtObjective::create($A, $projA, array('title' => 'Rigenerazione culturale', 'level' => 'IMPACT'), 'owner@a');
check($o1['ok'] && $o2['ok'] && $o3['ok'], 'objectives created at output/outcome/impact levels');
check(CtObjective::find($A, $o2['id'])['level'] === 'OUTCOME', 'level normalized to uppercase');

// --- Project relationship enforced ---
check(CtObjective::create($A, 999999, array('title' => 'X', 'level' => 'OUTPUT'))['error'] === 'project_not_found', 'objective requires an existing project in tenant');
check(CtObjective::create($A, $projB, array('title' => 'X', 'level' => 'OUTPUT'))['error'] === 'project_not_found', 'cannot attach to another tenant project');

// --- Validation ---
check(CtObjective::create($A, $projA, array('title' => '', 'level' => 'OUTPUT'))['error'] === 'missing_title', 'missing title rejected');
check(CtObjective::create($A, $projA, array('title' => 'X', 'level' => 'NOPE'))['error'] === 'invalid_level', 'invalid level rejected');
check(CtObjective::create($A, $projA, array('title' => 'X', 'level' => 'OUTPUT', 'weight' => 'zz'))['error'] === 'invalid_weight', 'invalid weight rejected');
check(CtObjective::create($A, $projA, array('title' => 'X', 'level' => 'OUTPUT', 'target_date' => '2025-99-99'))['error'] === 'invalid_date', 'invalid target date rejected');

// --- List + filter by level ---
check(count(CtObjective::listForProject($A, $projA)) === 3, 'all objectives listed for project');
check(count(CtObjective::listForProject($A, $projA, 'IMPACT')) === 1, 'objectives filterable by level');

// --- Update + audit ---
check(CtObjective::update($A, $o1['id'], array('title' => '20 laboratori', 'weight' => 2), 'owner@a')['ok'], 'objective updated');
check(CtObjective::find($A, $o1['id'])['title'] === '20 laboratori' && (float) CtObjective::find($A, $o1['id'])['weight'] === 2.0, 'update persisted');

// --- Tenant scoping ---
check(CtObjective::find($B, $o1['id']) === null, 'cannot read another tenant objective');
check(CtObjective::update($B, $o1['id'], array('title' => 'hijack'))['error'] === 'not_found', 'cannot update another tenant objective');

// --- Delete + audit ---
check(CtObjective::delete($A, $o3['id'], 'owner@a') === true && CtObjective::find($A, $o3['id']) === null, 'objective deleted');
check(CtObjective::delete($B, $o1['id']) === false, 'cannot delete another tenant objective');

// --- Audit trail recorded ---
check(auditCount($db, $A, 'objective.create') === 3, 'creates audited');
check(auditCount($db, $A, 'objective.update') === 1, 'update audited');
check(auditCount($db, $A, 'objective.delete') === 1, 'delete audited');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_project_objectives WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_audit_log WHERE org_id = $o");
}

echo ($failures === 0 ? "OBJECTIVE TEST PASS\n" : "OBJECTIVE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
