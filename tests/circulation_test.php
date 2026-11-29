<?php
/*
 * CulturaETS — library circulation test.
 * checkout/due/return/renew, availability, permission/privacy.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtEntitlement.php');
require($M . '/CtLibrary.php');
require($M . '/CtHolding.php');
require($M . '/CtCirculation.php');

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
$CID = 99986;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_circulation_loans', 'ct_patrons', 'ct_holdings', 'ct_biblio_records', 'ct_entitlements', 'ct_organization_users') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Biblioteca', $CID);
CtMembership::addOwner($A, 'owner@a');
CtMembership::add($A, 'biblio@a', 'BIBLIOTECARIO');
CtMembership::add($A, 'ro@a', 'READ_ONLY');
CtEntitlement::grant($A, 'BIBLIOTECA');
$rec = CtLibrary::createRecord($A, array('title' => 'Storia di Bari'))['id'];
$copy = CtHolding::addCopy($A, $rec, array('inventory_no' => 'INV-1'))['id'];

// --- Patron (privacy: reuse anagrafica) ---
$p = CtCirculation::createPatron($A, array('patron_ref' => 4242, 'card_no' => 'CARD-1'));
check($p['ok'] && CtCirculation::findPatron($A, $p['id'])['name'] === null && (int) CtCirculation::findPatron($A, $p['id'])['patron_ref'] === 4242, 'patron reuses anagrafica (no duplicate name)');
$pid = $p['id'];

// --- Permission gate on checkout ---
check(CtCirculation::checkout($A, 'ro@a', $copy, $pid)['error'] === 'forbidden', 'read-only member cannot check out');
check(CtCirculation::checkout($A, 'stranger@a', $copy, $pid)['error'] === 'forbidden', 'non-member cannot check out');

// --- Checkout (bibliotecario) ---
$loan = CtCirculation::checkout($A, 'biblio@a', $copy, $pid, array('checkout_date' => '2025-03-01', 'due_date' => '2025-03-31'));
check($loan['ok'], 'librarian checks out a copy');
$lid = $loan['id'];
check(CtHolding::find($A, $copy)['status'] === 'ON_LOAN', 'copy marked ON_LOAN (availability updated)');
check(CtHolding::availableCount($A, $rec) === 0, 'no available copies while on loan');

// --- Availability enforced: cannot check out a non-available copy ---
$p2 = CtCirculation::createPatron($A, array('name' => 'Ospite'))['id'];
check(CtCirculation::checkout($A, 'biblio@a', $copy, $p2)['error'] === 'not_available', 'cannot check out a copy already on loan');

// --- Renew (capped) ---
$r1 = CtCirculation::renew($A, 'biblio@a', $lid, '2025-04-30');
check($r1['ok'] && $r1['renew_count'] === 1, 'loan renewed');
check(CtCirculation::findLoan($A, $lid)['due_date'] === '2025-04-30', 'due date extended');
check(CtCirculation::renew($A, 'biblio@a', $lid, '2025-04-01')['error'] === 'due_must_extend', 'renewal must extend the due date');
CtCirculation::renew($A, 'biblio@a', $lid, '2025-05-31');
CtCirculation::renew($A, 'biblio@a', $lid, '2025-06-30');
$capped = CtCirculation::renew($A, 'biblio@a', $lid, '2025-07-31');
check($capped['error'] === 'renew_limit', 'renewals capped at the maximum');

// --- Return frees the copy ---
check(CtCirculation::checkin($A, 'biblio@a', $lid, '2025-06-15')['ok'], 'copy returned');
check(CtCirculation::findLoan($A, $lid)['status'] === 'RETURNED' && CtCirculation::findLoan($A, $lid)['return_date'] === '2025-06-15', 'loan marked returned with date');
check(CtHolding::find($A, $copy)['status'] === 'AVAILABLE' && CtHolding::availableCount($A, $rec) === 1, 'copy available again after return');
check(CtCirculation::checkin($A, 'biblio@a', $lid)['error'] === 'not_out', 'cannot return an already-returned loan');

// --- Privacy: borrowing history gated by permission ---
check(count(CtCirculation::patronLoans($A, 'owner@a', $pid)) === 1, 'authorized user can view patron loans');
check(CtCirculation::patronLoans($A, 'ro@a', $pid) === array(), 'read-only member cannot view borrowing history (privacy)');
check(CtCirculation::patronLoans($A, 'stranger@a', $pid) === array(), 'non-member cannot view borrowing history');

// --- Validation ---
check(CtCirculation::checkout($A, 'biblio@a', 999999, $pid)['error'] === 'holding_not_found', 'checkout requires an existing copy');
check(CtCirculation::checkout($A, 'biblio@a', $copy, 999999)['error'] === 'patron_not_found', 'checkout requires an existing patron');

// cleanup
foreach (array('ct_circulation_loans', 'ct_patrons', 'ct_holdings', 'ct_biblio_records', 'ct_entitlements', 'ct_organization_users') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "CIRCULATION TEST PASS\n" : "CIRCULATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
