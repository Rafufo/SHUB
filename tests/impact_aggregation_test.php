<?php
/*
 * CulturaETS — organization-level cultural impact aggregation test.
 * event->project->organization, correct denominators, period filter.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtImpactAggregation.php');
require_once($M . '/CtEvent.php');
require_once($M . '/CtMeasurement.php');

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
$A = 990640;
foreach (array('ct_measurements', 'ct_events', 'ct_indicators', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
$p1 = CtProject::create($A, array('title' => 'P1'))['id'];
$p2 = CtProject::create($A, array('title' => 'P2'))['id'];

// Events -> projects (with differing denominators to prove correct aggregation)
CtEvent::create($A, array('title' => 'E1', 'start_date' => '2025-03-01', 'project_id' => $p1, 'capacity' => 100, 'actual_participants' => 80, 'first_time' => 60, 'local_participants' => 50));
CtEvent::create($A, array('title' => 'E2', 'start_date' => '2025-09-01', 'project_id' => $p2, 'capacity' => 400, 'actual_participants' => 40, 'first_time' => 10, 'local_participants' => 20));

// Indicators + measurements (project 1)
$ind1 = CtIndicator::create($A, $p1, array('name' => 'Lab', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'baseline_value' => 0, 'target_value' => 10))['id'];
CtMeasurement::record($A, $ind1, array('measured_at' => '2025-03-15', 'value' => 5));
$ind2 = CtIndicator::create($A, $p1, array('name' => 'Outcome', 'type' => 'OUTCOME', 'direction' => 'HIGHER_IS_BETTER', 'baseline_value' => 0, 'target_value' => 100))['id'];
CtMeasurement::record($A, $ind2, array('measured_at' => '2025-03-20', 'value' => 50));

// --- Org-wide rollup ---
$imp = CtImpactAggregation::organizationImpact($A);
check($imp['projects'] === 2 && $imp['events'] === 2, 'org rolls up 2 projects / 2 events');
check($imp['audience']['totals']['attendees'] === 120, 'org attendees = 120 (event->org)');
// occupation = 120/500 = 0.24 ; NOT mean of (0.8, 0.1)=0.45
check($imp['audience']['occupation_rate'] === CtFormula::occupationRate(120, 500)['value'], 'occupation uses summed denominators (120/500), not mean of rates');

// --- Per-project (event->project) ---
$byPid = array();
foreach ($imp['by_project'] as $bp) {
    $byPid[$bp['project_id']] = $bp;
}
check($byPid[$p1]['attendees'] === 80 && $byPid[$p2]['attendees'] === 40, 'per-project attendees rolled from events');
check($byPid[$p1]['avg_indicator_progress'] === round((0.5 + 0.5) / 2, 4), 'per-project indicator progress averaged (0.5 & 0.5)');
check($byPid[$p2]['avg_indicator_progress'] === null, 'project without indicators -> null progress');

// --- Indicators by level ---
check($imp['indicators_by_level']['OUTPUT']['avg_progress'] === 0.5 && $imp['indicators_by_level']['OUTCOME']['avg_progress'] === 0.5, 'indicator progress rolled up by level');
check($imp['indicators_by_level']['IMPACT']['measured'] === 0, 'no IMPACT indicators measured');

// --- Period filter ---
$firstHalf = CtImpactAggregation::organizationImpact($A, array('date_from' => '2025-01-01', 'date_to' => '2025-06-30'));
check($firstHalf['events'] === 1 && $firstHalf['audience']['totals']['attendees'] === 80, 'period filter restricts events (only E1)');
// measurement in March still counts in first-half indicator rollup
check($firstHalf['indicators_by_level']['OUTPUT']['avg_progress'] === 0.5, 'in-period measurement counts for indicator rollup');
$late = CtImpactAggregation::organizationImpact($A, array('date_from' => '2025-10-01', 'date_to' => '2025-12-31'));
check($late['events'] === 0 && $late['indicators_by_level']['OUTPUT']['measured'] === 0, 'out-of-period: no events, no measurements');

// cleanup
foreach (array('ct_measurements', 'ct_events', 'ct_indicators', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}

echo ($failures === 0 ? "IMPACT AGGREGATION TEST PASS\n" : "IMPACT AGGREGATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
