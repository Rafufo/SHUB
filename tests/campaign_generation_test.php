<?php
/*
 * CulturaETS — AI strategy/campaign generation contract test.
 * 30/90 plan and campaign model, local Ollama, draft status, source metrics references.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtReputationCampaign.php');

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
$A = 990740;
mysqli_query($db, "DELETE FROM ct_reputation_campaigns WHERE org_id = $A");

$plan = array(
    'title' => 'Migliora reputazione online',
    'horizon_30' => array('Rispondere a tutte le recensioni', 'Sollecitare recensioni positive'),
    'horizon_90' => array('Programma fidelizzazione', 'Migliorare punti deboli su pulizia'),
);
$calls = 0;
$transport = function ($method, $url, $body, $ct, $timeout) use (&$calls, $plan) {
    $calls++;
    return array('response' => json_encode($plan));
};
$ollama = new CtOllamaClient(array('url' => 'http://localhost:11434'), $transport);

$context = array(
    'summary' => 'Rating 4.0/5, sentiment 0.8, punto debole: pulizia',
    'metrics_ref' => array('score' => 0.8, 'weak_components' => array('cleanliness')),
);

// --- Generate strategy (30/90) via local Ollama ---
$g = CtReputationCampaign::generateStrategy($A, $context, $ollama);
check($g['ok'] && count($g['drafts']) === 2, 'strategy generates a 30 and a 90 day draft');
$horizons = array_map(function ($d) { return $d['horizon_days']; }, $g['drafts']);
sort($horizons);
check($horizons === array(30, 90), 'both 30 and 90 day horizons produced');
check($g['drafts'][0]['actions'][0] === 'Rispondere a tutte le recensioni', 'plan actions parsed');
check(is_string($g['model']) && $g['model'] !== '', 'model recorded');

// --- Draft status (never auto-approved) + metrics references stored ---
$d30 = CtReputationCampaign::find($A, $g['drafts'][0]['id']);
check($d30['status'] === 'DRAFT', 'generated campaign is a DRAFT (not auto-approved)');
$ref = json_decode($d30['metrics_ref'], true);
check($ref['score'] === 0.8 && in_array('cleanliness', $ref['weak_components'], true), 'source metrics references stored (traceability)');

// --- Local only ---
$cloud = new CtOllamaClient(array('url' => 'https://api.anthropic.com'), $transport);
check(CtReputationCampaign::generateStrategy($A, $context, $cloud)['error'] === 'non_local_endpoint', 'non-local endpoint refused');

// --- Bad output rejected ---
$badTransport = function ($method, $url, $body, $ct, $timeout) {
    return array('response' => json_encode(array('title' => 'x'))); // no horizons
};
$badOllama = new CtOllamaClient(array('url' => 'http://localhost:11434'), $badTransport);
$bad = CtReputationCampaign::generateStrategy($A, $context, $badOllama);
check($bad['ok'] === true && $bad['drafts'][0]['actions'] === array(), 'missing horizon actions -> empty (not invented)');

// --- Draft approval workflow (human decision) ---
check(CtReputationCampaign::setStatus($A, $d30['id'], 'APPROVED')['ok'] && CtReputationCampaign::find($A, $d30['id'])['status'] === 'APPROVED', 'draft can be approved by a human');
check(CtReputationCampaign::setStatus($A, $d30['id'], 'DRAFT')['error'] === 'invalid_transition', 'approved cannot revert to draft');
check(CtReputationCampaign::setStatus($A, $d30['id'], 'BOGUS')['error'] === 'invalid_status', 'invalid status rejected');
check(count(CtReputationCampaign::drafts($A, 'DRAFT')) >= 1, 'drafts listed by status');

// --- Tenant scoping ---
check(CtReputationCampaign::find(999999, $d30['id']) === null, 'campaigns tenant-scoped');

// cleanup
mysqli_query($db, "DELETE FROM ct_reputation_campaigns WHERE org_id = $A");

echo ($failures === 0 ? "CAMPAIGN GENERATION TEST PASS\n" : "CAMPAIGN GENERATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
