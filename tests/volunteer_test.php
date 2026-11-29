<?php
/*
 * CulturaETS — volunteers test.
 * history, project/event links, insurance expiry, hours.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtVolunteer.php');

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
$A = 990520;
$B = 990521;
foreach (array($A, $B) as $o) {
    foreach (array('ct_volunteer_reimbursements', 'ct_volunteer_hours', 'ct_volunteer_insurance', 'ct_volunteers') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}

// --- Profile referencing an existing person ---
$v = CtVolunteer::create($A, 4242, array('occasional' => false, 'start_date' => '2024-01-01', 'skills' => array('accoglienza', 'primo soccorso')));
check($v['ok'], 'volunteer profile created');
$vid = $v['id'];
$prof = CtVolunteer::find($A, $vid);
check((int) $prof['person_ref'] === 4242 && strpos($prof['skills'], 'accoglienza') !== false, 'person ref + skills stored');
check(CtVolunteer::create($A, 0, array())['error'] === 'invalid_person_ref', 'invalid person ref rejected');

// --- Insurance history + expiry ---
check(CtVolunteer::addInsurance($A, $vid, array('policy_no' => 'P-2024', 'insurer' => 'AXA', 'valid_from' => '2024-01-01', 'valid_to' => '2024-12-31'))['ok'], 'first insurance policy added');
check(CtVolunteer::addInsurance($A, $vid, array('policy_no' => 'P-2025', 'insurer' => 'AXA', 'valid_from' => '2025-01-01', 'valid_to' => '2025-12-31'))['ok'], 'renewal policy added (history)');
check(count(CtVolunteer::insuranceHistory($A, $vid)) === 2, 'insurance history keeps both policies');
check(CtVolunteer::isCoveredOn($A, $vid, '2024-06-01') === true, 'covered during first policy');
check(CtVolunteer::isCoveredOn($A, $vid, '2025-06-01') === true, 'covered during renewal');
check(CtVolunteer::isCoveredOn($A, $vid, '2026-01-15') === false, 'not covered after expiry');
check(CtVolunteer::addInsurance($A, $vid, array('valid_from' => '2025-12-31', 'valid_to' => '2025-01-01'))['error'] === 'invalid_period', 'insurance end-before-start rejected');

// uninsured detection
$v2 = CtVolunteer::create($A, 5555, array())['id'];
$uninsured = CtVolunteer::uninsuredOn($A, '2025-06-01');
check(in_array($v2, $uninsured, true) && !in_array($vid, $uninsured, true), 'uninsured-on-date detects volunteers without valid coverage');

// --- Hours (append-only) with project/event links ---
check(CtVolunteer::logHours($A, $vid, array('activity_date' => '2025-03-01', 'hours' => 4, 'project_id' => 77, 'event_id' => 88))['ok'], 'hours logged with project/event link');
check(CtVolunteer::logHours($A, $vid, array('activity_date' => '2025-03-02', 'hours' => 2.5, 'project_id' => 77))['ok'], 'more hours logged for project 77');
check(CtVolunteer::logHours($A, $vid, array('activity_date' => '2025-03-03', 'hours' => 3))['ok'], 'general hours logged');
check(CtVolunteer::totalHours($A, $vid) === 9.5, 'total hours = 9.5');
check(CtVolunteer::totalHours($A, $vid, 77) === 6.5, 'project-scoped hours = 6.5');
check(CtVolunteer::logHours($A, $vid, array('activity_date' => '2025-03-01', 'hours' => 0))['error'] === 'invalid_hours', 'non-positive hours rejected');
check(CtVolunteer::logHours($A, 999999, array('activity_date' => '2025-03-01', 'hours' => 1))['error'] === 'volunteer_not_found', 'hours require an existing volunteer');

// --- Reimbursements workflow with links ---
$rb = CtVolunteer::requestReimbursement($A, $vid, array('amount' => 45.50, 'request_date' => '2025-03-10', 'project_id' => 77, 'note' => 'trasporto'));
check($rb['ok'], 'reimbursement requested');
check(CtVolunteer::setReimbursementStatus($A, $rb['id'], 'APPROVED')['ok'], 'reimbursement approved');
check(CtVolunteer::setReimbursementStatus($A, $rb['id'], 'PAID')['ok'], 'reimbursement paid');
check(CtVolunteer::setReimbursementStatus($A, $rb['id'], 'REQUESTED')['error'] === 'invalid_transition', 'invalid reimbursement transition rejected');
check(CtVolunteer::requestReimbursement($A, $vid, array('amount' => -5))['error'] === 'invalid_amount', 'negative amount rejected');
check(count(CtVolunteer::reimbursements($A, $vid)) === 1, 'reimbursements listed');

// --- Tenant scoping ---
check(CtVolunteer::find($B, $vid) === null, 'cannot read another tenant volunteer');
check(CtVolunteer::totalHours($B, $vid) === 0.0, 'hours not visible cross-tenant');

// cleanup
foreach (array($A, $B) as $o) {
    foreach (array('ct_volunteer_reimbursements', 'ct_volunteer_hours', 'ct_volunteer_insurance', 'ct_volunteers') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}

echo ($failures === 0 ? "VOLUNTEER TEST PASS\n" : "VOLUNTEER TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
