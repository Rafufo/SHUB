<?php
/*
 * CulturaETS — MARC mapping/import review test.
 * mapping traceable, user selects result, local holding fields separate.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtLibrary.php');
require($M . '/CtMarcImport.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}
function traced($trace, $field, $source)
{
    foreach ($trace as $t) {
        if ($t['field'] === $field && $t['source'] === $source) {
            return true;
        }
    }
    return false;
}

$db = CtDb::conn();
$CID = 99985;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_biblio_authors', 'ct_biblio_records', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Biblioteca', $CID);
CtEntitlement::grant($A, 'BIBLIOTECA');

// A MARC21 record (one of possibly several candidates the user chose).
$marc = array('fields' => array(
    array('tag' => '245', 'subfields' => array('a' => 'Storia di Bari', 'b' => 'dalle origini')),
    array('tag' => '020', 'subfields' => array('a' => '978-88-420-1234-5')),
    array('tag' => '264', 'subfields' => array('b' => 'Laterza', 'c' => '1998.')),
    array('tag' => '041', 'subfields' => array('a' => 'ita')),
    array('tag' => '100', 'subfields' => array('a' => 'Rossi, Mario')),
    array('tag' => '700', 'subfields' => array('a' => 'Bianchi, Lucia')),
    // holding-like data that must NOT be imported into the bibliographic record
    array('tag' => '852', 'subfields' => array('p' => 'INV-999', 'c' => 'Scaffale B')),
));

// --- Mapping + trace ---
$mapped = CtMarcImport::mapRecord($marc);
check($mapped['fields']['title'] === 'Storia di Bari' && $mapped['fields']['subtitle'] === 'dalle origini', '245$a/$b -> title/subtitle');
check($mapped['fields']['isbn'] === '978-88-420-1234-5' && $mapped['fields']['publisher'] === 'Laterza', '020/264 -> isbn/publisher');
check($mapped['fields']['pub_year'] === 1998, '264$c -> pub_year (4-digit extracted)');
check($mapped['fields']['language'] === 'ita', '041$a -> language');
check(count($mapped['authors']) === 2 && $mapped['authors'][0]['role'] === 'AUTHOR' && $mapped['authors'][1]['role'] === 'CONTRIBUTOR', '100/700 -> authors with roles');

// traceability
check(traced($mapped['trace'], 'title', '245$a'), 'trace records title <- 245$a');
check(traced($mapped['trace'], 'isbn', '020$a'), 'trace records isbn <- 020$a');
check(traced($mapped['trace'], 'author', '100$a'), 'trace records author <- 100$a');

// --- Local holding fields separate: 852 not mapped into bibliographic fields ---
check(!isset($mapped['fields']['inventory_no']) && !isset($mapped['fields']['location']), 'holding fields (852) not imported into bibliographic record');

// --- Import selected record ---
$imp = CtMarcImport::importSelected($A, $marc);
check($imp['ok'] && $imp['record_id'] > 0, 'selected record imported');
$rec = CtLibrary::findRecord($A, $imp['record_id']);
check($rec['title'] === 'Storia di Bari' && $rec['isbn'] === '9788842012345', 'imported bibliographic record persisted (ISBN normalized)');
check(count(CtLibrary::authors($A, $imp['record_id'])) === 2, 'authors imported');
// the imported record has no holding: holdings are added separately
check(CtHoldingExists($db, $A, $imp['record_id']) === 0, 'no holding created by bibliographic import (kept separate)');

// --- Import needs a title ---
$noTitle = CtMarcImport::importSelected($A, array('fields' => array(array('tag' => '020', 'subfields' => array('a' => '9788842012345')))));
check($noTitle['error'] === 'missing_title', 'import without a title rejected');

function CtHoldingExists($db, $org, $recId)
{
    $r = mysqli_query($db, "SHOW TABLES LIKE 'ct_holdings'");
    if (!$r || mysqli_num_rows($r) === 0) {
        return 0;
    }
    $row = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_holdings WHERE org_id=$org AND record_id=$recId"));
    return (int) $row[0];
}

// cleanup
foreach (array('ct_biblio_authors', 'ct_biblio_records', 'ct_entitlements') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "MARC IMPORT TEST PASS\n" : "MARC IMPORT TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
