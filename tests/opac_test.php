<?php
/*
 * CulturaETS — public OPAC test.
 * public routes, filters, no private patron data, availability correct.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtEntitlement.php');
require($M . '/CtLibrary.php');
require($M . '/CtHolding.php');
require($M . '/CtCirculation.php');
require($M . '/CtOpac.php');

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
$CID = 99984;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_circulation_loans', 'ct_patrons', 'ct_holdings', 'ct_biblio_authors', 'ct_biblio_records', 'ct_entitlements', 'ct_organization_users') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Biblioteca', $CID);
CtMembership::addOwner($A, 'owner@a');
CtEntitlement::grant($A, 'BIBLIOTECA');

$rec1 = CtLibrary::createRecord($A, array('title' => 'Storia di Bari', 'record_type' => 'BOOK', 'isbn' => '9788842012345'))['id'];
CtLibrary::addAuthor($A, $rec1, array('name' => 'Mario Rossi'));
$rec2 = CtLibrary::createRecord($A, array('title' => 'Poesie', 'record_type' => 'BOOK'))['id'];
CtLibrary::addAuthor($A, $rec2, array('name' => 'Lucia Bianchi'));

// 2 copies of rec1, 1 copy of rec2
$c1 = CtHolding::addCopy($A, $rec1, array('inventory_no' => 'A1'))['id'];
CtHolding::addCopy($A, $rec1, array('inventory_no' => 'A2'));
CtHolding::addCopy($A, $rec2, array('inventory_no' => 'B1'));

// --- Search + filters ---
check(count(CtOpac::search($A)) === 2, 'search returns all records');
$byTitle = CtOpac::search($A, array('q' => 'Storia'));
check(count($byTitle) === 1 && (int) $byTitle[0]['id'] === $rec1, 'title filter');
check(count(CtOpac::search($A, array('isbn' => '978-8842012345'))) === 1, 'isbn filter (formatting-agnostic)');
check(count(CtOpac::search($A, array('author' => 'Bianchi'))) === 1, 'author filter');
check(CtOpac::search($A, array('q' => 'inesistente')) === array(), 'no match returns empty');

// --- Availability correct ---
$s1 = CtOpac::search($A, array('q' => 'Storia'))[0];
check($s1['total_copies'] === 2 && $s1['available_copies'] === 2, 'availability shows 2/2 before any loan');

// check out one copy of rec1 -> availability drops
$patron = CtCirculation::createPatron($A, array('patron_ref' => 4242))['id'];
CtCirculation::checkout($A, 'owner@a', $c1, $patron, array('due_date' => date('Y-m-d', strtotime('+30 days'))));
$det = CtOpac::detail($A, $rec1);
check($det['availability']['total'] === 2 && $det['availability']['available'] === 1, 'availability reflects the active loan (1 of 2)');

// --- Detail + no private patron data ---
check($det['title'] === 'Storia di Bari' && count($det['authors']) === 1 && $det['authors'][0]['name'] === 'Mario Rossi', 'detail returns bibliographic data + authors');
$flat = json_encode($det);
check(strpos($flat, 'patron') === false && strpos($flat, 'borrower') === false && strpos($flat, '4242') === false, 'detail exposes no patron/borrower data');
$searchFlat = json_encode(CtOpac::search($A));
check(strpos($searchFlat, 'patron') === false && strpos($searchFlat, '4242') === false, 'search results expose no patron data');

// --- Withdrawn copy excluded from total ---
$c3 = CtHolding::addCopy($A, $rec2, array('inventory_no' => 'B2'))['id'];
CtHolding::setStatus($A, $c3, 'WITHDRAWN');
$av2 = CtOpac::availability($A, $rec2);
check($av2['total'] === 1, 'withdrawn copies excluded from total');

// --- Detail for missing record ---
check(CtOpac::detail($A, 999999) === null, 'missing record detail is null');

// cleanup
foreach (array('ct_circulation_loans', 'ct_patrons', 'ct_holdings', 'ct_biblio_authors', 'ct_biblio_records', 'ct_entitlements', 'ct_organization_users') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "OPAC TEST PASS\n" : "OPAC TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
