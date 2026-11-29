<?php
/*
 * CulturaETS — accounting adapter smoke / quadrature-integrity test.
 * existing accounting reused, permission/tenant, no second ledger.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtSubscription.php');
require($M . '/CtAccounting.php');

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
$CID = 99972;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_organization_users', 'ct_subscriptions') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$org = CtOrganization::create('Ente Conti', $CID);
CtMembership::addOwner($org, 'owner@t.test');
CtMembership::add($org, 'ro@t.test', 'READ_ONLY');
CtSubscription::upsert($org, array('status' => 'active'));

// --- Existing accounting reused: all screens reachable (real GAzie files) ---
$ep = CtAccounting::entryPoints($org, 'owner@t.test');
$byKey = array();
foreach ($ep as $e) {
    $byKey[$e['key']] = $e;
}
foreach (array('prima_nota', 'pdc', 'scadenzario', 'banca_cassa', 'cespiti') as $k) {
    check(isset($byKey[$k]), "accounting screen reachable: $k");
    check(isset($byKey[$k]) && is_file(CtAccounting::gaziePath($byKey[$k]['module'])), "GAzie screen exists for $k (not a placeholder)");
    check(isset($byKey[$k]) && $byKey[$k]['company_id'] === $CID, "$k scoped to tenant company");
}

// --- Permission/tenant: read-only member and non-member get nothing ---
check(CtAccounting::entryPoints($org, 'ro@t.test') === array(), 'read-only member has no accounting access (no accounting.view)');
check(CtAccounting::entryPoints($org, 'stranger@t.test') === array(), 'non-member gets no accounting entry points');

// no active subscription -> base module not entitled -> no access even for owner
$CID2 = 99973;
$o2 = CtOrganization::byCompanyId($CID2);
if ($o2) {
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o2['id']);
}
$org2 = CtOrganization::create('Senza Sub', $CID2);
CtMembership::addOwner($org2, 'owner2@t.test');
check(CtAccounting::entryPoints($org2, 'owner2@t.test') === array(), 'no accounting access without an active base subscription');

// --- No second ledger: posting delegated to GAzie, no local ledger tables, no post writer ---
check(CtAccounting::hasSecondLedger() === false, 'no local accounting/ledger tables');
check(CtAccounting::reusesGazieLedger() === true, 'single ledger: quadrature stays in GAzie contabilità');
check(method_exists('CtAccounting', 'post') === false, 'adapter cannot post accounting rows (no double ledger)');

// cleanup
foreach (array($org, $org2) as $oid) {
    foreach (array('ct_organization_users', 'ct_subscriptions') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}

echo ($failures === 0 ? "ACCOUNTING SMOKE TEST PASS\n" : "ACCOUNTING SMOKE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
