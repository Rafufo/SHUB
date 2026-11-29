<?php
/*
 * CulturaETS — Stripe Checkout provider (V1 billing implementation).
 * - Secret key comes from the environment (STRIPE_SECRET_KEY); never hardcoded/committed.
 * - Price ids are mapped server-side (config/stripe_prices.php, env-driven); the client
 *   only sends catalog codes + quantities.
 * - The HTTP transport is injectable so tests use fixtures (no real Stripe call in tests);
 *   production uses the real cURL transport (no mock in production).
 */
require_once(__DIR__ . '/CtBillingProvider.php');
require_once(__DIR__ . '/CtCatalog.php');

class CtStripeProvider implements CtBillingProvider
{
    /** @var string */
    private $secretKey;
    /** @var array<string,string> code => price_id */
    private $prices;
    /** @var callable|null transport(string $secretKey, string $endpoint, array $params): array */
    private $transport;

    /**
     * @param array|null    $config    ['secret_key'=>?, 'prices'=>[code=>price_id]] (defaults from env)
     * @param callable|null $transport Injected HTTP transport (defaults to real cURL)
     */
    public function __construct($config = null, $transport = null)
    {
        $config = is_array($config) ? $config : array();
        $this->secretKey = isset($config['secret_key']) ? (string) $config['secret_key'] : (string) getenv('STRIPE_SECRET_KEY');
        $this->prices = isset($config['prices']) && is_array($config['prices'])
            ? $config['prices']
            : require(__DIR__ . '/../config/stripe_prices.php');
        $this->transport = $transport;
    }

    /**
     * {@inheritdoc}
     */
    public function priceId($code)
    {
        return isset($this->prices[$code]) && $this->prices[$code] !== '' ? $this->prices[$code] : null;
    }

    /**
     * {@inheritdoc}
     */
    public function createCheckoutSession($orgId, array $items, $successUrl, $cancelUrl)
    {
        $orgId = (int) $orgId;
        if ($orgId <= 0) {
            return $this->err('invalid_organization');
        }
        if (empty($items)) {
            return $this->err('no_items');
        }
        if ($successUrl === '' || $cancelUrl === '') {
            return $this->err('missing_urls');
        }
        if ($this->secretKey === '') {
            return $this->err('missing_secret');
        }

        $params = array(
            'mode' => 'subscription',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'client_reference_id' => (string) $orgId,
            'metadata' => array('organization_id' => (string) $orgId),
            'line_items' => array(),
        );

        foreach ($items as $it) {
            $code = isset($it['code']) ? (string) $it['code'] : '';
            $qty = isset($it['quantity']) ? max(1, (int) $it['quantity']) : 1;
            if (CtCatalog::byCode($code) === null) {
                return $this->err('invalid_item:' . $code);
            }
            $price = $this->priceId($code); // server-side mapping
            if ($price === null) {
                return $this->err('no_price:' . $code);
            }
            $params['line_items'][] = array('price' => $price, 'quantity' => $qty);
        }

        $resp = $this->send('/v1/checkout/sessions', $params);
        if (!is_array($resp) || isset($resp['error']) || empty($resp['id'])) {
            $msg = is_array($resp) && isset($resp['error']) ? (is_array($resp['error']) ? ($resp['error']['message'] ?? 'stripe_error') : $resp['error']) : 'stripe_error';
            return $this->err('stripe:' . $msg);
        }

        return array(
            'ok' => true,
            'error' => null,
            'session_id' => $resp['id'],
            'url' => isset($resp['url']) ? $resp['url'] : null,
        );
    }

    /**
     * Dispatch to the injected transport or the default cURL transport.
     *
     * @param  string $endpoint
     * @param  array  $params
     * @return array
     */
    private function send($endpoint, array $params)
    {
        if (is_callable($this->transport)) {
            return call_user_func($this->transport, $this->secretKey, $endpoint, $params);
        }
        return $this->curlTransport($this->secretKey, $endpoint, $params);
    }

    /**
     * Real HTTP transport to the Stripe API (production).
     *
     * @param  string $secretKey
     * @param  string $endpoint
     * @param  array  $params
     * @return array
     */
    private function curlTransport($secretKey, $endpoint, array $params)
    {
        $url = 'https://api.stripe.com' . $endpoint;
        $body = self::formEncode($params);
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => array(
                'Authorization: Bearer ' . $secretKey,
                'Content-Type: application/x-www-form-urlencoded',
            ),
            CURLOPT_TIMEOUT => 30,
        ));
        $out = curl_exec($ch);
        if ($out === false) {
            $e = curl_error($ch);
            curl_close($ch);
            return array('error' => 'transport:' . $e);
        }
        curl_close($ch);
        $decoded = json_decode($out, true);
        return is_array($decoded) ? $decoded : array('error' => 'bad_response');
    }

    /**
     * Stripe-style nested form encoding (arrays as key[sub]=val).
     *
     * @param  array  $data
     * @param  string $prefix
     * @return string
     */
    public static function formEncode(array $data, $prefix = '')
    {
        $pairs = array();
        foreach ($data as $k => $v) {
            $key = $prefix === '' ? $k : $prefix . '[' . $k . ']';
            if (is_array($v)) {
                $enc = self::formEncode($v, $key);
                if ($enc !== '') {
                    $pairs[] = $enc;
                }
            } else {
                $pairs[] = urlencode((string) $key) . '=' . urlencode((string) $v);
            }
        }
        return implode('&', $pairs);
    }

    /**
     * @param  string $code
     * @return array
     */
    private function err($code)
    {
        return array('ok' => false, 'error' => $code, 'session_id' => null, 'url' => null);
    }
}
