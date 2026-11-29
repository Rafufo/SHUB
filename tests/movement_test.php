<?php
/*
 * CulturaETS — inventory locations + movement history test.
 * current location derived, movement history immutable, workflow.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtMuseum.php');
require($M . '/CtInventory.php');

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
$CID = 99993;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_movements', 'ct_locations', 'ct_catalog_records', 'ct_collections', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Museo', $CID);
CtEntitlement::grant($A, 'MUSEO');
$coll = CtMuseum::createCollection($A, array('name' => 'C'))['id'];
$rec = CtMuseum::addRecord($A, $coll, array('inventory_no' => 'INV-1', 'title' => 'Anfora'))['id'];

$deposito = CtInventory::createLocation($A, array('name' => 'Deposito', 'kind' => 'STORAGE'))['id'];
$sala = CtInventory::createLocation($A, array('name' => 'Sala 1', 'kind' => 'DISPLAY'))['id'];
$prestito = CtInventory::createLocation($A, array('name' => 'Prestito Museo X', 'kind' => 'LOAN'))['id'];

// --- No movements yet -> no current location ---
check(CtInventory::currentLocation($A, $rec) === null, 'no current location before any movement');

// --- First movement into deposito ---
$m1 = CtInventory::move($A, $rec, $deposito, array('moved_at' => '2025-01-10', 'operator' => 'conserv@a'));
check($m1['ok'], 'first movement recorded');
check(CtInventory::currentLocation($A, $rec) === $deposito, 'current location derived = deposito');
check(CtInventory::history($A, $rec)[0]['from_location_id'] === null, 'first movement has null from-location');

// --- Move to sala (from auto-set to current) ---
$m2 = CtInventory::move($A, $rec, $sala, array('moved_at' => '2025-02-01', 'movement_type' => 'EXHIBITION'));
check($m2['ok'] && CtInventory::currentLocation($A, $rec) === $sala, 'current location updated to sala');
$h = CtInventory::history($A, $rec);
check((int) $h[1]['from_location_id'] === $deposito, 'movement from-location auto-set to previous current');

// --- Loan out and return ---
CtInventory::move($A, $rec, $prestito, array('moved_at' => '2025-03-01', 'movement_type' => 'LOAN_OUT'));
CtInventory::move($A, $rec, $deposito, array('moved_at' => '2025-06-01', 'movement_type' => 'RETURN'));
check(CtInventory::currentLocation($A, $rec) === $deposito, 'after return current is deposito again');
check(count(CtInventory::history($A, $rec)) === 4, 'full movement history retained');

// --- Workflow guards ---
check(CtInventory::move($A, $rec, $deposito)['error'] === 'already_at_location', 'cannot move to the current location');
check(CtInventory::move($A, $rec, 999999)['error'] === 'location_not_found', 'unknown location rejected');
check(CtInventory::move($A, 999999, $sala)['error'] === 'record_not_found', 'unknown record rejected');
check(CtInventory::move($A, $rec, $sala, array('movement_type' => 'NOPE'))['error'] === 'invalid_movement_type', 'invalid movement type rejected');

// --- Immutable: no update/delete of movements ---
check(!method_exists('CtInventory', 'updateMovement') && !method_exists('CtInventory', 'deleteMovement'), 'movement history is immutable (no update/delete)');

// --- recordsAtLocation (derived) ---
$rec2 = CtMuseum::addRecord($A, $coll, array('inventory_no' => 'INV-2', 'title' => 'Vaso'))['id'];
CtInventory::move($A, $rec2, $sala, array('moved_at' => '2025-04-01'));
check(CtInventory::recordsAtLocation($A, $sala) === array($rec2), 'records currently at a location derived from latest movements');
check(CtInventory::recordsAtLocation($A, $deposito) === array($rec), 'record back in deposito reflected');

// --- Tenant scoping ---
check(CtInventory::currentLocation(999999, $rec) === null, 'current location tenant-scoped');

// cleanup
foreach (array('ct_movements', 'ct_locations', 'ct_catalog_records', 'ct_collections', 'ct_entitlements') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "MOVEMENT TEST PASS\n" : "MOVEMENT TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
