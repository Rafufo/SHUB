<?php
/*
 * CulturaETS — education activities + bookings test.
 * targets/school/group/operator/materials, event/project integration, evaluation link.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtEducation.php');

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
$A = 990600;
$B = 990601;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_group_bookings WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_education_activities WHERE org_id = $o");
}

// --- Activity with targets/operator/materials + event/project/evaluation integration ---
$a = CtEducation::createActivity($A, array(
    'title' => 'Laboratorio archeologia', 'target_audience' => 'bambini 8-11', 'school_level' => 'primaria',
    'operator' => 'Dott.ssa Rossi', 'materials' => array('kit scavo', 'schede'),
    'event_id' => 88, 'project_id' => 77, 'survey_template_id' => 55,
));
check($a['ok'], 'education activity created');
$aid = $a['id'];
$act = CtEducation::findActivity($A, $aid);
check($act['target_audience'] === 'bambini 8-11' && $act['school_level'] === 'primaria' && $act['operator'] === 'Dott.ssa Rossi', 'targets/school/operator stored');
check(strpos($act['materials'], 'kit scavo') !== false, 'materials stored');
check((int) $act['event_id'] === 88 && (int) $act['project_id'] === 77, 'event/project integration links stored');
check((int) $act['survey_template_id'] === 55, 'evaluation (survey template) link stored');

// re-link evaluation
check(CtEducation::linkEvaluation($A, $aid, 66), 'evaluation link updated');
check((int) CtEducation::findActivity($A, $aid)['survey_template_id'] === 66, 'evaluation relink persisted');

// --- Validation ---
check(CtEducation::createActivity($A, array('title' => ''))['error'] === 'missing_title', 'missing title rejected');

// --- School/group bookings ---
$b1 = CtEducation::book($A, $aid, array('group_name' => 'Scuola Verdi', 'group_type' => 'SCHOOL', 'booking_date' => '2025-04-10', 'participants' => 25, 'contact_ref' => 4242));
check($b1['ok'], 'school booking created');
$b2 = CtEducation::book($A, $aid, array('group_name' => 'CRAL Azienda', 'group_type' => 'GROUP', 'booking_date' => '2025-04-12', 'participants' => 15));
check($b2['ok'], 'group booking created');
check(count(CtEducation::bookings($A, $aid)) === 2, 'bookings listed');

// booking validation
check(CtEducation::book($A, $aid, array('group_name' => '', 'booking_date' => '2025-01-01', 'participants' => 5))['error'] === 'missing_group_name', 'missing group name rejected');
check(CtEducation::book($A, $aid, array('group_name' => 'X', 'group_type' => 'NOPE', 'booking_date' => '2025-01-01', 'participants' => 5))['error'] === 'invalid_group_type', 'invalid group type rejected');
check(CtEducation::book($A, $aid, array('group_name' => 'X', 'booking_date' => '2025-01-01', 'participants' => 0))['error'] === 'invalid_participants', 'non-positive participants rejected');
check(CtEducation::book($A, 999999, array('group_name' => 'X', 'booking_date' => '2025-01-01', 'participants' => 5))['error'] === 'activity_not_found', 'booking requires an existing activity');

// --- Status workflow + confirmed participants ---
check(CtEducation::confirmedParticipants($A, $aid) === 0, 'no confirmed participants yet');
CtEducation::setBookingStatus($A, $b1['id'], 'CONFIRMED');
CtEducation::setBookingStatus($A, $b2['id'], 'DONE');
check(CtEducation::confirmedParticipants($A, $aid) === 40, 'confirmed+done participants summed (25+15)');
check(CtEducation::setBookingStatus($A, $b1['id'], 'BOGUS')['error'] === 'invalid_status', 'invalid booking status rejected');

// --- Tenant scoping ---
check(CtEducation::findActivity($B, $aid) === null, 'cannot read another tenant activity');
check(CtEducation::bookings($B, $aid) === array(), 'bookings tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_group_bookings WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_education_activities WHERE org_id = $o");
}

echo ($failures === 0 ? "EDUCATION TEST PASS\n" : "EDUCATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
