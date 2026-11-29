<?php
/*
 * CulturaETS — products/services adapter smoke test.
 * existing product/service logic reused, tenant-safe, CulturaETS navigation coherent.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtProducts.php');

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
$CIDA = 99969;
$CIDB = 99970;
foreach (array($CIDA, $CIDB) as $cid) {
    $o = CtOrganization::byCompanyId($cid);
    if ($o) {
        mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
    }
}
$A = CtOrganization::create('Org A', $CIDA);
$B = CtOrganization::create('Org B', $CIDB);

// --- Existing product/service logic reused (no local catalog tables) ---
check(!CtProducts::hasLocalCatalog(), 'no local product/service tables (logic reused from GAzie)');
check(CtProducts::reusesGazie() === true, 'products/services delegated to GAzie articoli');

// --- Tenant-safe mapping ---
check(CtProducts::gazieCompanyId($A) === $CIDA && CtProducts::gazieCompanyId($B) === $CIDB, 'each org maps to its own GAzie company');
check(CtProducts::gazieCompanyId(0) === 0, 'unknown org -> no company');

// --- Coherent navigation entry points into real GAzie screens ---
$ep = CtProducts::entryPoints($A);
$byKey = array();
foreach ($ep as $e) {
    $byKey[$e['key']] = $e;
}
check(isset($byKey['articoli']) && isset($byKey['categorie']), 'articoli + categorie entry points exposed');
check($byKey['articoli']['module'] === 'magazz/admin_artico.php', 'articoli targets GAzie native module');
check($byKey['articoli']['company_id'] === $CIDA, 'entry point scoped to tenant company');
check(is_file(CtProducts::gaziePath(CtProducts::GAZIE_ARTICOLI)), 'GAzie articoli screen exists (real entry point)');
check(is_file(CtProducts::gaziePath(CtProducts::GAZIE_CATEGORIE)), 'GAzie categorie screen exists (real entry point)');

// --- Cross-tenant isolation ---
check(CtProducts::entryPoints($B)[0]['company_id'] === $CIDB, 'org B entry points carry org B company');

// cleanup
foreach (array($A, $B) as $oid) {
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}

echo ($failures === 0 ? "PRODUCT/SERVICE SMOKE TEST PASS\n" : "PRODUCT/SERVICE SMOKE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
