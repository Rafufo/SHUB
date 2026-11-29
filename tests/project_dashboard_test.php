<?php
/*
 * CulturaETS — project dashboard feature test.
 * progress/economy/people/output/outcome/impact/evidence/alerts, real data, missing-data states.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtProjectDashboard.php');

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
$A = 990470;
foreach (array('ct_measurements', 'ct_events', 'ct_indicators', 'ct_project_objectives', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
$proj = CtProject::create($A, array('title' => 'Progetto Cultura', 'budget' => 10000, 'status' => 'ACTIVE'))['id'];
CtObjective::create($A, $proj, array('title' => 'Output obj', 'level' => 'OUTPUT'));
CtObjective::create($A, $proj, array('title' => 'Outcome obj', 'level' => 'OUTCOME'));

// Indicator WITH measurement (progress computable)
$indOut = CtIndicator::create($A, $proj, array('name' => 'Laboratori', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'baseline_value' => 0, 'target_value' => 10))['id'];
CtMeasurement::record($A, $indOut, array('measured_at' => '2025-06-01', 'value' => 5, 'evidence_document_version_id' => 4242));
// Indicator WITHOUT measurement (missing-data state)
$indOutcome = CtIndicator::create($A, $proj, array('name' => 'Soddisfazione', 'type' => 'OUTCOME', 'direction' => 'HIGHER_IS_BETTER', 'baseline_value' => 0, 'target_value' => 100))['id'];

// Events (people + economy) — cost over budget to trigger alert
CtEvent::create($A, array('title' => 'E1', 'start_date' => '2025-06-01', 'project_id' => $proj, 'capacity' => 100, 'actual_participants' => 80, 'first_time' => 60, 'local_participants' => 50, 'cost' => 7000, 'revenue' => 3000));
CtEvent::create($A, array('title' => 'E2', 'start_date' => '2025-07-01', 'project_id' => $proj, 'capacity' => 50, 'actual_participants' => 40, 'first_time' => 10, 'local_participants' => 20, 'cost' => 6000, 'revenue' => 2000));

$d = CtProjectDashboard::build($A, $proj);
check($d !== null && $d['project']['title'] === 'Progetto Cultura', 'dashboard built for project');

// --- Progress (real data) ---
$progByInd = array();
foreach ($d['progress'] as $p) {
    $progByInd[$p['indicator_id']] = $p;
}
check($progByInd[$indOut]['has_data'] === true && $progByInd[$indOut]['progress'] === 0.5, 'indicator progress from latest measurement (5 -> 0.5 of target 10)');
check($progByInd[$indOutcome]['has_data'] === false && $progByInd[$indOutcome]['progress'] === null, 'missing-data indicator has null progress (not fake 0)');
check($d['progress_by_level']['OUTPUT']['avg_progress'] === 0.5 && $d['progress_by_level']['OUTCOME']['avg_progress'] === null, 'per-level progress only over measured indicators');

// --- Economy ---
check($d['economy']['budget'] === 10000.0 && $d['economy']['total_cost'] === 13000.0 && $d['economy']['total_revenue'] === 5000.0, 'economy sums cost/revenue vs budget');
check($d['economy']['balance'] === -8000.0 && $d['economy']['budget_used_rate'] === 1.3, 'balance + budget usage computed');

// --- People (audience aggregates, correct denominators) ---
check($d['people']['totals']['attendees'] === 120 && $d['people']['occupation_rate']['value'] === 0.8, 'people aggregate: 120 attendees, occupation 120/150');
check($d['people']['new_audience_rate']['value'] === round(70 / 120, 4), 'new-audience aggregate from summed totals');

// --- Levels (objectives + indicators counts) ---
check($d['levels']['objectives']['OUTPUT'] === 1 && $d['levels']['objectives']['OUTCOME'] === 1, 'objective level counts');
check($d['levels']['indicators']['OUTPUT'] === 1 && $d['levels']['indicators']['OUTCOME'] === 1, 'indicator level counts');

// --- Evidence coverage ---
check($d['evidence']['measurements'] === 1 && $d['evidence']['with_evidence'] === 1 && $d['evidence']['coverage'] === 1.0, 'evidence coverage from real measurements');

// --- Alerts (missing data + budget) ---
$alertTypes = array_map(function ($a) { return $a['type']; }, $d['alerts']);
check(in_array('indicator_no_measurement', $alertTypes, true), 'alert for indicator without measurement');
check(in_array('budget_exceeded', $alertTypes, true), 'alert for budget exceeded');

// --- Empty project: missing-data states, no crash, no fake numbers ---
$empty = CtProject::create($A, array('title' => 'Vuoto'))['id'];
$de = CtProjectDashboard::build($A, $empty);
check($de['economy']['budget'] === null && $de['people']['totals']['attendees'] === 0, 'empty project: null budget, zero people');
$emptyAlerts = array_map(function ($a) { return $a['type']; }, $de['alerts']);
check(in_array('no_events', $emptyAlerts, true), 'empty project raises no-events alert');

// --- Tenant safety ---
check(CtProjectDashboard::build(999999, $proj) === null, 'cannot build dashboard for a project outside the tenant');

// cleanup
foreach (array('ct_measurements', 'ct_events', 'ct_indicators', 'ct_project_objectives', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}

echo ($failures === 0 ? "PROJECT DASHBOARD TEST PASS\n" : "PROJECT DASHBOARD TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
