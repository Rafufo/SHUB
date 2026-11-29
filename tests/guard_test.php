<?php
/*
 * CulturaETS — module guard (entitlement AND permission) test.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtSubscription.php');
require($M . '/CtEntitlement.php');
require($M . '/CtModuleGuard.php');
require($M . '/CtAppRequest.php');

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
$CID = 99960;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = " . (int) $o['id']);
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Guard Org', $CID);
CtMembership::addOwner($org, 'owner@g.test');
CtMembership::add($org, 'seg@g.test', 'SEGRETERIA');

// --- Base module without active subscription: denied ---
check(!CtModuleGuard::isEntitled($org, 'accounting'), 'base not entitled without active subscription');

// --- Activate base subscription -> base modules entitled ---
CtSubscription::upsert($org, array('status' => 'active'));
check(CtModuleGuard::isEntitled($org, 'accounting'), 'base entitled under active base subscription');
check(CtModuleGuard::canAccess($org, 'owner@g.test', 'accounting', 'accounting.view'), 'owner accesses base module');

// --- Add-on requires entitlement (even for owner) ---
check(!CtModuleGuard::canAccess($org, 'owner@g.test', 'governance', 'governance.view'), 'no access to add-on without entitlement');
CtEntitlement::grant($org, 'ETS');
check(CtModuleGuard::canAccess($org, 'owner@g.test', 'governance', 'governance.view'), 'owner accesses ETS module once entitled');

// --- Permission also required: seg lacks governance permission ---
check(CtModuleGuard::isEntitled($org, 'governance'), 'org is entitled to ETS');
check(!CtModuleGuard::canAccess($org, 'seg@g.test', 'governance', 'governance.manage'), 'entitlement without permission = denied');
// seg CAN access base documentale with its documents.manage permission
check(CtModuleGuard::canAccess($org, 'seg@g.test', 'documentale', 'documents.manage'), 'seg accesses base module with its permission');

// --- Access = entitlement AND permission (both missing -> denied) ---
check(!CtModuleGuard::canAccess($org, 'seg@g.test', 'collection', 'museum.catalog'), 'no entitlement + no permission -> denied');
CtEntitlement::grant($org, 'MUSEO');
check(!CtModuleGuard::canAccess($org, 'seg@g.test', 'collection', 'museum.catalog'), 'entitlement present but permission missing -> denied');

// --- Non-member denied regardless of entitlement ---
check(!CtModuleGuard::canAccess($org, 'stranger@g.test', 'accounting', 'accounting.view'), 'non-member denied (tenant-scoped)');

// --- Unknown module denied ---
check(!CtModuleGuard::canAccess($org, 'owner@g.test', 'does_not_exist', 'read'), 'unknown module denied');
check(CtAppRequest::canAct('project_create', $org, 'owner@g.test', false), 'native project action accepts entitled owner');
check(!CtAppRequest::canAct('project_delete', $org, 'seg@g.test', false), 'native project deletion rejects secretary');
check(!CtAppRequest::canAct('customer_update', $org, 'stranger@g.test', false), 'native customer write rejects non-member');
check(!CtAppRequest::canAct('customer_update', $org, 'seg@g.test', false), 'native customer write rejects user without accounting.manage');
check(CtAppRequest::canAct('customer_update', $org, 'owner@g.test', false), 'native customer write accepts entitled owner');

// cleanup
foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_entitlements') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $org");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");

echo ($failures === 0 ? "GUARD TEST PASS\n" : "GUARD TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
