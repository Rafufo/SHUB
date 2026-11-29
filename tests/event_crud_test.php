<?php
/*
 * CulturaETS — event/activity CRUD test.
 * event dates/location/capacity/participants/cost/revenue, project optional link,
 * activity contribution support.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtEvent.php');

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
$A = 990440;
$B = 990441;
foreach (array($A, $B) as $o) {
    foreach (array('ct_measurements', 'ct_events', 'ct_indicators', 'ct_projects') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}
$projA = CtProject::create($A, array('title' => 'Progetto A'))['id'];
$projB = CtProject::create($B, array('title' => 'Progetto B'))['id'];
$indA = CtIndicator::create($A, $projA, array('name' => 'Partecipanti', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 300))['id'];

// --- Create standalone event (no project) with all fields ---
$e = CtEvent::create($A, array(
    'title' => 'Concerto estivo', 'start_date' => '2025-07-10', 'end_date' => '2025-07-10',
    'location' => 'Teatro Comunale', 'capacity' => 300, 'planned_participants' => 280,
    'actual_participants' => 250, 'first_time' => 120, 'returning' => 130, 'local_participants' => 200,
    'cost' => 5000.00, 'revenue' => 6200.50, 'staff_count' => 8, 'volunteers_count' => 12, 'notes' => 'sold out quasi',
));
check($e['ok'] && $e['id'] > 0, 'event created');
$row = CtEvent::find($A, $e['id']);
check($row['start_date'] === '2025-07-10' && $row['location'] === 'Teatro Comunale', 'dates/location persisted');
check((int) $row['capacity'] === 300 && (int) $row['actual_participants'] === 250, 'capacity/participants persisted');
check((float) $row['cost'] === 5000.00 && (float) $row['revenue'] === 6200.50, 'cost/revenue persisted');
check((int) $row['first_time'] === 120 && (int) $row['returning'] === 130 && (int) $row['local_participants'] === 200, 'audience breakdown persisted');
check($row['project_id'] === null, 'project link optional (null by default)');

// --- Project optional link (as an activity of a project) ---
$e2 = CtEvent::create($A, array('title' => 'Laboratorio', 'start_date' => '2025-05-01', 'project_id' => $projA, 'capacity' => 30, 'actual_participants' => 25));
check($e2['ok'] && (int) CtEvent::find($A, $e2['id'])['project_id'] === $projA, 'event linked as project activity');
check(count(CtEvent::listForProject($A, $projA)) === 1, 'project activities listed');
check(count(CtEvent::listForOrg($A)) === 2, 'all org events listed');

// --- Validation ---
check(CtEvent::create($A, array('title' => '', 'start_date' => '2025-01-01'))['error'] === 'missing_title', 'missing title rejected');
check(CtEvent::create($A, array('title' => 'X'))['error'] === 'invalid_start_date', 'missing start date rejected');
check(CtEvent::create($A, array('title' => 'X', 'start_date' => '2025-13-01'))['error'] === 'invalid_start_date', 'invalid start date rejected');
check(CtEvent::create($A, array('title' => 'X', 'start_date' => '2025-05-10', 'end_date' => '2025-05-01'))['error'] === 'invalid_period', 'end-before-start rejected');
check(CtEvent::create($A, array('title' => 'X', 'start_date' => '2025-01-01', 'capacity' => -5))['error'] === 'invalid_capacity', 'negative capacity rejected');
check(CtEvent::create($A, array('title' => 'X', 'start_date' => '2025-01-01', 'cost' => 'abc'))['error'] === 'invalid_cost', 'non-numeric cost rejected');
check(CtEvent::create($A, array('title' => 'X', 'start_date' => '2025-01-01', 'actual_participants' => 3.5))['error'] === 'invalid_actual_participants', 'non-integer participants rejected');
check(CtEvent::create($A, array('title' => 'X', 'start_date' => '2025-01-01', 'project_id' => $projB))['error'] === 'project_not_found', 'cannot link another tenant project');

// --- Update ---
check(CtEvent::update($A, $e['id'], array('actual_participants' => 260, 'revenue' => 7000))['ok'], 'event updated');
check((int) CtEvent::find($A, $e['id'])['actual_participants'] === 260 && (float) CtEvent::find($A, $e['id'])['revenue'] === 7000.0, 'update persisted');
check(CtEvent::update($A, $e['id'], array('end_date' => '2000-01-01'))['error'] === 'invalid_period', 'update re-validates period');

// --- Activity contribution support (event contributes to a project indicator) ---
$c = CtEvent::contributeToIndicator($A, $e2['id'], $indA, array('measured_at' => '2025-05-02', 'value' => 25, 'confidence' => 'HIGH'));
check($c['ok'] && $c['id'] > 0, 'event contribution recorded as a measurement');
$contribs = CtEvent::contributions($A, $e2['id']);
check(count($contribs) === 1 && (int) $contribs[0]['indicator_id'] === $indA && (float) $contribs[0]['value'] === 25.0, 'contribution linked to the indicator via the activity');
check(CtEvent::contributeToIndicator($A, 999999, $indA, array('measured_at' => '2025-05-02', 'value' => 1))['error'] === 'event_not_found', 'contribution requires an existing event');

// --- Tenant scoping ---
check(CtEvent::find($B, $e['id']) === null, 'cannot read another tenant event');
check(CtEvent::update($B, $e['id'], array('title' => 'hijack'))['error'] === 'not_found', 'cannot update another tenant event');
check(CtEvent::delete($B, $e['id']) === false, 'cannot delete another tenant event');

// --- Delete ---
check(CtEvent::delete($A, $e['id']) === true && CtEvent::find($A, $e['id']) === null, 'event deleted');

// cleanup
foreach (array($A, $B) as $o) {
    foreach (array('ct_measurements', 'ct_events', 'ct_indicators', 'ct_projects') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}

echo ($failures === 0 ? "EVENT CRUD TEST PASS\n" : "EVENT CRUD TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
