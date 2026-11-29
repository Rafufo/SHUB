<?php
/*
 * CulturaETS — Stripe webhook test (framework-free), including replay.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtStripeWebhook.php');
require($M . '/CtOrganization.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

$SECRET = 'whsec_TEST';
$CID = 99930;
$SUB = 'sub_WHTEST';
$db = CtDb::conn();

// clean slate
$old = CtOrganization::byCompanyId($CID);
if ($old) {
    mysqli_query($db, "DELETE FROM ct_subscriptions WHERE org_id = " . (int) $old['id']);
    mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = " . (int) $old['id']);
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $old['id']);
}
mysqli_query($db, "DELETE FROM ct_webhook_events WHERE event_id LIKE 'evt_wh_%'");

$org = CtOrganization::create('WH Org', $CID);

function evt($id, $type, $obj)
{
    return json_encode(array('id' => $id, 'type' => $type, 'data' => array('object' => $obj)));
}

// 1) checkout.session.completed
$p1 = evt('evt_wh_1', 'checkout.session.completed', array('metadata' => array('organization_id' => (string) $org), 'subscription' => $SUB, 'customer' => 'cus_X'));
$sig1 = CtStripeWebhook::sign($p1, $SECRET);
$r1 = CtStripeWebhook::handle($p1, $sig1, $SECRET);
check($r1['ok'] && !$r1['duplicate'], 'checkout.session.completed processed');
$s = CtSubscription::get($org);
check($s && $s['status'] === 'active' && $s['subscription_id'] === $SUB, 'subscription projected active');
check(CtEntitlement::has($org, 'BASE'), 'BASE entitlement granted');

// 2) Replay (idempotent / replay safe)
$r1b = CtStripeWebhook::handle($p1, CtStripeWebhook::sign($p1, $SECRET), $SECRET);
check($r1b['ok'] && $r1b['duplicate'], 'replay detected as duplicate');
$cnt = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_webhook_events WHERE event_id='evt_wh_1'"))[0];
check((int) $cnt === 1, 'event stored exactly once');

// 3) Signature checks
check(CtStripeWebhook::handle($p1, $sig1, 'wrong_secret')['error'] === 'bad_signature', 'wrong secret rejected');
check(CtStripeWebhook::handle($p1 . ' ', $sig1, $SECRET)['error'] === 'bad_signature', 'tampered payload rejected');
$oldSig = CtStripeWebhook::sign($p1, $SECRET, time() - 1000);
check(CtStripeWebhook::handle($p1, $oldSig, $SECRET)['error'] === 'bad_signature', 'stale timestamp rejected (tolerance)');

// 4) subscription.updated (by subscription id)
$future = time() + 30 * 86400;
$p2 = evt('evt_wh_2', 'customer.subscription.updated', array('id' => $SUB, 'status' => 'active', 'current_period_end' => $future, 'cancel_at_period_end' => true));
$r2 = CtStripeWebhook::handle($p2, CtStripeWebhook::sign($p2, $SECRET), $SECRET);
$s = CtSubscription::get($org);
check($r2['ok'] && (int) $s['cancel_at_period_end'] === 1 && $s['current_period_end'] !== null, 'subscription.updated projected (cancel_at_period_end, period)');

// 5) invoice.payment_failed
$p3 = evt('evt_wh_3', 'invoice.payment_failed', array('subscription' => $SUB));
CtStripeWebhook::handle($p3, CtStripeWebhook::sign($p3, $SECRET), $SECRET);
check(CtSubscription::get($org)['status'] === 'past_due', 'invoice.payment_failed -> past_due');

// 6) subscription.deleted
$p4 = evt('evt_wh_4', 'customer.subscription.deleted', array('id' => $SUB));
CtStripeWebhook::handle($p4, CtStripeWebhook::sign($p4, $SECRET), $SECRET);
check(CtSubscription::get($org)['status'] === 'canceled', 'subscription.deleted -> canceled');

// 7) bad payload
$bad = 'not-json';
check(CtStripeWebhook::handle($bad, CtStripeWebhook::sign($bad, $SECRET), $SECRET)['error'] === 'bad_payload', 'bad payload rejected');

// cleanup
mysqli_query($db, "DELETE FROM ct_subscriptions WHERE org_id = $org");
mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $org");
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");
mysqli_query($db, "DELETE FROM ct_webhook_events WHERE event_id LIKE 'evt_wh_%'");

echo ($failures === 0 ? "WEBHOOK TEST PASS\n" : "WEBHOOK TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
