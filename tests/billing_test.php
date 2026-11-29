<?php
/*
 * CulturaETS — Stripe Checkout provider test (framework-free).
 * Uses an injected fake transport (fixture) — no real Stripe call.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtStripeProvider.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

// Capture what the provider would send to Stripe.
$captured = array();
$transport = function ($secret, $endpoint, $params) use (&$captured) {
    $captured = array('secret' => $secret, 'endpoint' => $endpoint, 'params' => $params);
    return array('id' => 'cs_test_123', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_123');
};

$config = array(
    'secret_key' => 'sk_test_FAKE',
    'prices' => array('BASE' => 'price_base', 'ETS' => 'price_ets', 'USER_SLOT' => 'price_slot'), // MUSEO intentionally unmapped
);
$p = new CtStripeProvider($config, $transport);

// --- Server-side price mapping ---
check($p->priceId('BASE') === 'price_base', 'server-side price mapping BASE');
check($p->priceId('MUSEO') === null, 'unmapped code has null price');

// --- Checkout session binds org + items ---
$res = $p->createCheckoutSession(42, array(
    array('code' => 'BASE', 'quantity' => 1),
    array('code' => 'ETS', 'quantity' => 1),
    array('code' => 'USER_SLOT', 'quantity' => 3),
), 'https://app.local/onboarding?ok=1', 'https://app.local/pricing?canceled=1');

check($res['ok'] === true && $res['session_id'] === 'cs_test_123', 'session created (fixture)');
check($res['url'] === 'https://checkout.stripe.com/c/pay/cs_test_123', 'checkout url returned');
$pp = $captured['params'];
check($pp['mode'] === 'subscription', 'subscription mode');
check($pp['metadata']['organization_id'] === '42' && $pp['client_reference_id'] === '42', 'session bound to organization');
check($pp['success_url'] === 'https://app.local/onboarding?ok=1', 'success_url set');
check($pp['cancel_url'] === 'https://app.local/pricing?canceled=1', 'cancel_url set (cancel path)');
check($pp['line_items'][0]['price'] === 'price_base' && (int) $pp['line_items'][0]['quantity'] === 1, 'BASE line item mapped');
check($pp['line_items'][1]['price'] === 'price_ets', 'ETS line item mapped');
check($pp['line_items'][2]['price'] === 'price_slot' && (int) $pp['line_items'][2]['quantity'] === 3, 'USER_SLOT qty mapped');
check($captured['secret'] === 'sk_test_FAKE', 'secret passed from config/env (not hardcoded)');

// --- Nested form encoding ---
$enc = CtStripeProvider::formEncode($pp);
check(strpos($enc, 'line_items%5B0%5D%5Bprice%5D=price_base') !== false || strpos($enc, 'line_items[0][price]=price_base') !== false, 'nested form encoding for line items');

// --- Failure / cancel paths ---
check($p->createCheckoutSession(42, array(array('code' => 'MUSEO')), 'a', 'b')['error'] === 'no_price:MUSEO', 'unmapped item -> no_price');
check($p->createCheckoutSession(42, array(array('code' => 'ZZZ')), 'a', 'b')['error'] === 'invalid_item:ZZZ', 'invalid item rejected');
check($p->createCheckoutSession(42, array(), 'a', 'b')['error'] === 'no_items', 'no items rejected');
check($p->createCheckoutSession(42, array(array('code' => 'BASE')), '', 'b')['error'] === 'missing_urls', 'missing urls rejected');

// --- Missing secret ---
$p2 = new CtStripeProvider(array('secret_key' => '', 'prices' => array('BASE' => 'price_base')), $transport);
check($p2->createCheckoutSession(42, array(array('code' => 'BASE')), 'a', 'b')['error'] === 'missing_secret', 'missing secret rejected');

// --- Stripe error propagation ---
$errTransport = function ($s, $e, $pp2) {
    return array('error' => array('message' => 'card_declined'));
};
$p3 = new CtStripeProvider($config, $errTransport);
$r3 = $p3->createCheckoutSession(42, array(array('code' => 'BASE')), 'a', 'b');
check($r3['ok'] === false && strpos((string) $r3['error'], 'stripe:') === 0, 'stripe error propagated');

// --- No hardcoded secret in source ---
$src = file_get_contents($M . '/CtStripeProvider.php');
check(!preg_match('/sk_(live|test)_[A-Za-z0-9]/', $src), 'no hardcoded Stripe secret in source');

echo ($failures === 0 ? "BILLING TEST PASS\n" : "BILLING TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
