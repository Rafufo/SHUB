<?php
/*
 * CulturaETS — indicator test.
 * type/category/unit/baseline/target/direction/method/source/weight, validation edge cases.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtIndicator.php');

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
$A = 990420;
$B = 990421;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_indicators WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_project_objectives WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $o");
}
$projA = CtProject::create($A, array('title' => 'Progetto A'))['id'];
$projB = CtProject::create($B, array('title' => 'Progetto B'))['id'];
$objA = CtObjective::create($A, $projA, array('title' => 'Obiettivo', 'level' => 'OUTCOME'))['id'];
$objB = CtObjective::create($B, $projB, array('title' => 'Obiettivo B', 'level' => 'OUTCOME'))['id'];

// --- Full indicator with all fields (HIGHER_IS_BETTER, point target) ---
$r = CtIndicator::create($A, $projA, array(
    'objective_id' => $objA,
    'name' => 'Partecipanti',
    'type' => 'OUTCOME',
    'category' => 'Partecipazione',
    'unit' => 'persone',
    'baseline_value' => 100,
    'baseline_date' => '2025-01-01',
    'target_value' => 500,
    'target_date' => '2025-12-31',
    'direction' => 'HIGHER_IS_BETTER',
    'calculation_method' => 'conteggio biglietti',
    'source' => 'biglietteria',
    'collection_method' => 'estrazione mensile',
    'frequency' => 'mensile',
    'owner' => 'staff@a',
    'weight' => 2.0,
    'confidence_rule' => 'alta se >90% coperto',
));
check($r['ok'] && $r['id'] > 0, 'indicator created with all fields');
$ind = CtIndicator::find($A, $r['id']);
check((float) $ind['baseline_value'] === 100.0 && (float) $ind['target_value'] === 500.0, 'baseline/target persisted');
check($ind['type'] === 'OUTCOME' && $ind['direction'] === 'HIGHER_IS_BETTER' && $ind['unit'] === 'persone', 'type/direction/unit persisted');
check($ind['source'] === 'biglietteria' && (float) $ind['weight'] === 2.0, 'source/weight persisted');
check((int) $ind['objective_id'] === $objA, 'linked to objective');

// --- TARGET_RANGE indicator ---
$rr = CtIndicator::create($A, $projA, array(
    'name' => 'Occupazione sala', 'type' => 'OUTPUT', 'direction' => 'TARGET_RANGE',
    'target_min' => 60, 'target_max' => 90, 'unit' => '%',
));
check($rr['ok'], 'range indicator created');
$indR = CtIndicator::find($A, $rr['id']);
check((float) $indR['target_min'] === 60.0 && (float) $indR['target_max'] === 90.0 && $indR['target_value'] === null, 'range bounds stored, point target null');

// --- Validation edge cases ---
check(CtIndicator::create($A, $projA, array('name' => '', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 1))['error'] === 'missing_name', 'missing name rejected');
check(CtIndicator::create($A, $projA, array('name' => 'X', 'type' => 'ZZ', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 1))['error'] === 'invalid_type', 'invalid type rejected');
check(CtIndicator::create($A, $projA, array('name' => 'X', 'type' => 'OUTPUT', 'direction' => 'ZZ', 'target_value' => 1))['error'] === 'invalid_direction', 'invalid direction rejected');
check(CtIndicator::create($A, $projA, array('name' => 'X', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER'))['error'] === 'target_required', 'non-range requires a target value');
check(CtIndicator::create($A, $projA, array('name' => 'X', 'type' => 'OUTPUT', 'direction' => 'TARGET_RANGE', 'target_min' => 10))['error'] === 'range_bounds_required', 'range requires both bounds');
check(CtIndicator::create($A, $projA, array('name' => 'X', 'type' => 'OUTPUT', 'direction' => 'TARGET_RANGE', 'target_min' => 90, 'target_max' => 10))['error'] === 'invalid_range', 'range min>max rejected');
check(CtIndicator::create($A, $projA, array('name' => 'X', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 'abc'))['error'] === 'invalid_number', 'non-numeric target rejected');
check(CtIndicator::create($A, $projA, array('name' => 'X', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 1, 'baseline_date' => '2025-13-01'))['error'] === 'invalid_date', 'invalid date rejected');
check(CtIndicator::create($A, $projA, array('name' => 'X', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 1, 'weight' => -3))['error'] === 'invalid_weight', 'negative weight rejected');

// --- Project/tenant relationship edge cases ---
check(CtIndicator::create($A, 999999, array('name' => 'X', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 1))['error'] === 'project_not_found', 'indicator requires existing project');
check(CtIndicator::create($A, $projA, array('name' => 'X', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 1, 'objective_id' => $objB))['error'] === 'objective_mismatch', 'objective from another project rejected');

// --- Update + tenant scoping ---
check(CtIndicator::update($A, $r['id'], array('target_value' => 600))['ok'] && (float) CtIndicator::find($A, $r['id'])['target_value'] === 600.0, 'indicator updated');
check(CtIndicator::update($A, $r['id'], array('direction' => 'TARGET_RANGE', 'target_min' => 50, 'target_max' => 40))['error'] === 'invalid_range', 'update re-validates range');
check(CtIndicator::find($B, $r['id']) === null, 'cannot read another tenant indicator');
check(count(CtIndicator::listForProject($A, $projA)) === 2, 'indicators listed per project/tenant');

// --- Delete ---
check(CtIndicator::delete($A, $rr['id']) === true && CtIndicator::find($A, $rr['id']) === null, 'indicator deleted');
check(CtIndicator::delete($B, $r['id']) === false, 'cannot delete another tenant indicator');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_indicators WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_project_objectives WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $o");
}

echo ($failures === 0 ? "INDICATOR TEST PASS\n" : "INDICATOR TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
