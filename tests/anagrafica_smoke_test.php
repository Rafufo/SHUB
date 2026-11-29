<?php
/*
 * CulturaETS — anagrafiche adapter smoke test.
 * no duplicated customer/supplier master data, tenant mapping correct, coherent entry points.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtAnagrafiche.php');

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
$CIDA = 99967;
$CIDB = 99968;
foreach (array($CIDA, $CIDB) as $cid) {
    $o = CtOrganization::byCompanyId($cid);
    if ($o) {
        mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
    }
}
$A = CtOrganization::create('Org A', $CIDA);
$B = CtOrganization::create('Org B', $CIDB);

// --- No duplicated master data: CulturaETS reuses GAzie ---
check(!CtAnagrafiche::hasLocalMasterData(), 'no local customer/supplier tables (master data not duplicated)');
check(CtAnagrafiche::reusesGazie() === true, 'anagrafiche delegated to GAzie');

// --- Tenant mapping correct: org -> its own GAzie company id ---
check(CtAnagrafiche::gazieCompanyId($A) === $CIDA, 'org A maps to its GAzie company id');
check(CtAnagrafiche::gazieCompanyId($B) === $CIDB, 'org B maps to its GAzie company id');
check(CtAnagrafiche::gazieCompanyId(0) === 0, 'unknown org maps to no company');

// --- Coherent entry points into real GAzie screens ---
$ep = CtAnagrafiche::entryPoints($A);
$byKey = array();
foreach ($ep as $e) {
    $byKey[$e['key']] = $e;
}
check(isset($byKey['clienti']) && isset($byKey['fornitori']), 'clienti + fornitori entry points exposed');
check($byKey['clienti']['company_id'] === $CIDA && $byKey['fornitori']['company_id'] === $CIDA, 'entry points scoped to the tenant company');
check($byKey['clienti']['module'] === 'vendit/admin_client.php' && $byKey['fornitori']['module'] === 'acquis/admin_fornit.php', 'entry points target GAzie native modules');

// entry points are not placeholders: the GAzie screens exist on disk
check(is_file(CtAnagrafiche::gaziePath(CtAnagrafiche::GAZIE_CUSTOMERS)), 'GAzie clienti screen exists (real entry point)');
check(is_file(CtAnagrafiche::gaziePath(CtAnagrafiche::GAZIE_SUPPLIERS)), 'GAzie fornitori screen exists (real entry point)');

// --- Cross-tenant: entry points carry each org's own company ---
$epB = CtAnagrafiche::entryPoints($B);
check($epB[0]['company_id'] === $CIDB, 'org B entry points carry org B company (tenant isolation)');

// cleanup
foreach (array($A, $B) as $oid) {
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}

echo ($failures === 0 ? "ANAGRAFICA SMOKE TEST PASS\n" : "ANAGRAFICA SMOKE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
