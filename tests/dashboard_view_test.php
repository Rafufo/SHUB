<?php
/*
 * CulturaETS — dashboard UI + quick actions feature test.
 * required base widgets, quick actions permission-aware, responsive.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtSubscription.php');
require($M . '/CtEntitlement.php');
require($M . '/CtDashboardView.php');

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
$CID = 99965;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_entitlements', 'ct_documents') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$org = CtOrganization::create('Ente Dashboard', $CID);
CtMembership::addOwner($org, 'owner@t.test');
CtMembership::add($org, 'ro@t.test', 'READ_ONLY');
CtSubscription::upsert($org, array('status' => 'active'));
mysqli_query($db, "INSERT INTO ct_documents (org_id, doc_key, doc_type, created_at) VALUES ($org,'statuto','STATUTO',NOW())");

// --- Required base widgets present with real values ---
$html = CtDashboardView::render($org, 'owner@t.test', 'Ente Dashboard');
foreach (array('Membri attivi', 'Documenti', 'In elaborazione', 'Eventi timeline', 'Abbonamento') as $lbl) {
    check(strpos($html, $lbl) !== false, "base widget present: $lbl");
}
check(strpos($html, 'ct-widget-val">1<') !== false, 'documents widget shows the real count (1)');
check(strpos($html, 'Attivo') !== false, 'subscription widget shows real status');
check(strpos($html, 'Ente Dashboard') !== false, 'tenant name shown (shell integrated)');

// --- Quick actions permission-aware: owner sees manage actions ---
$qaOwner = CtDashboardView::quickActions($org, 'owner@t.test');
$routesOwner = array_map(function ($a) { return $a['route']; }, $qaOwner);
check(in_array('accounting/new', $routesOwner, true) && in_array('documentale/upload', $routesOwner, true), 'owner quick actions include manage actions');
check(strpos($html, 'app.php?r=' . rawurlencode('accounting/new')) !== false, 'owner dashboard renders quick action buttons');

// READ_ONLY: no manage quick actions
$qaRo = CtDashboardView::quickActions($org, 'ro@t.test');
check($qaRo === array(), 'read-only member has no manage quick actions');
$htmlRo = CtDashboardView::render($org, 'ro@t.test', 'Ente Dashboard');
check(strpos($htmlRo, rawurlencode('accounting/new')) === false, 'read-only dashboard hides manage quick actions');
check(strpos($htmlRo, 'Membri attivi') !== false, 'read-only still sees required base widgets');

// --- Responsive ---
check(strpos($html, '@media (max-width:560px)') !== false, 'dashboard widgets are responsive');

// --- Empty org: widgets render zeros, no fake values, no crash ---
$CID2 = 99966;
$o2 = CtOrganization::byCompanyId($CID2);
if ($o2) {
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o2['id']);
}
$org2 = CtOrganization::create('Vuota', $CID2);
CtMembership::addOwner($org2, 'owner2@t.test');
$htmlEmpty = CtDashboardView::render($org2, 'owner2@t.test', 'Vuota');
check(strpos($htmlEmpty, 'ct-widget-val">0<') !== false, 'empty org widgets show zero');
check(strpos($htmlEmpty, '&#8212;') !== false || strpos($htmlEmpty, '—') !== false, 'no subscription shows dash, not a fake status');

// cleanup
foreach (array($org, $org2) as $oid) {
    foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_entitlements', 'ct_documents') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}

echo ($failures === 0 ? "DASHBOARD VIEW TEST PASS\n" : "DASHBOARD VIEW TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
