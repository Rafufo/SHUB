<?php
/*
 * CulturaETS — ETS governance test.
 * effective-dated, historical lookup by date, documents/audit.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtGovernance.php');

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
$A = 990500;
$B = 990501;
foreach (array($A, $B) as $o) {
    foreach (array('ct_gov_appointments', 'ct_gov_mandates', 'ct_gov_bodies', 'ct_audit_log') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}
function auditCount($db, $org, $action)
{
    $r = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_audit_log WHERE org_id = $org AND action = '$action'"));
    return (int) $r[0];
}

// --- Body + mandate (effective-dated, with document) ---
$body = CtGovernance::createBody($A, array('name' => 'Consiglio Direttivo', 'body_type' => 'board', 'effective_from' => '2023-01-01'), 'owner@a');
check($body['ok'], 'governance body created');
$bid = $body['id'];
$mandate = CtGovernance::createMandate($A, $bid, array('label' => 'Mandato 2023-2026', 'start_date' => '2023-01-01', 'end_date' => '2026-01-01', 'document_version_id' => 900), 'owner@a');
check($mandate['ok'], 'mandate created with document reference');
$mid = $mandate['id'];

// --- Appointments effective-dated ---
$a1 = CtGovernance::appoint($A, array('body_id' => $bid, 'mandate_id' => $mid, 'office' => 'Presidente', 'person_name' => 'Mario Rossi', 'effective_from' => '2023-01-01', 'document_version_id' => 901), 'owner@a');
$a2 = CtGovernance::appoint($A, array('body_id' => $bid, 'mandate_id' => $mid, 'office' => 'Tesoriere', 'person_name' => 'Lucia Bianchi', 'effective_from' => '2023-01-01'), 'owner@a');
check($a1['ok'] && $a2['ok'], 'appointments created');

// President resigns; a new president appointed from 2024-06-01
check(CtGovernance::endAppointment($A, $a1['id'], '2024-05-31', 'owner@a')['ok'], 'appointment closed with an end date');
$a3 = CtGovernance::appoint($A, array('body_id' => $bid, 'mandate_id' => $mid, 'office' => 'Presidente', 'person_name' => 'Anna Verdi', 'effective_from' => '2024-06-01'), 'owner@a');
check($a3['ok'], 'successor appointed');

// --- Historical lookup by date ---
$in2023 = CtGovernance::appointmentsAt($A, '2023-07-01', $bid);
$byOffice2023 = array();
foreach ($in2023 as $r) {
    $byOffice2023[$r['office']] = $r['person_name'];
}
check($byOffice2023['Presidente'] === 'Mario Rossi' && $byOffice2023['Tesoriere'] === 'Lucia Bianchi', 'composition on 2023-07-01 is Rossi + Bianchi');

// On 2024-03-01 (after Rossi ended 2024-05-31? no, still in office until then) -> Rossi still president
$in2024mar = CtGovernance::appointmentsAt($A, '2024-03-01', $bid);
$pres = null;
foreach ($in2024mar as $r) {
    if ($r['office'] === 'Presidente') {
        $pres = $r['person_name'];
    }
}
check($pres === 'Mario Rossi', 'president on 2024-03-01 is still Rossi (before end date)');

// On 2024-07-01 -> Anna Verdi president, Rossi no longer active
$in2024jul = CtGovernance::appointmentsAt($A, '2024-07-01', $bid);
$names = array();
foreach ($in2024jul as $r) {
    $names[$r['office']] = $r['person_name'];
}
check($names['Presidente'] === 'Anna Verdi', 'president on 2024-07-01 is Verdi');
check(count(array_filter($in2024jul, function ($r) { return $r['person_name'] === 'Mario Rossi'; })) === 0, 'Rossi not active after his end date');

// On a date before anything -> empty
check(CtGovernance::appointmentsAt($A, '2020-01-01', $bid) === array(), 'no appointments before the earliest effective date');

// --- Validation ---
check(CtGovernance::appoint($A, array('body_id' => 999999, 'office' => 'X', 'person_name' => 'Y', 'effective_from' => '2023-01-01'))['error'] === 'body_not_found', 'appoint requires existing body');
check(CtGovernance::appoint($A, array('body_id' => $bid, 'office' => '', 'person_name' => 'Y', 'effective_from' => '2023-01-01'))['error'] === 'missing_office', 'missing office rejected');
check(CtGovernance::appoint($A, array('body_id' => $bid, 'office' => 'X', 'person_name' => 'Y', 'effective_from' => '2023-13-40'))['error'] === 'invalid_effective_from', 'invalid effective date rejected');
check(CtGovernance::appoint($A, array('body_id' => $bid, 'office' => 'X', 'person_name' => 'Y', 'effective_from' => '2023-01-01', 'effective_to' => '2022-01-01'))['error'] === 'invalid_period', 'end-before-start rejected');
check(CtGovernance::endAppointment($A, $a2['id'], '2020-01-01')['error'] === 'invalid_period', 'cannot end before start');

// --- Documents + audit ---
$app = CtGovernance::appointment($A, $a1['id']);
check((int) $app['document_version_id'] === 901, 'appointment carries a document reference');
check(auditCount($db, $A, 'governance.appoint') === 3 && auditCount($db, $A, 'governance.appointment_end') === 1, 'governance operations audited');
check(auditCount($db, $A, 'governance.body_create') === 1 && auditCount($db, $A, 'governance.mandate_create') === 1, 'body/mandate creation audited');

// --- Tenant scoping ---
check(CtGovernance::appointmentsAt($B, '2023-07-01') === array(), 'appointments not visible cross-tenant');
check(CtGovernance::appointment($B, $a1['id']) === null, 'cannot read another tenant appointment');

// cleanup
foreach (array($A, $B) as $o) {
    foreach (array('ct_gov_appointments', 'ct_gov_mandates', 'ct_gov_bodies', 'ct_audit_log') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}

echo ($failures === 0 ? "GOVERNANCE TEST PASS\n" : "GOVERNANCE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
