<?php
/*
 * CulturaETS — local embeddings / vector index test (stub embeddings).
 * Ollama embeddings, tenant separation, chunk/source ids, reindex.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtVectorIndex.php');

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
$A = 990760;
$B = 990761;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_vector_index WHERE org_id = $o");
}

// Deterministic stub embeddings: map known texts to fixed vectors.
$vectors = array(
    'gatto' => array(1, 0, 0),
    'gattino' => array(0.9, 0.1, 0),
    'automobile' => array(0, 0, 1),
);
function embFixture($vectors)
{
    return function ($method, $url, $body, $ct, $timeout) use ($vectors) {
        $payload = json_decode($body, true);
        $text = isset($payload['prompt']) ? $payload['prompt'] : '';
        $vec = isset($vectors[$text]) ? $vectors[$text] : array(0.5, 0.5, 0.5);
        return array('embedding' => $vec);
    };
}
$ollama = new CtOllamaClient(array('url' => 'http://localhost:11434'), embFixture($vectors));

// --- Index chunks with source/chunk ids ---
check(CtVectorIndex::index($A, 'review', 1, 'c1', 'gatto', $ollama)['ok'], 'indexed chunk c1');
check(CtVectorIndex::index($A, 'review', 1, 'c2', 'automobile', $ollama)['ok'], 'indexed chunk c2');
check(CtVectorIndex::index($A, 'review', 2, 'c1', 'gattino', $ollama)['ok'], 'indexed a chunk of another source');
check(CtVectorIndex::count($A) === 3, 'three vectors indexed');

// --- Local only ---
$cloud = new CtOllamaClient(array('url' => 'https://api.openai.com'), embFixture($vectors));
check(CtVectorIndex::index($A, 'review', 9, 'c1', 'gatto', $cloud)['error'] === 'non_local_endpoint', 'non-local embeddings refused');

// --- Similarity search: "gatto" closest to gatto/gattino, not automobile ---
$s = CtVectorIndex::searchByText($A, 'gatto', $ollama, 2);
check($s['ok'] && count($s['results']) === 2, 'search returns top-2');
check($s['results'][0]['score'] >= $s['results'][1]['score'], 'results sorted by descending similarity');
$topKeys = array($s['results'][0]['source_id'] . ':' . $s['results'][0]['chunk_id'], $s['results'][1]['source_id'] . ':' . $s['results'][1]['chunk_id']);
check(in_array('1:c1', $topKeys, true) && in_array('2:c1', $topKeys, true), 'closest matches are the two cat chunks (not automobile)');

// --- Reindex source 1: replace its chunks ---
$re = CtVectorIndex::reindex($A, 'review', 1, array('n1' => 'gattino', 'n2' => 'automobile', 'n3' => 'gatto'), $ollama);
check($re['ok'] && $re['count'] === 3, 'reindex stored 3 new chunks');
// old chunk ids c1/c2 of source 1 are gone
$db2 = CtDb::conn();
$old = mysqli_fetch_row(mysqli_query($db2, "SELECT COUNT(*) FROM ct_vector_index WHERE org_id=$A AND source_type='review' AND source_id=1 AND chunk_id IN ('c1','c2')"))[0];
check((int) $old === 0, 'old chunks removed on reindex');
check(CtVectorIndex::count($A) === 4, 'source 1 now has 3 chunks + source 2 one = 4');

// reindex failure preserves existing (bad embedding)
$badOllama = new CtOllamaClient(array('url' => 'http://localhost:11434'), function ($m, $u, $b, $c, $t) {
    return array('nope' => true);
});
$reFail = CtVectorIndex::reindex($A, 'review', 1, array('x' => 'gatto'), $badOllama);
check($reFail['error'] === 'embedding_failed' && CtVectorIndex::count($A, 'review') === 4, 'failed reindex preserves existing index');

// --- Tenant separation ---
CtVectorIndex::index($B, 'review', 1, 'c1', 'gatto', $ollama);
check(CtVectorIndex::count($B) === 1, 'org B has its own vector');
check(CtVectorIndex::searchByText($B, 'gatto', $ollama, 10)['results'][0]['source_id'] === 1 && count(CtVectorIndex::searchByText($B, 'gatto', $ollama, 10)['results']) === 1, 'search is tenant-separated (B sees only its vector)');

// --- Delete source ---
check(CtVectorIndex::deleteSource($A, 'review', 1) && CtVectorIndex::count($A) === 1, 'deleting a source removes its chunks');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_vector_index WHERE org_id = $o");
}

echo ($failures === 0 ? "VECTOR INDEX TEST PASS\n" : "VECTOR INDEX TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
