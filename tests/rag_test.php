<?php
/*
 * CulturaETS — organization Knowledge RAG test (fixture embeddings + generation).
 * retrieval tenant-safe, answer local Ollama, source refs, no-source -> insufficient evidence.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtVectorIndex.php');
require($M . '/CtKnowledgeRag.php');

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
$A = 990770;
$B = 990771;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_vector_index WHERE org_id = $o");
}

$vectors = array(
    'orari apertura museo 9-18'      => array(1, 0, 0),
    'biglietto intero 8 euro'        => array(0, 1, 0),
    'quali sono gli orari?'          => array(0.95, 0.05, 0),   // ~ orari chunk
    'ricetta della carbonara'        => array(0, 0, 1),          // unrelated
);
// Transport handles BOTH embeddings and generate.
$transport = function ($method, $url, $body, $ct, $timeout) use ($vectors) {
    if (strpos($url, '/api/embeddings') !== false) {
        $p = json_decode($body, true);
        $text = isset($p['prompt']) ? $p['prompt'] : '';
        $vec = isset($vectors[$text]) ? $vectors[$text] : array(0.33, 0.33, 0.33);
        return array('embedding' => $vec);
    }
    // /api/generate
    return array('response' => 'Gli orari sono 9-18 [1].');
};
$ollama = new CtOllamaClient(array('url' => 'http://localhost:11434'), $transport);

// Index org A knowledge
CtVectorIndex::index($A, 'faq', 1, 'orari', 'orari apertura museo 9-18', $ollama);
CtVectorIndex::index($A, 'faq', 2, 'prezzi', 'biglietto intero 8 euro', $ollama);

// --- Grounded answer with source refs ---
$r = CtKnowledgeRag::answer($A, 'quali sono gli orari?', $ollama);
check($r['ok'] && $r['grounded'] === true && $r['insufficient'] === false, 'grounded answer produced');
check(strpos($r['answer'], '9-18') !== false, 'answer from local Ollama');
check(count($r['sources']) >= 1 && $r['sources'][0]['source_type'] === 'faq' && $r['sources'][0]['chunk_id'] === 'orari', 'top source reference is the orari chunk');
check($r['sources'][0]['score'] >= 0.2, 'source relevance above threshold');

// --- No-source behavior: unrelated question -> insufficient evidence (no hallucination) ---
$none = CtKnowledgeRag::answer($A, 'ricetta della carbonara', $ollama, array('min_score' => 0.5));
check($none['ok'] && $none['insufficient'] === true && $none['grounded'] === false, 'unrelated question -> insufficient evidence');
check($none['sources'] === array() && strpos($none['answer'], 'insufficiente') !== false, 'insufficient answer has no sources');

// --- Tenant-safe retrieval: org B has no knowledge ---
$b = CtKnowledgeRag::answer($B, 'quali sono gli orari?', $ollama);
check($b['insufficient'] === true, 'org B (empty KB) returns insufficient (no cross-tenant retrieval)');
// index different knowledge in B and confirm A is unaffected
CtVectorIndex::index($B, 'faq', 1, 'x', 'orari apertura museo 9-18', $ollama);
$b2 = CtKnowledgeRag::answer($B, 'quali sono gli orari?', $ollama);
check($b2['grounded'] === true && $b2['sources'][0]['source_id'] === 1, 'org B retrieves only its own chunk');

// --- Local only ---
$cloud = new CtOllamaClient(array('url' => 'https://api.openai.com'), $transport);
check(CtKnowledgeRag::answer($A, 'quali sono gli orari?', $cloud)['error'] === 'non_local_endpoint', 'non-local endpoint refused');

// --- Validation ---
check(CtKnowledgeRag::answer($A, '', $ollama)['error'] === 'empty_question', 'empty question rejected');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_vector_index WHERE org_id = $o");
}

echo ($failures === 0 ? "RAG TEST PASS\n" : "RAG TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
