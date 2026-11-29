<?php
/*
 * CulturaETS — publics/audience aggregate analytics test.
 * aggregates, minimal PII, project/event filters.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtEvent.php');
require($M . '/CtEducation.php');
require($M . '/CtAudienceAnalytics.php');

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
$A = 990610;
foreach (array('ct_group_bookings', 'ct_education_activities', 'ct_events', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
$proj1 = CtProject::create($A, array('title' => 'P1'))['id'];
$proj2 = CtProject::create($A, array('title' => 'P2'))['id'];

$e1 = CtEvent::create($A, array('title' => 'E1', 'start_date' => '2025-03-01', 'project_id' => $proj1, 'capacity' => 100, 'actual_participants' => 80, 'first_time' => 60, 'returning' => 20, 'local_participants' => 50, 'cost' => 1000, 'revenue' => 500))['id'];
$e2 = CtEvent::create($A, array('title' => 'E2', 'start_date' => '2025-09-01', 'project_id' => $proj2, 'capacity' => 200, 'actual_participants' => 40, 'first_time' => 10, 'returning' => 30, 'local_participants' => 20, 'cost' => 2000, 'revenue' => 3000))['id'];

// Education booking on an activity of project 1
$act = CtEducation::createActivity($A, array('title' => 'Lab', 'project_id' => $proj1))['id'];
$bk = CtEducation::book($A, $act, array('group_name' => 'Scuola', 'booking_date' => '2025-04-01', 'participants' => 25))['id'];
CtEducation::setBookingStatus($A, $bk, 'CONFIRMED');

// --- Org-wide aggregate ---
$all = CtAudienceAnalytics::aggregate($A);
check($all['events'] === 2 && $all['totals']['attendees'] === 120, 'org-wide attendees = 120');
check($all['occupation_rate'] === CtFormula::occupationRate(120, 300)['value'], 'occupation from summed totals (120/300)');
check($all['education']['participants'] === 25, 'education confirmed participants aggregated');

// --- Project filter ---
$p1 = CtAudienceAnalytics::aggregate($A, array('project_id' => $proj1));
check($p1['events'] === 1 && $p1['totals']['attendees'] === 80, 'project filter restricts to project 1 events');
check($p1['new_audience_rate'] === round(60 / 80, 4), 'project-filtered new-audience rate');
check($p1['education']['participants'] === 25, 'project-filtered education participants');
$p2 = CtAudienceAnalytics::aggregate($A, array('project_id' => $proj2));
check($p2['education']['participants'] === 0, 'project 2 has no education participants');

// --- Event filter ---
$onlyE2 = CtAudienceAnalytics::aggregate($A, array('event_id' => $e2));
check($onlyE2['events'] === 1 && $onlyE2['totals']['attendees'] === 40, 'event filter restricts to a single event');

// --- Date filter ---
$firstHalf = CtAudienceAnalytics::aggregate($A, array('date_from' => '2025-01-01', 'date_to' => '2025-06-30'));
check($firstHalf['events'] === 1 && $firstHalf['totals']['attendees'] === 80, 'date range filters events');

// --- Minimal PII: analytics reads only aggregate counts (no personal-data columns) ---
$src = file_get_contents($M . '/CtAudienceAnalytics.php');
check(strpos($src, 'person') === false && strpos($src, 'email') === false && strpos($src, 'donor') === false, 'analytics references no personal-data fields');

// --- Empty / zero-denominator safety ---
$empty = CtAudienceAnalytics::aggregate($A, array('project_id' => 999999));
check($empty['events'] === 0 && $empty['occupation_rate'] === null, 'empty filter -> zeros + null rates');

// cleanup
foreach (array('ct_group_bookings', 'ct_education_activities', 'ct_events', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}

echo ($failures === 0 ? "AUDIENCE ANALYTICS TEST PASS\n" : "AUDIENCE ANALYTICS TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
