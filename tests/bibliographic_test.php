<?php
/*
 * CulturaETS — library bibliographic core test.
 * record/authors-authority foundation/identifiers, tenant.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtLibrary.php');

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
$CIDA = 99998;
$CIDB = 99999;
foreach (array($CIDA, $CIDB) as $cid) {
    $o = CtOrganization::byCompanyId($cid);
    if ($o) {
        $oid = (int) $o['id'];
        foreach (array('ct_biblio_authors', 'ct_biblio_records', 'ct_entitlements') as $t) {
            mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
        }
        mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
    }
}
$A = CtOrganization::create('Biblioteca A', $CIDA);
$B = CtOrganization::create('Biblioteca B', $CIDB);

// --- Entitlement gate ---
check(CtLibrary::isEnabled($A) === false, 'library disabled without entitlement');
check(CtLibrary::createRecord($A, array('title' => 'X'))['error'] === 'not_entitled', 'cannot create record without BIBLIOTECA entitlement');
CtEntitlement::grant($A, 'BIBLIOTECA');
CtEntitlement::grant($B, 'BIBLIOTECA');
check(CtLibrary::isEnabled($A) === true, 'library enabled once entitled');

// --- Record with identifiers ---
$r = CtLibrary::createRecord($A, array('title' => 'Storia di Bari', 'record_type' => 'BOOK', 'language' => 'it', 'publisher' => 'Laterza', 'pub_year' => 1998, 'isbn' => '978-88-420-1234-5'));
check($r['ok'], 'bibliographic record created');
$rec = CtLibrary::findRecord($A, $r['id']);
check($rec['title'] === 'Storia di Bari' && (int) $rec['pub_year'] === 1998, 'title + year stored');
check($rec['isbn'] === '9788842012345', 'ISBN normalized (hyphens stripped)');

// find by ISBN (any formatting)
check((int) CtLibrary::findByIsbn($A, '9788842012345')['id'] === $r['id'], 'record found by ISBN');
check((int) CtLibrary::findByIsbn($A, '978-8842012345')['id'] === $r['id'], 'ISBN lookup ignores formatting');

// --- Identifier validation ---
check(CtLibrary::createRecord($A, array('title' => 'X', 'isbn' => '123'))['error'] === 'invalid_isbn', 'invalid ISBN rejected');
check(CtLibrary::createRecord($A, array('title' => 'X', 'issn' => 'ABCD'))['error'] === 'invalid_issn', 'invalid ISSN rejected');
$per = CtLibrary::createRecord($A, array('title' => 'Rivista', 'record_type' => 'PERIODICAL', 'issn' => '20493630'));
check($per['ok'] && CtLibrary::findRecord($A, $per['id'])['issn'] === '2049-3630', 'ISSN normalized to NNNN-NNNC');
check(CtLibrary::createRecord($A, array('title' => 'X', 'record_type' => 'ZZ'))['error'] === 'invalid_record_type', 'invalid record type rejected');
check(CtLibrary::createRecord($A, array('title' => ''))['error'] === 'missing_title', 'missing title rejected');

// --- Authors: authority foundation (reuse anagrafica or standalone) ---
$a1 = CtLibrary::addAuthor($A, $r['id'], array('author_ref' => 4242, 'role' => 'AUTHOR'));
check($a1['ok'], 'author added by anagrafica reference');
$authors = CtLibrary::authors($A, $r['id']);
check((int) $authors[0]['author_ref'] === 4242 && $authors[0]['name'] === null, 'referenced author stores no duplicate name');
$a2 = CtLibrary::addAuthor($A, $r['id'], array('name' => 'Autore Storico', 'role' => 'EDITOR'));
check($a2['ok'] && count(CtLibrary::authors($A, $r['id'])) === 2, 'standalone author added');
check(CtLibrary::addAuthor($A, $r['id'], array())['error'] === 'need_ref_or_name', 'author needs ref or name');
check(CtLibrary::addAuthor($A, $r['id'], array('name' => 'X', 'role' => 'ZZ'))['error'] === 'invalid_role', 'invalid author role rejected');
check(CtLibrary::addAuthor($A, 999999, array('name' => 'X'))['error'] === 'record_not_found', 'author requires an existing record');

// --- Tenant scoping ---
check(CtLibrary::findRecord($B, $r['id']) === null, 'record tenant-scoped');
check(CtLibrary::findByIsbn($B, '9788842012345') === null, 'ISBN lookup tenant-scoped');

// cleanup
foreach (array($A, $B) as $oid) {
    foreach (array('ct_biblio_authors', 'ct_biblio_records', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}

echo ($failures === 0 ? "BIBLIOGRAPHIC TEST PASS\n" : "BIBLIOGRAPHIC TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
