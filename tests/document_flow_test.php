<?php
/*
 * CulturaETS — commercial document flow test.
 * preventivo/ordine/DDT/fattura/nota credito reachable, proforma non-fiscal if added,
 * no duplicate fiscal posting.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtCommercialDocs.php');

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
$CID = 99971;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Ente Docs', $CID);

$ep = CtCommercialDocs::entryPoints($org);
$byKey = array();
foreach ($ep as $e) {
    $byKey[$e['key']] = $e;
}

// --- All required document types reachable ---
foreach (array('preventivo', 'ordine', 'ddt', 'fattura', 'nota_credito') as $k) {
    check(isset($byKey[$k]), "document type reachable: $k");
    check(isset($byKey[$k]) && is_file(CtCommercialDocs::gaziePath($byKey[$k]['module'])), "GAzie screen exists for $k (not a placeholder)");
    check(isset($byKey[$k]) && $byKey[$k]['company_id'] === $CID, "$k scoped to tenant company");
    check(isset($byKey[$k]) && strpos($byKey[$k]['url'], 'tipdoc=') !== false, "$k carries a GAzie tipdoc");
}

// --- Proforma non-fiscal if added ---
check(isset($byKey['proforma']), 'proforma entry present');
check($byKey['proforma']['fiscal'] === false && CtCommercialDocs::postsToFiscal('proforma') === false, 'proforma is non-fiscal (no ledger posting)');

// --- Fiscal classification correct ---
check(CtCommercialDocs::postsToFiscal('fattura') === true, 'fattura posts to fiscal ledger');
check(CtCommercialDocs::postsToFiscal('nota_credito') === true, 'nota di credito posts to fiscal ledger');
check(CtCommercialDocs::postsToFiscal('preventivo') === false && CtCommercialDocs::postsToFiscal('ordine') === false, 'preventivo/ordine are non-fiscal');

// --- No duplicate fiscal posting: posting delegated to GAzie, no local doc/posting tables ---
check(CtCommercialDocs::hasLocalDocs() === false, 'no local commercial-document/posting tables');
check(CtCommercialDocs::reusesGazieFiscalPosting() === true, 'fiscal posting delegated to GAzie (no parallel engine)');
check(method_exists('CtCommercialDocs', 'post') === false, 'adapter exposes no posting writer (cannot double-post)');

// cleanup
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");

echo ($failures === 0 ? "DOCUMENT FLOW TEST PASS\n" : "DOCUMENT FLOW TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
