<?php
/*
 * CulturaETS — entitlement + subscription local model unit test (framework-free).
 * Authorization is purely local (no Stripe call).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtEntitlement.php');
require($M . '/CtSubscription.php');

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
$ORG = 990001; // synthetic org id for the test
mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $ORG");
mysqli_query($db, "DELETE FROM ct_subscriptions WHERE org_id = $ORG");

// --- Base entitlement ---
check(CtEntitlement::grant($ORG, 'BASE'), 'grant BASE');
check(CtEntitlement::has($ORG, 'BASE'), 'org has BASE');
check(!CtEntitlement::has($ORG, 'ETS'), 'org does NOT have ETS (default deny)');

// --- Add-on modeled, time-bounded ---
$future = date('Y-m-d H:i:s', time() + 86400);
$past = date('Y-m-d H:i:s', time() - 86400);
check(CtEntitlement::grant($ORG, 'ETS', null, $future), 'grant ETS ending in the future');
check(CtEntitlement::has($ORG, 'ETS'), 'ETS active now');
check(CtEntitlement::grant($ORG, 'MUSEO', null, $past), 'grant MUSEO already expired');
check(!CtEntitlement::has($ORG, 'MUSEO'), 'expired MUSEO is not active');
check(CtEntitlement::grant($ORG, 'CULTURA', $future, null), 'grant CULTURA starting in the future');
check(!CtEntitlement::has($ORG, 'CULTURA'), 'not-yet-started CULTURA is not active');

// --- Invalid code rejected ---
check(!CtEntitlement::grant($ORG, 'NOT_A_CODE'), 'unknown code rejected');

// --- Revoke ---
check(CtEntitlement::revoke($ORG, 'ETS'), 'revoke ETS');
check(!CtEntitlement::has($ORG, 'ETS'), 'ETS no longer active after revoke');

// --- Active codes projection ---
$active = CtEntitlement::activeCodes($ORG);
check(in_array('BASE', $active, true) && !in_array('ETS', $active, true) && !in_array('MUSEO', $active, true),
    'activeCodes reflects only currently-active entitlements');

// --- Subscription local projection (no Stripe call to authorize) ---
$cpe = date('Y-m-d H:i:s', time() + 30 * 86400);
check(CtSubscription::upsert($ORG, array('status' => 'active', 'billing_customer_id' => 'cus_TEST', 'subscription_id' => 'sub_TEST', 'current_period_end' => $cpe)), 'upsert subscription');
$s = CtSubscription::get($ORG);
check($s && $s['status'] === 'active' && $s['subscription_id'] === 'sub_TEST', 'subscription status/time stored locally');
check(CtSubscription::isActive($ORG), 'subscription isActive from local projection');
// Update (idempotent upsert)
check(CtSubscription::upsert($ORG, array('status' => 'canceled')), 'upsert can update status');
check(!CtSubscription::isActive($ORG), 'canceled subscription not active');

// cleanup
mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $ORG");
mysqli_query($db, "DELETE FROM ct_subscriptions WHERE org_id = $ORG");

echo ($failures === 0 ? "ENTITLEMENT TEST PASS\n" : "ENTITLEMENT TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
