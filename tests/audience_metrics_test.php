<?php
/*
 * CulturaETS — participant aggregate metrics test.
 * first-time/returning/local aggregates, no unnecessary PII, denominators persisted/derivable.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtEvent.php');
require($M . '/CtAudienceMetrics.php');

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
$A = 990450;
$B = 990451;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_events WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $o");
}
$projA = CtProject::create($A, array('title' => 'Progetto A'))['id'];

// Event 1: capacity 100, attendees 80, first_time 60, returning 20, local 50
$e1 = CtEvent::create($A, array('title' => 'E1', 'start_date' => '2025-01-10', 'project_id' => $projA,
    'capacity' => 100, 'actual_participants' => 80, 'first_time' => 60, 'returning' => 20, 'local_participants' => 50, 'cost' => 800))['id'];
// Event 2: capacity 300, attendees 20, first_time 5, returning 15, local 10
$e2 = CtEvent::create($A, array('title' => 'E2', 'start_date' => '2025-02-10', 'project_id' => $projA,
    'capacity' => 300, 'actual_participants' => 20, 'first_time' => 5, 'returning' => 15, 'local_participants' => 10, 'cost' => 400))['id'];

// --- Single event metrics with denominators ---
$m1 = CtAudienceMetrics::eventMetrics($A, $e1);
check($m1['occupation_rate']['value'] === 0.8 && $m1['occupation_rate']['numerator'] == 80 && $m1['occupation_rate']['denominator'] == 100, 'occupation rate + denominator (80/100)');
check($m1['new_audience_rate']['value'] === 0.75, 'new audience rate 60/80');
check($m1['local_participation_rate']['value'] === 0.625, 'local rate 50/80');
check($m1['returning_rate']['value'] === 0.25, 'returning rate 20/80');
check($m1['cost_per_participant']['value'] === 10.0, 'cost per participant 800/80');

// --- Project aggregate sums numerators/denominators (NOT average of rates) ---
$agg = CtAudienceMetrics::projectAggregate($A, $projA);
// totals: attendees 100, capacity 400, first_time 65, returning 35, local 60, cost 1200
check($agg['totals']['attendees'] === 100 && $agg['totals']['capacity'] === 400, 'aggregate denominators persisted (attendees/capacity)');
check($agg['totals']['first_time'] === 65 && $agg['totals']['local'] === 60, 'aggregate numerators summed');
// occupation aggregate = 100/400 = 0.25 ; simple average of per-event (0.8, 0.0667) would be ~0.433 -> must NOT be that
check($agg['occupation_rate']['value'] === 0.25, 'aggregate occupation computed from summed totals, not averaged rates');
check($agg['new_audience_rate']['value'] === 0.65, 'aggregate new-audience 65/100');
check($agg['cost_per_participant']['value'] === 12.0, 'aggregate cost per participant 1200/100');
check($agg['events'] === 2, 'event count reported');

// --- Division-by-zero -> null (no invented value) ---
$e3 = CtEvent::create($A, array('title' => 'E3', 'start_date' => '2025-03-10', 'capacity' => 0, 'actual_participants' => 0))['id'];
$m3 = CtAudienceMetrics::eventMetrics($A, $e3);
check($m3['occupation_rate']['value'] === null && $m3['new_audience_rate']['value'] === null, 'zero denominator yields null rate');

// --- No unnecessary PII: metrics derive only from counts (no name/email columns referenced) ---
$src = file_get_contents($M . '/CtAudienceMetrics.php');
check(strpos($src, 'email') === false && strpos($src, 'name') === false && strpos($src, 'cf') === false, 'metrics reference no personal-data fields (no PII)');

// --- Tenant-safe ---
check(CtAudienceMetrics::eventMetrics($B, $e1) === null, 'cannot compute metrics for another tenant event');
$emptyB = CtAudienceMetrics::orgAggregate($B);
check($emptyB['events'] === 0 && $emptyB['occupation_rate']['value'] === null, 'other tenant has no events (empty aggregate)');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_events WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $o");
}

echo ($failures === 0 ? "AUDIENCE METRICS TEST PASS\n" : "AUDIENCE METRICS TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
