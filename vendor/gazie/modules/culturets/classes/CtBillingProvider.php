<?php
/*
 * CulturaETS — billing provider boundary (external service; boundary mandatory per
 * ARCHITECTURE.md §12). Internally provider-agnostic; Stripe is the V1 implementation.
 */

interface CtBillingProvider
{
    /**
     * Resolve the server-side price id for a catalog/entitlement code.
     * Prices are mapped on the server; clients never send prices.
     *
     * @param  string $code
     * @return string|null
     */
    public function priceId($code);

    /**
     * Create a checkout session bound to an organization and the selected items.
     *
     * @param  int    $orgId
     * @param  array  $items      list of ['code' => string, 'quantity' => int]
     * @param  string $successUrl
     * @param  string $cancelUrl
     * @return array  ['ok'=>bool,'error'=>?string,'session_id'=>?string,'url'=>?string]
     */
    public function createCheckoutSession($orgId, array $items, $successUrl, $cancelUrl);
}
