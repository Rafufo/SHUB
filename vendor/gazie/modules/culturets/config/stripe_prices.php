<?php
/*
 * CulturaETS — server-side Stripe price mapping (code => price_id).
 * Price ids are read from the environment (STRIPE_PRICE_<CODE>); never hardcoded/committed.
 * Codes are the stable catalog/entitlement codes (BILLING_TENANCY.md).
 */
$codes = array('BASE', 'ETS', 'CULTURA', 'MUSEO', 'BIBLIOTECA', 'REPUTATION_AI', 'USER_SLOT');
$map = array();
foreach ($codes as $c) {
    $env = getenv('STRIPE_PRICE_' . $c);
    $map[$c] = ($env !== false) ? $env : '';
}
return $map;
