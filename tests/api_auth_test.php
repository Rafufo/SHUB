<?php
/*
 * CulturaETS — REST API auth/security test.
 * token/app auth, tenant scope, rate limit, stable errors, pagination.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtApi.php');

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
$A = 990710;
$B = 990711;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_api_rate_counters WHERE token_id IN (SELECT id FROM ct_api_tokens WHERE org_id=$o)");
    mysqli_query($db, "DELETE FROM ct_api_tokens WHERE org_id = $o");
}

// --- Issue token (raw shown once, only hash stored) ---
$iss = CtApi::issueToken($A, 'CMS integration', array('library.read', 'events.read'), 5);
check($iss['ok'] && is_string($iss['token']) && strlen($iss['token']) === 48, 'token issued (raw returned once)');
$raw = $iss['token'];
$stored = mysqli_fetch_assoc(mysqli_query($db, "SELECT token_hash FROM ct_api_tokens WHERE id=" . (int) $iss['id']));
check($stored['token_hash'] === hash('sha256', $raw) && $stored['token_hash'] !== $raw, 'only the hashed token is stored');

// --- Authentication + tenant scope ---
$auth = CtApi::authenticate($raw);
check($auth['ok'] && $auth['org_id'] === $A, 'token authenticates and carries its tenant (org)');
check(CtApi::authenticate('wrong-token')['error']['code'] === 'invalid_token', 'invalid token rejected');

// --- Scopes ---
check(CtApi::hasScope($auth, 'library.read') === true && CtApi::hasScope($auth, 'accounting.read') === false, 'scope check');

// --- authorize(): scope enforcement + stable error envelope ---
$okAuthz = CtApi::authorize($raw, 'library.read', 1000);
check($okAuthz['ok'] && $okAuthz['org_id'] === $A, 'authorize passes with a granted scope');
$denied = CtApi::authorize($raw, 'accounting.read', 1000);
check($denied['ok'] === false && $denied['error']['code'] === 'insufficient_scope' && $denied['error']['status'] === 403, 'authorize denies missing scope (403, stable envelope)');
$badTok = CtApi::authorize('nope', 'library.read', 1000);
check($badTok['error']['code'] === 'invalid_token' && $badTok['error']['status'] === 401, 'bad token -> 401 stable error');

// --- Rate limiting (limit 5/min) ---
$t = 2000; // fixed minute window
$allowed = 0;
$limited = 0;
for ($i = 0; $i < 7; $i++) {
    $r = CtApi::authorize($raw, 'library.read', $t);
    if (!empty($r['ok'])) {
        $allowed++;
    } elseif ($r['error']['code'] === 'rate_limited') {
        $limited++;
    }
}
check($allowed === 5 && $limited === 2, 'rate limit allows 5/min then 429s the rest');
check(CtApi::authorize($raw, 'library.read', $t)['error']['status'] === 429, 'rate-limited error is 429');
// next minute window resets
check(!empty(CtApi::authorize($raw, 'library.read', $t + 60)['ok']), 'rate budget resets in the next minute');

// --- Stable error format shape ---
$err = CtApi::error('teapot', 'I am a teapot', 418);
check($err['ok'] === false && $err['error']['code'] === 'teapot' && $err['error']['status'] === 418, 'error envelope shape stable');

// --- Pagination ---
$pg = CtApi::pagination(array('page' => 3, 'per_page' => 25));
check($pg['page'] === 3 && $pg['per_page'] === 25 && $pg['offset'] === 50, 'pagination computes offset');
check(CtApi::pagination(array('per_page' => 9999))['per_page'] === 100, 'per_page capped at 100');
check(CtApi::pagination(array('page' => 0))['page'] === 1, 'page floored at 1');
$env = CtApi::listEnvelope(array('a', 'b'), 1, 20, 2);
check($env['ok'] && $env['total'] === 2 && count($env['items']) === 2, 'list envelope shape');

// --- Revoke ---
check(CtApi::revokeToken($A, $iss['id']) && CtApi::authenticate($raw)['error']['code'] === 'token_inactive', 'revoked token no longer authenticates');

// --- Tenant isolation of tokens ---
$issB = CtApi::issueToken($B, 'other', array('library.read'), 100);
check(CtApi::authenticate($issB['token'])['org_id'] === $B, 'each token scoped to its own org');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_api_rate_counters WHERE token_id IN (SELECT id FROM ct_api_tokens WHERE org_id=$o)");
    mysqli_query($db, "DELETE FROM ct_api_tokens WHERE org_id = $o");
}

echo ($failures === 0 ? "API AUTH TEST PASS\n" : "API AUTH TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
