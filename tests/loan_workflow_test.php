<?php
/*
 * CulturaETS — loans + condition reports test.
 * out/in reports, dates/borrower/insurance/docs, workflow audit.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtMuseum.php');
require($M . '/CtLoan.php');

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
$CID = 99994;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_condition_reports', 'ct_loans', 'ct_catalog_records', 'ct_collections', 'ct_entitlements', 'ct_audit_log') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Museo', $CID);
CtEntitlement::grant($A, 'MUSEO');
$coll = CtMuseum::createCollection($A, array('name' => 'C'))['id'];
$rec = CtMuseum::addRecord($A, $coll, array('inventory_no' => 'INV-1', 'title' => 'Anfora'))['id'];

function auditCount($db, $org, $action)
{
    $r = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_audit_log WHERE org_id=$org AND action='$action'"));
    return (int) $r[0];
}

// --- Create loan with borrower/dates/insurance/docs ---
$loan = CtLoan::create($A, $rec, array('borrower' => 'Museo X', 'due_date' => '2025-12-31', 'insurance_value' => 50000, 'insurance_policy' => 'POL-1', 'contract_document_version_id' => 9001), 'curator@a');
check($loan['ok'], 'loan created');
$lid = $loan['id'];
$l = CtLoan::find($A, $lid);
check($l['borrower'] === 'Museo X' && (float) $l['insurance_value'] === 50000.0 && $l['insurance_policy'] === 'POL-1', 'borrower + insurance stored');
check((int) $l['contract_document_version_id'] === 9001 && $l['status'] === 'REQUESTED', 'contract doc + initial status');
check(CtLoan::create($A, $rec, array('borrower' => ''))['error'] === 'missing_borrower', 'missing borrower rejected');
check(CtLoan::create($A, 999999, array('borrower' => 'X'))['error'] === 'record_not_found', 'loan requires an existing record');

// --- Cannot check in before checkout ---
check(CtLoan::checkin($A, $lid, array('condition_summary' => 'ok'))['error'] === 'invalid_transition', 'cannot check in a non-OUT loan');

// --- Checkout with OUT condition report ---
$co = CtLoan::checkout($A, $lid, array('report_date' => '2025-03-01', 'condition_summary' => 'buono stato', 'document_version_id' => 9101), '2025-03-01', 'curator@a');
check($co['ok'] && CtLoan::find($A, $lid)['status'] === 'OUT', 'loan checked out');
check(CtLoan::find($A, $lid)['out_date'] === '2025-03-01', 'out date recorded');
$reportsOut = CtLoan::conditionReports($A, $lid);
check(count($reportsOut) === 1 && $reportsOut[0]['phase'] === 'OUT', 'OUT condition report recorded');

// --- Checkin with IN condition report ---
$ci = CtLoan::checkin($A, $lid, array('report_date' => '2025-06-01', 'condition_summary' => 'rientrato integro'), '2025-06-01', 'curator@a');
check($ci['ok'] && CtLoan::find($A, $lid)['status'] === 'RETURNED', 'loan returned');
check(CtLoan::find($A, $lid)['in_date'] === '2025-06-01', 'in date recorded');
$reports = CtLoan::conditionReports($A, $lid);
$phases = array_map(function ($r) { return $r['phase']; }, $reports);
check(in_array('OUT', $phases, true) && in_array('IN', $phases, true), 'both OUT and IN condition reports present');

// --- Terminal ---
check(CtLoan::checkin($A, $lid, array('condition_summary' => 'x'))['error'] === 'invalid_transition', 'cannot check in a returned loan');

// --- Cancel from REQUESTED ---
$loan2 = CtLoan::create($A, $rec, array('borrower' => 'Museo Y'), 'curator@a');
check(CtLoan::cancel($A, $loan2['id'], 'curator@a')['ok'] && CtLoan::find($A, $loan2['id'])['status'] === 'CANCELLED', 'requested loan cancelled');
check(CtLoan::cancel($A, $lid)['error'] === 'invalid_transition', 'cannot cancel a returned loan');

// --- Workflow audit ---
check(auditCount($db, $A, 'loan.create') === 2, 'loan creation audited');
check(auditCount($db, $A, 'loan.checkout') === 1 && auditCount($db, $A, 'loan.checkin') === 1 && auditCount($db, $A, 'loan.cancel') === 1, 'workflow transitions audited');

// --- Tenant scoping ---
check(CtLoan::find(999999, $lid) === null, 'loan tenant-scoped');

// cleanup
foreach (array('ct_condition_reports', 'ct_loans', 'ct_catalog_records', 'ct_collections', 'ct_entitlements', 'ct_audit_log') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "LOAN WORKFLOW TEST PASS\n" : "LOAN WORKFLOW TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
