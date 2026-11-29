<?php
/* CulturaETS — Gate 9 (Reputation/AI) acceptance suite (ACCEPTANCE_GATES.md). */
$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) { $failures++; }
}
$subset = array(
    'connector_model_test.php',
    'reputation_metric_test.php',
    'nlp_test.php',
    'reputation_score_test.php',
    'campaign_generation_test.php',
    'campaign_workflow_test.php',
    'dss_test.php',
    'vector_index_test.php',
    'rag_test.php',
);
$php = PHP_BINARY;
foreach ($subset as $t) {
    $out = array(); $code = 1;
    exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $out, $code);
    $tail = trim(implode("\n", array_slice($out, -1)));
    check($code === 0 && strpos($tail, 'PASS') !== false, "Gate 9 subset green: $t ($tail)");
}
echo ($failures === 0 ? "PHASE 9 GATE TEST PASS\n" : "PHASE 9 GATE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
