<?php
/*
 * CulturaETS — dynamic sidebar menu matrix test.
 * base groups visible, add-ons only entitled, permissions hide actions, no placeholder links.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtSubscription.php');
require($M . '/CtEntitlement.php');
require($M . '/CtAppLayout.php');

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
$CID = 99962;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = " . (int) $o['id']);
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Ente Matrix', $CID);
CtMembership::addOwner($org, 'owner@t.test');
CtMembership::add($org, 'tesoriere@t.test', 'TESORIERE');
CtMembership::add($org, 'commercialista@t.test', 'COMMERCIALISTA');
CtSubscription::upsert($org, array('status' => 'active'));

function groups($nav)
{
    $g = array();
    foreach ($nav as $s) {
        $g[] = $s['group'];
    }
    return $g;
}
function moduleActions($nav, $route)
{
    foreach ($nav as $s) {
        foreach ($s['items'] as $it) {
            if ($it['route'] === $route) {
                $acts = array();
                foreach ($it['actions'] as $a) {
                    $acts[] = $a['route'];
                }
                return $acts;
            }
        }
    }
    return null;
}

// --- Base groups visible under active base subscription (no add-ons) ---
$navOwner = CtAppLayout::accessibleNav($org, 'owner@t.test');
$g = groups($navOwner);
check(in_array('Gestione', $g, true), 'base group "Gestione" visible');
check(!in_array('Terzo Settore', $g, true) && !in_array('Cultura & Musei', $g, true), 'add-on groups hidden without entitlement');

// --- Add-ons appear only when entitled ---
CtEntitlement::grant($org, 'ETS');
$g2 = groups(CtAppLayout::accessibleNav($org, 'owner@t.test'));
check(in_array('Terzo Settore', $g2, true), 'ETS group appears once entitled');
check(!in_array('Cultura & Musei', $g2, true), 'CULTURA/MUSEO group still hidden');

// --- Permissions hide actions: TESORIERE sees accounting "new", COMMERCIALISTA does not ---
$navTes = CtAppLayout::accessibleNav($org, 'tesoriere@t.test');
$navCom = CtAppLayout::accessibleNav($org, 'commercialista@t.test');
check(moduleActions($navTes, 'accounting') === array('accounting/new'), 'tesoriere sees the manage action (accounting.manage)');
check(moduleActions($navCom, 'accounting') === array(), 'commercialista sees accounting module but no manage action (view only)');
// both still see the module itself (accounting.view)
check(moduleActions($navCom, 'accounting') !== null, 'commercialista still sees the accounting module link');

// --- No placeholder links: every catalog route is a known dispatcher route ---
$known = CtAppLayout::knownRoutes();
$unknown = array_diff(CtAppLayout::catalogRoutes(), $known);
check($unknown === array(), 'no placeholder links (all catalog routes are known)');

// rendered sidebar: every href points at app.php?r=<known route>
$html = CtAppLayout::render(array('org_id' => $org, 'user' => 'tesoriere@t.test', 'tenant' => 'Ente Matrix', 'active' => 'accounting'), '');
preg_match_all('/app\\.php\\?r=([^"\\&]+)/', $html, $m);
$rendered = array_map('rawurldecode', $m[1]);
$badLinks = array_diff($rendered, $known);
check($badLinks === array(), 'rendered links contain no placeholder routes');
check(in_array('accounting/new', $rendered, true), 'tesoriere sidebar renders the permitted action link');

// commercialista render must NOT contain the manage action
$htmlCom = CtAppLayout::render(array('org_id' => $org, 'user' => 'commercialista@t.test', 'tenant' => 'Ente Matrix', 'active' => 'accounting'), '');
check(strpos($htmlCom, 'accounting/new') === false, 'commercialista sidebar hides the manage action link');

// cleanup
foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_entitlements') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $org");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");

echo ($failures === 0 ? "MENU MATRIX TEST PASS\n" : "MENU MATRIX TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
