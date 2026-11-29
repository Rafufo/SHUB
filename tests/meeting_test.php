<?php
/*
 * CulturaETS — governance meetings/attendance/proxies/resolutions/minutes test.
 * workflow/data links, permission, minutes document.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtGovernance.php');
require($M . '/CtMeeting.php');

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
$CID = 99982;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_gov_meetings', 'ct_gov_attendance', 'ct_gov_resolutions', 'ct_gov_bodies', 'ct_organization_users', 'ct_audit_log') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$org = CtOrganization::create('Ente Governance', $CID);
CtMembership::addOwner($org, 'owner@t');
CtMembership::add($org, 'ro@t', 'READ_ONLY');
$body = CtGovernance::createBody($org, array('name' => 'Assemblea', 'effective_from' => '2023-01-01'), 'owner@t')['id'];

// --- Permission: only manage can schedule ---
check(CtMeeting::schedule($org, 'ro@t', array('body_id' => $body, 'title' => 'X', 'meeting_date' => '2025-04-01'))['error'] === 'forbidden', 'read-only member cannot schedule');
check(CtMeeting::schedule($org, 'stranger@t', array('body_id' => $body, 'title' => 'X', 'meeting_date' => '2025-04-01'))['error'] === 'forbidden', 'non-member cannot schedule');
$meet = CtMeeting::schedule($org, 'owner@t', array('body_id' => $body, 'title' => 'Assemblea ordinaria', 'meeting_date' => '2025-04-01'));
check($meet['ok'], 'owner schedules the meeting');
$mid = $meet['id'];

// --- Data links + validation ---
check(CtMeeting::schedule($org, 'owner@t', array('body_id' => 999999, 'title' => 'X', 'meeting_date' => '2025-04-01'))['error'] === 'body_not_found', 'meeting requires an existing body');
check(CtMeeting::schedule($org, 'owner@t', array('body_id' => $body, 'title' => 'X', 'meeting_date' => 'bad'))['error'] === 'invalid_date', 'invalid meeting date rejected');

// --- Attendance + proxy ---
check(CtMeeting::recordAttendance($org, 'owner@t', $mid, array('person_name' => 'Mario', 'present' => 1))['ok'], 'present attendee recorded');
check(CtMeeting::recordAttendance($org, 'owner@t', $mid, array('person_name' => 'Lucia', 'present' => 1))['ok'], 'second present attendee');
check(CtMeeting::recordAttendance($org, 'owner@t', $mid, array('person_name' => 'Anna', 'present' => 0, 'proxy_to' => 'Mario'))['ok'], 'absent member delegates a proxy');
check(CtMeeting::recordAttendance($org, 'owner@t', $mid, array('person_name' => 'Bad', 'present' => 1, 'proxy_to' => 'Mario'))['error'] === 'present_cannot_delegate', 'present member cannot delegate');
check(CtMeeting::effectiveVoters($org, $mid) === 3, 'effective voters = 2 present + 1 proxy');

// --- Resolutions (outcome computed) ---
$rApproved = CtMeeting::addResolution($org, 'owner@t', $mid, array('title' => 'Approvazione bilancio', 'votes_for' => 3, 'votes_against' => 0, 'votes_abstain' => 0));
check($rApproved['ok'] && $rApproved['outcome'] === 'APPROVED', 'resolution approved by majority');
$rRejected = CtMeeting::addResolution($org, 'owner@t', $mid, array('title' => 'Mozione', 'votes_for' => 1, 'votes_against' => 2));
check($rRejected['outcome'] === 'REJECTED', 'resolution rejected when against >= for');
check(CtMeeting::addResolution($org, 'owner@t', $mid, array('title' => 'X', 'votes_for' => -1))['error'] === 'invalid_votes', 'negative votes rejected');
check(CtMeeting::addResolution($org, 'ro@t', $mid, array('title' => 'X'))['error'] === 'forbidden', 'read-only cannot add resolution');

// --- Reads gated by permission ---
check(count(CtMeeting::resolutions($org, 'owner@t', $mid)) === 2, 'owner can read resolutions');
check(CtMeeting::resolutions($org, 'stranger@t', $mid) === array(), 'non-member cannot read resolutions');

// --- Close requires minutes document ---
check(CtMeeting::close($org, 'owner@t', $mid, 0)['error'] === 'minutes_required', 'closing requires a minutes document');
check(CtMeeting::close($org, 'ro@t', $mid, 555)['error'] === 'forbidden', 'read-only cannot close');
check(CtMeeting::close($org, 'owner@t', $mid, 555)['ok'], 'owner closes with minutes document');
check((int) CtMeeting::find($org, $mid)['minutes_document_version_id'] === 555 && CtMeeting::find($org, $mid)['status'] === 'CLOSED', 'minutes document attached, meeting closed');

// --- Closed meeting is locked ---
check(CtMeeting::addResolution($org, 'owner@t', $mid, array('title' => 'Late'))['error'] === 'meeting_not_open', 'cannot add resolution to a closed meeting');
check(CtMeeting::recordAttendance($org, 'owner@t', $mid, array('person_name' => 'Late'))['error'] === 'meeting_not_open', 'cannot record attendance on a closed meeting');
check(CtMeeting::close($org, 'owner@t', $mid, 556)['error'] === 'already_closed', 'cannot re-close a meeting');

// --- Audit ---
$auditRes = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_audit_log WHERE org_id=$org AND action IN ('governance.meeting_schedule','governance.resolution','governance.meeting_close')"))[0];
check((int) $auditRes >= 4, 'governance meeting operations audited');

// cleanup
foreach (array('ct_gov_meetings', 'ct_gov_attendance', 'ct_gov_resolutions', 'ct_gov_bodies', 'ct_organization_users', 'ct_audit_log') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $org");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");

echo ($failures === 0 ? "MEETING TEST PASS\n" : "MEETING TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
