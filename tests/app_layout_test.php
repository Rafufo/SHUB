<?php
/*
 * CulturaETS — authenticated layout / sidebar access test.
 * consistent layout, tenant name, responsive sidebar, no inaccessible module links.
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
$CID = 99961;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = " . (int) $o['id']);
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Associazione Cultura Viva', $CID);
CtMembership::addOwner($org, 'owner@t.test');
CtMembership::add($org, 'ro@t.test', 'READ_ONLY');
CtSubscription::upsert($org, array('status' => 'active'));

// --- Flatten helper: routes present in accessible nav ---
function routes($nav)
{
    $r = array();
    foreach ($nav as $s) {
        foreach ($s['items'] as $it) {
            $r[] = $it['route'];
        }
    }
    return $r;
}

// --- Owner, base subscription only: base modules visible, add-ons hidden ---
$navOwner = CtAppLayout::accessibleNav($org, 'owner@t.test');
$ro = routes($navOwner);
check(in_array('dashboard', $ro, true), 'dashboard always present for a member');
check(in_array('organization', $ro, true) && in_array('accounting', $ro, true), 'base modules listed for owner');
check(!in_array('runts', $ro, true) && !in_array('collection', $ro, true), 'add-on modules hidden without entitlement');

// --- Grant ETS entitlement -> RUNTS/governance appear ---
CtEntitlement::grant($org, 'ETS');
$ro2 = routes(CtAppLayout::accessibleNav($org, 'owner@t.test'));
check(in_array('runts', $ro2, true) && in_array('governance', $ro2, true), 'ETS modules appear once entitled');
check(!in_array('collection', $ro2, true), 'still no MUSEO module without its entitlement');

// --- Permission gate: READ_ONLY member sees org but not accounting (entitled but no permission) ---
$roRO = routes(CtAppLayout::accessibleNav($org, 'ro@t.test'));
check(in_array('organization', $roRO, true), 'read-only member sees organization (org.view)');
check(!in_array('accounting', $roRO, true), 'read-only member does NOT see accounting (no permission) though org is entitled');
check(!in_array('governance', $roRO, true), 'read-only member does not see ETS governance');

// --- Non-member: no nav at all ---
check(routes(CtAppLayout::accessibleNav($org, 'stranger@t.test')) === array(), 'non-member gets an empty sidebar');

// --- Render: consistent layout + tenant name + responsive sidebar + only accessible links ---
$html = CtAppLayout::render(array('org_id' => $org, 'user' => 'owner@t.test', 'tenant' => 'Associazione Cultura Viva', 'active' => 'organization', 'title' => 'Organizzazione'), '<h1>Org</h1>');
check(strpos($html, '<!doctype html>') === 0 && strpos($html, 'ct-topbar') !== false && strpos($html, 'ct-sidebar') !== false, 'consistent shell (topbar + sidebar) rendered');
check(strpos($html, 'Associazione Cultura Viva') !== false, 'tenant name shown in topbar');
check(strpos($html, '@media (max-width:820px)') !== false && strpos($html, 'ct-burger') !== false, 'responsive sidebar (media query + burger toggle)');
check(strpos($html, 'aria-current="page"') !== false, 'active route marked');
check(strpos($html, 'r=collection') === false && strpos($html, 'r=organization') !== false, 'rendered links contain only accessible modules');
// every rendered module link must be access-checked
check(strpos($html, 'r=runts') !== false, 'entitled ETS link present in rendered sidebar');

// XSS safety on tenant name
$xss = CtAppLayout::render(array('org_id' => $org, 'user' => 'owner@t.test', 'tenant' => '<script>x</script>', 'active' => 'dashboard'), '');
check(strpos($xss, '<script>x</script>') === false, 'tenant name is HTML-escaped');

// cleanup
foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_entitlements') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $org");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");

echo ($failures === 0 ? "APP LAYOUT TEST PASS\n" : "APP LAYOUT TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
