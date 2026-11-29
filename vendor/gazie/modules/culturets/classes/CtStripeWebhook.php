<?php
/*
 * CulturaETS — Stripe webhook handler: verifies the signature, is idempotent (event id
 * stored once, replay-safe) and updates the local subscription projection transactionally.
 * Webhook secret from env (STRIPE_WEBHOOK_SECRET); no card data stored.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtSubscription.php');
require_once(__DIR__ . '/CtEntitlement.php');

class CtStripeWebhook
{
    /**
     * Verify a Stripe-Signature header against the raw payload.
     *
     * @param  string $payload   Raw request body
     * @param  string $sigHeader Stripe-Signature header (t=..,v1=..)
     * @param  string $secret    Webhook signing secret
     * @param  int    $tolerance Max clock skew in seconds
     * @return bool
     */
    public static function verifySignature($payload, $sigHeader, $secret, $tolerance = 300)
    {
        if ($secret === '' || $sigHeader === '') {
            return false;
        }
        $t = null;
        $v1 = array();
        foreach (explode(',', $sigHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't') {
                $t = $kv[1];
            } elseif ($kv[0] === 'v1') {
                $v1[] = $kv[1];
            }
        }
        if ($t === null || !ctype_digit((string) $t) || empty($v1)) {
            return false;
        }
        if (abs(time() - (int) $t) > $tolerance) {
            return false;
        }
        $expected = hash_hmac('sha256', $t . '.' . $payload, $secret);
        foreach ($v1 as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Build a signature header for a payload (used by tests / trusted senders).
     *
     * @param  string   $payload
     * @param  string   $secret
     * @param  int|null $t
     * @return string
     */
    public static function sign($payload, $secret, $t = null)
    {
        $t = $t === null ? time() : (int) $t;
        return 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $payload, $secret);
    }

    /**
     * Handle a webhook: verify, dedupe (idempotent/replay-safe), apply transactionally.
     *
     * @param  string      $payload
     * @param  string      $sigHeader
     * @param  string|null $secret Defaults to env STRIPE_WEBHOOK_SECRET
     * @return array{ok:bool,error:?string,duplicate:bool,type:?string}
     */
    public static function handle($payload, $sigHeader, $secret = null)
    {
        if ($secret === null) {
            $secret = (string) getenv('STRIPE_WEBHOOK_SECRET');
        }
        if (!self::verifySignature($payload, $sigHeader, $secret)) {
            return array('ok' => false, 'error' => 'bad_signature', 'duplicate' => false, 'type' => null);
        }
        $event = json_decode($payload, true);
        if (!is_array($event) || empty($event['id']) || empty($event['type'])) {
            return array('ok' => false, 'error' => 'bad_payload', 'duplicate' => false, 'type' => null);
        }

        $db = CtDb::conn();
        mysqli_begin_transaction($db);
        try {
            $stmt = mysqli_prepare($db, "INSERT IGNORE INTO `ct_webhook_events` (`event_id`, `type`, `received_at`) VALUES (?, ?, NOW())");
            mysqli_stmt_bind_param($stmt, 'ss', $event['id'], $event['type']);
            mysqli_stmt_execute($stmt);
            if (mysqli_affected_rows($db) === 0) {
                // Already processed -> replay: do nothing.
                mysqli_commit($db);
                return array('ok' => true, 'error' => null, 'duplicate' => true, 'type' => $event['type']);
            }

            if (!self::apply($event)) {
                mysqli_rollback($db);
                return array('ok' => false, 'error' => 'apply_failed', 'duplicate' => false, 'type' => $event['type']);
            }

            mysqli_commit($db);
            return array('ok' => true, 'error' => null, 'duplicate' => false, 'type' => $event['type']);
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return array('ok' => false, 'error' => 'exception', 'duplicate' => false, 'type' => $event['type']);
        }
    }

    /**
     * Apply an event to the local projection. Returns false on a handled failure.
     *
     * @param  array $event
     * @return bool
     */
    private static function apply(array $event)
    {
        $type = $event['type'];
        $obj = isset($event['data']['object']) ? $event['data']['object'] : array();

        switch ($type) {
            case 'checkout.session.completed':
                $org = self::orgFromSession($obj);
                if ($org <= 0) {
                    return false;
                }
                CtSubscription::upsert($org, array(
                    'status' => 'active',
                    'subscription_id' => isset($obj['subscription']) ? $obj['subscription'] : null,
                    'billing_customer_id' => isset($obj['customer']) ? $obj['customer'] : null,
                ));
                CtEntitlement::grant($org, 'BASE');
                return true;

            case 'customer.subscription.created':
            case 'customer.subscription.updated':
                return self::updateSubscription($obj);

            case 'customer.subscription.deleted':
                $row = CtSubscription::bySubscriptionId(isset($obj['id']) ? $obj['id'] : '');
                if ($row) {
                    CtSubscription::upsert((int) $row['org_id'], array(
                        'status' => 'canceled',
                        'subscription_id' => $row['subscription_id'],
                        'billing_customer_id' => $row['billing_customer_id'],
                    ));
                }
                return true;

            case 'invoice.paid':
                return self::invoiceStatus($obj, 'active');

            case 'invoice.payment_failed':
                return self::invoiceStatus($obj, 'past_due');

            default:
                return true; // unknown event types are accepted (and deduped) without action
        }
    }

    /**
     * @param  array $obj checkout.session object
     * @return int         organization id or 0
     */
    private static function orgFromSession(array $obj)
    {
        if (isset($obj['metadata']['organization_id'])) {
            return (int) $obj['metadata']['organization_id'];
        }
        if (isset($obj['client_reference_id'])) {
            return (int) $obj['client_reference_id'];
        }
        return 0;
    }

    /**
     * @param  array $obj subscription object
     * @return bool
     */
    private static function updateSubscription(array $obj)
    {
        $subId = isset($obj['id']) ? $obj['id'] : '';
        $row = CtSubscription::bySubscriptionId($subId);
        $org = $row ? (int) $row['org_id'] : (isset($obj['metadata']['organization_id']) ? (int) $obj['metadata']['organization_id'] : 0);
        if ($org <= 0) {
            return true; // no mapping yet; ignore safely
        }
        $cpe = isset($obj['current_period_end']) && $obj['current_period_end'] ? date('Y-m-d H:i:s', (int) $obj['current_period_end']) : null;
        CtSubscription::upsert($org, array(
            'status' => isset($obj['status']) ? $obj['status'] : 'active',
            'subscription_id' => $subId,
            'billing_customer_id' => $row ? $row['billing_customer_id'] : (isset($obj['customer']) ? $obj['customer'] : null),
            'current_period_end' => $cpe,
            'cancel_at_period_end' => !empty($obj['cancel_at_period_end']) ? 1 : 0,
        ));
        return true;
    }

    /**
     * @param  array  $obj    invoice object
     * @param  string $status
     * @return bool
     */
    private static function invoiceStatus(array $obj, $status)
    {
        $subId = isset($obj['subscription']) ? $obj['subscription'] : '';
        $row = CtSubscription::bySubscriptionId($subId);
        if ($row) {
            CtSubscription::upsert((int) $row['org_id'], array(
                'status' => $status,
                'subscription_id' => $row['subscription_id'],
                'billing_customer_id' => $row['billing_customer_id'],
            ));
        }
        return true;
    }
}
