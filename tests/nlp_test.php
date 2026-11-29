<?php
/*
 * CulturaETS — local NLP sentiment/topic pipeline test (fixture transport).
 * local only, batched/cache, model/version stored, structured output.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtReputationNlp.php');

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
$A = 990730;
mysqli_query($db, "DELETE FROM ct_reputation_nlp WHERE org_id = $A");

// Fixture transport: sentiment based on presence of a keyword; counts calls.
$calls = 0;
function nlpFixture(&$calls, $result)
{
    return function ($method, $url, $body, $ct, $timeout) use (&$calls, $result) {
        $calls++;
        return array('response' => json_encode($result));
    };
}

$ollama = new CtOllamaClient(array('url' => 'http://localhost:11434'), nlpFixture($calls, array(
    'sentiment' => 'positive', 'score' => 0.9, 'topics' => array('accoglienza', 'pulizia'),
)));

// --- Structured output + model stored ---
$r = CtReputationNlp::analyze($A, 'Bellissima esperienza, staff gentilissimo', $ollama);
check($r['ok'] && $r['sentiment'] === 'POSITIVE' && $r['score'] === 0.9, 'structured sentiment + score parsed');
check($r['topics'] === array('accoglienza', 'pulizia'), 'topics parsed');
check(is_string($r['model']) && $r['model'] !== '', 'model/version recorded');
check($r['cached'] === false && $calls === 1, 'first analysis calls the local model');

// --- Cache: same text is not re-sent ---
$r2 = CtReputationNlp::analyze($A, 'Bellissima esperienza, staff gentilissimo', $ollama);
check($r2['ok'] && $r2['cached'] === true && $calls === 1, 'identical text served from cache (no extra LLM call)');
check($r2['sentiment'] === 'POSITIVE' && $r2['topics'] === array('accoglienza', 'pulizia'), 'cached result matches');

// --- Local only ---
$cloud = new CtOllamaClient(array('url' => 'https://api.openai.com'), nlpFixture($calls, array('sentiment' => 'positive')));
check(CtReputationNlp::analyze($A, 'nuovo testo mai visto', $cloud)['error'] === 'non_local_endpoint', 'non-local endpoint refused');

// --- Malformed output rejected (no invented value) ---
$bad = new CtOllamaClient(array('url' => 'http://localhost:11434'), nlpFixture($calls, array('sentiment' => 'MAYBE')));
check(CtReputationNlp::analyze($A, 'testo con sentiment ambiguo', $bad)['error'] === 'bad_sentiment', 'invalid sentiment value rejected');
check(CtReputationNlp::analyze($A, '', $ollama)['error'] === 'empty_text', 'empty text rejected');

// --- Batch with cache reuse ---
$c2 = 0;
$batchOllama = new CtOllamaClient(array('url' => 'http://localhost:11434'), nlpFixture($c2, array('sentiment' => 'neutral', 'score' => 0.5, 'topics' => array('prezzo'))));
$texts = array('recensione A', 'recensione B', 'recensione A'); // A repeats
$batch = CtReputationNlp::analyzeBatch($A, $texts, $batchOllama);
check(count($batch['results']) === 3, 'batch returns a result per text');
check($batch['llm_calls'] === 2 && $batch['cache_hits'] === 1, 'batch calls model twice, reuses cache once');

// --- score clamped ---
$clamp = new CtOllamaClient(array('url' => 'http://localhost:11434'), nlpFixture($c2, array('sentiment' => 'NEGATIVE', 'score' => 5, 'topics' => array())));
check(CtReputationNlp::analyze($A, 'pessimo servizio', $clamp)['score'] === 1.0, 'score clamped to [0,1]');

// --- Tenant scoping of cache ---
check(CtReputationNlp::getCached(999999, hash('sha256', 'recensione A')) === null, 'cache tenant-scoped');

// cleanup
mysqli_query($db, "DELETE FROM ct_reputation_nlp WHERE org_id = $A");

echo ($failures === 0 ? "NLP TEST PASS\n" : "NLP TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
