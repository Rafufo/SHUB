<?php
/*
 * CulturaETS — conservation/restoration records test.
 * condition/treatment/provider/dates/docs, history.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtMuseum.php');
require($M . '/CtConservation.php');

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
$CID = 99995;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_conservation_records', 'ct_catalog_records', 'ct_collections', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Museo', $CID);
CtEntitlement::grant($A, 'MUSEO');
$coll = CtMuseum::createCollection($A, array('name' => 'C'))['id'];
$rec = CtMuseum::addRecord($A, $coll, array('inventory_no' => 'INV-1', 'title' => 'Dipinto'))['id'];

// --- Create intervention with condition/treatment/provider/dates/cost/doc ---
$c = CtConservation::create($A, $rec, array('condition_before' => 'craquelure diffusa', 'treatment' => 'pulitura + consolidamento', 'provider' => 'Restauri SRL', 'start_date' => '2025-02-01', 'end_date' => '2025-04-30', 'cost' => 3500, 'document_version_id' => 9201));
check($c['ok'], 'conservation record created');
$id = $c['id'];
$row = CtConservation::find($A, $id);
check($row['condition_before'] === 'craquelure diffusa' && $row['treatment'] === 'pulitura + consolidamento', 'condition + treatment stored');
check($row['provider'] === 'Restauri SRL' && (float) $row['cost'] === 3500.0 && (int) $row['document_version_id'] === 9201, 'provider/cost/document stored');
check($row['status'] === 'PLANNED', 'initial status PLANNED');

// --- Validation ---
check(CtConservation::create($A, 999999, array())['error'] === 'record_not_found', 'requires an existing catalog record');
check(CtConservation::create($A, $rec, array('start_date' => '2025-05-01', 'end_date' => '2025-01-01'))['error'] === 'invalid_period', 'end-before-start rejected');
check(CtConservation::create($A, $rec, array('cost' => 'x'))['error'] === 'invalid_cost', 'invalid cost rejected');

// --- Workflow ---
check(CtConservation::setStatus($A, $id, 'IN_PROGRESS')['ok'], 'status -> IN_PROGRESS');
check(CtConservation::setStatus($A, $id, 'PLANNED')['error'] === 'invalid_transition', 'cannot go back to PLANNED');
check(CtConservation::complete($A, $id, '2025-04-30', 'stabile, superficie pulita')['ok'], 'intervention completed');
$done = CtConservation::find($A, $id);
check($done['status'] === 'COMPLETED' && $done['end_date'] === '2025-04-30' && $done['condition_after'] === 'stabile, superficie pulita', 'completion records end date + after-condition');
check(CtConservation::complete($A, $id)['error'] === 'invalid_transition', 'cannot complete an already-completed intervention');

// --- History (multiple interventions) ---
$c2 = CtConservation::create($A, $rec, array('treatment' => 'manutenzione', 'provider' => 'Restauri SRL', 'start_date' => '2026-01-10'));
check($c2['ok'], 'second intervention created');
$hist = CtConservation::historyForRecord($A, $rec);
check(count($hist) === 2, 'conservation history keeps all interventions');
check($hist[0]['start_date'] === '2026-01-10' && $hist[1]['start_date'] === '2025-02-01', 'history ordered newest first');

// --- Tenant scoping ---
check(CtConservation::find(999999, $id) === null, 'record tenant-scoped');
check(CtConservation::historyForRecord(999999, $rec) === array(), 'history tenant-scoped');

// cleanup
foreach (array('ct_conservation_records', 'ct_catalog_records', 'ct_collections', 'ct_entitlements') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "CONSERVATION TEST PASS\n" : "CONSERVATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
