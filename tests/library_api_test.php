<?php
/*
 * CulturaETS — library read API test.
 * tenant/private API and public catalog projection, pagination/filter, no patron history leakage.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtEntitlement.php');
require($M . '/CtLibrary.php');
require($M . '/CtHolding.php');
require($M . '/CtCirculation.php');
require($M . '/CtLibraryApi.php');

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
$CID = 99983;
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

// 25 records for pagination
for ($i = 1; $i <= 25; $i++) {
    $t = sprintf('Volume %02d', $i);
    $r = CtLibrary::createRecord($A, array('title' => $t, 'record_type' => 'BOOK'))['id'];
    CtHolding::addCopy($A, $r, array('inventory_no' => 'INV-' . $i));
    if ($i === 1) {
        $first = $r;
        $firstCopy = CtHolding::copiesForRecord($A, $r)[0]['id'];
    }
}
CtLibrary::addAuthor($A, $first, array('name' => 'Autore Uno'));

// --- Pagination ---
$p1 = CtLibraryApi::publicCatalog($A, array('per_page' => 10, 'page' => 1));
check($p1['total'] === 25 && count($p1['items']) === 10 && $p1['page'] === 1, 'page 1 returns 10 of 25');
$p3 = CtLibraryApi::publicCatalog($A, array('per_page' => 10, 'page' => 3));
check(count($p3['items']) === 5, 'last page returns the remainder');
$capped = CtLibraryApi::publicCatalog($A, array('per_page' => 1000));
check($capped['per_page'] === 100, 'per_page capped at 100');

// --- Filters ---
check(count(CtLibraryApi::publicCatalog($A, array('q' => 'Volume 01'))['items']) === 1, 'title filter');
check(count(CtLibraryApi::publicCatalog($A, array('author' => 'Autore Uno'))['items']) === 1, 'author filter');
check(CtLibraryApi::publicCatalog($A, array('record_type' => 'PERIODICAL'))['total'] === 0, 'type filter with no match');

// --- Public projection: availability + no internal-only fields like copies ---
$item = CtLibraryApi::publicCatalog($A, array('q' => 'Volume 01'))['items'][0];
check(isset($item['availability']) && $item['availability']['total'] === 1, 'public item exposes aggregate availability');
check(!isset($item['copies']), 'public projection omits per-copy holding details');

// --- Private projection: internal fields + copies, still no patron data ---
$priv = CtLibraryApi::privateCatalog($A, array('q' => 'Volume 01'))['items'][0];
check(isset($priv['copies']) && count($priv['copies']) === 1 && array_key_exists('publisher', $priv), 'private projection includes copies + internal fields');

// --- No patron history leakage even with an active loan ---
$patron = CtCirculation::createPatron($A, array('patron_ref' => 4242))['id'];
CtCirculation::checkout($A, 'owner@a', $firstCopy, $patron, array('due_date' => date('Y-m-d', strtotime('+30 days'))));
$pubFlat = json_encode(CtLibraryApi::publicCatalog($A));
$privFlat = json_encode(CtLibraryApi::privateCatalog($A));
check(strpos($pubFlat, 'patron') === false && strpos($pubFlat, '4242') === false, 'public API leaks no patron data');
check(strpos($privFlat, 'patron') === false && strpos($privFlat, '4242') === false && strpos($privFlat, 'borrow') === false, 'private API leaks no patron/borrowing history');
// availability still correct after loan
$aft = CtLibraryApi::publicCatalog($A, array('q' => 'Volume 01'))['items'][0];
check($aft['availability']['available'] === 0, 'availability reflects the loan (0 available)');

// --- Tenant scoping ---
check(CtLibraryApi::publicCatalog(999999)['total'] === 0, 'API tenant-scoped');

// cleanup
foreach (array('ct_circulation_loans', 'ct_patrons', 'ct_holdings', 'ct_biblio_authors', 'ct_biblio_records', 'ct_entitlements', 'ct_organization_users') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "LIBRARY API TEST PASS\n" : "LIBRARY API TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
