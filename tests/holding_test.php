<?php
/*
 * CulturaETS — library holdings/copies test.
 * copy separate from bibliographic record, unique inventory per org, status.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtLibrary.php');
require($M . '/CtHolding.php');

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
$CIDA = 99988;
$CIDB = 99987;
foreach (array($CIDA, $CIDB) as $cid) {
    $o = CtOrganization::byCompanyId($cid);
    if ($o) {
        $oid = (int) $o['id'];
        foreach (array('ct_holdings', 'ct_biblio_records', 'ct_entitlements') as $t) {
            mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
        }
        mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
    }
}
$A = CtOrganization::create('Biblioteca A', $CIDA);
$B = CtOrganization::create('Biblioteca B', $CIDB);
CtEntitlement::grant($A, 'BIBLIOTECA');
CtEntitlement::grant($B, 'BIBLIOTECA');
$rec = CtLibrary::createRecord($A, array('title' => 'Storia di Bari'))['id'];

// --- Copy separate from bibliographic record: multiple copies per record ---
$c1 = CtHolding::addCopy($A, $rec, array('inventory_no' => 'INV-001', 'location' => 'Scaffale A'));
$c2 = CtHolding::addCopy($A, $rec, array('inventory_no' => 'INV-002', 'location' => 'Scaffale A'));
check($c1['ok'] && $c2['ok'], 'two copies added for one record');
check(count(CtHolding::copiesForRecord($A, $rec)) === 2, 'record has two copies (copies separate from record)');
check(CtHolding::find($A, $c1['id'])['status'] === 'AVAILABLE', 'copy defaults to AVAILABLE');

// --- Unique inventory per org ---
check(CtHolding::addCopy($A, $rec, array('inventory_no' => 'INV-001'))['error'] === 'duplicate_inventory', 'duplicate inventory number rejected');
// same inventory number allowed in a different org (separate namespace)
$recB = CtLibrary::createRecord($B, array('title' => 'Altro'))['id'];
check(CtHolding::addCopy($B, $recB, array('inventory_no' => 'INV-001'))['ok'], 'same inventory number allowed in another org');

// --- Validation ---
check(CtHolding::addCopy($A, 999999, array('inventory_no' => 'X'))['error'] === 'record_not_found', 'copy requires an existing record');
check(CtHolding::addCopy($A, $rec, array('inventory_no' => ''))['error'] === 'missing_inventory_no', 'missing inventory number rejected');
check(CtHolding::addCopy($A, $rec, array('inventory_no' => 'X', 'status' => 'ZZ'))['error'] === 'invalid_status', 'invalid status rejected');

// --- Status transitions + availability ---
check(CtHolding::availableCount($A, $rec) === 2, 'two available copies');
check(CtHolding::setStatus($A, $c1['id'], 'ON_LOAN')['ok'], 'copy set ON_LOAN');
check(CtHolding::availableCount($A, $rec) === 1, 'available count drops after loan');
check(CtHolding::setStatus($A, $c1['id'], 'BOGUS')['error'] === 'invalid_status', 'invalid status transition rejected');
check(CtHolding::setLocation($A, $c1['id'], 'Deposito') && CtHolding::find($A, $c1['id'])['location'] === 'Deposito', 'location updated');

// --- Inventory lookup ---
check((int) CtHolding::byInventory($A, 'INV-002')['id'] === $c2['id'], 'copy found by inventory number');

// --- Tenant scoping ---
check(CtHolding::find($B, $c1['id']) === null, 'copy tenant-scoped');
check(CtHolding::byInventory($B, 'INV-002') === null, 'inventory lookup tenant-scoped');

// cleanup
foreach (array($A, $B) as $oid) {
    foreach (array('ct_holdings', 'ct_biblio_records', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}

echo ($failures === 0 ? "HOLDING TEST PASS\n" : "HOLDING TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
