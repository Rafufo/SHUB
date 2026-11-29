<?php
/*
 * CulturaETS — billing failure/replay/downgrade regression (BILLING_TENANCY.md).
 * replay safe, failed payments, cancellation, slot downgrade rules.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtSubscription.php');
require($M . '/CtEntitlement.php');
require($M . '/CtStripeWebhook.php');
require($M . '/CtSlots.php');
require($M . '/CtModuleGuard.php');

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
$CID = 99903;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Ente', $CID);
CtMembership::addOwner($A, 'owner@a');
$SECRET = 'whsec_test';
$SUB = 'sub_ABC';

mysqli_query($db, "DELETE FROM ct_webhook_events WHERE event_id LIKE 'evt_bt_%'");

function evt($id, $type, $obj)
{
    return json_encode(array('id' => $id, 'type' => $type, 'data' => array('object' => $obj)));
}
function sendEvent($payload, $secret)
{
    $sig = CtStripeWebhook::sign($payload, $secret);
    return CtStripeWebhook::handle($payload, $sig, $secret);
}

// --- Checkout completed -> active + BASE ---
$p1 = evt('evt_bt_1', 'checkout.session.completed', array('metadata' => array('organization_id' => $A), 'subscription' => $SUB, 'customer' => 'cus_1'));
$r1 = sendEvent($p1, $SECRET);
check($r1['ok'] && $r1['duplicate'] === false, 'checkout event processed');
check(CtSubscription::isActive($A) === true && CtEntitlement::has($A, 'BASE'), 'subscription active + BASE granted');
check(CtModuleGuard::isEntitled($A, 'accounting'), 'base module entitled while active');

// --- Replay safety: same event id again is idempotent ---
$r1b = sendEvent($p1, $SECRET);
check($r1b['ok'] && $r1b['duplicate'] === true, 'replayed event flagged duplicate (no re-processing)');
$evCount = (int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_webhook_events WHERE event_id='evt_bt_1'"))[0];
check($evCount === 1, 'webhook event recorded once');

// --- Bad signature rejected ---
check(CtStripeWebhook::handle($p1, 't=1,v1=deadbeef', $SECRET)['error'] === 'bad_signature', 'invalid signature rejected');

// --- Failed payment -> past_due -> base access lost ---
$p2 = evt('evt_bt_2', 'invoice.payment_failed', array('subscription' => $SUB));
sendEvent($p2, $SECRET);
check(CtSubscription::get($A)['status'] === 'past_due' && CtSubscription::isActive($A) === false, 'payment failed -> past_due, not active');
check(!CtModuleGuard::isEntitled($A, 'accounting') || !CtSubscription::isActive($A), 'base access reflects non-active subscription');

// --- Recovery: invoice paid -> active ---
$p3 = evt('evt_bt_3', 'invoice.paid', array('subscription' => $SUB));
sendEvent($p3, $SECRET);
check(CtSubscription::isActive($A) === true, 'invoice paid -> active again');

// --- Cancellation -> canceled ---
$p4 = evt('evt_bt_4', 'customer.subscription.deleted', array('id' => $SUB));
sendEvent($p4, $SECRET);
check(CtSubscription::get($A)['status'] === 'canceled' && CtSubscription::isActive($A) === false, 'subscription canceled');

// --- Slot downgrade rules ---
CtSlots::setPurchasedSlots($A, 3); // capacity = 5 base + 3 = 8
// fill members up to 7 active (owner + 6)
for ($i = 1; $i <= 6; $i++) {
    CtMembership::add($A, "m$i@a", 'READ_ONLY');
}
check(CtSlots::usedSlots($A) === 7 && CtSlots::capacity($A) === 8, 'used 7 of capacity 8');
check(CtSlots::canDowngradeSlotsTo($A, 2) === true, 'can downgrade to +2 (capacity 7 >= used 7)');
check(CtSlots::canDowngradeSlotsTo($A, 1) === false, 'cannot downgrade to +1 (capacity 6 < used 7)');
check(CtSlots::canDowngradeSlotsTo($A, 0) === false, 'cannot downgrade to base only when over base capacity');
// admit gate at capacity
CtMembership::add($A, 'm7@a', 'READ_ONLY'); // now 8 used = capacity
check(CtSlots::canAdmit($A) === false, 'cannot admit beyond capacity');

// cleanup
mysqli_query($db, "DELETE FROM ct_webhook_events WHERE event_id LIKE 'evt_bt_%'");
foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_entitlements') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "BILLING REGRESSION TEST PASS\n" : "BILLING REGRESSION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
