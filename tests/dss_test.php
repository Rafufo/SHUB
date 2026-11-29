<?php
/*
 * CulturaETS — decision support (MCDA) unit test.
 * deterministic score, evidence, AI explanation optional local, sensitivity basic.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtDecisionSupport.php');
require($M . '/CtOllamaClient.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

$criteria = array(
    array('key' => 'impact', 'weight' => 3, 'direction' => 'BENEFIT'),
    array('key' => 'cost', 'weight' => 2, 'direction' => 'COST'),
);
$alts = array(
    array('key' => 'A', 'name' => 'Progetto A', 'scores' => array('impact' => 80, 'cost' => 100), 'evidence' => array('impact' => 'stima interna')),
    array('key' => 'B', 'name' => 'Progetto B', 'scores' => array('impact' => 100, 'cost' => 100)),
    array('key' => 'C', 'name' => 'Progetto C', 'scores' => array('impact' => 40, 'cost' => 20)),
);

// --- Deterministic evaluate ---
$r = CtDecisionSupport::evaluate($criteria, $alts);
check($r['ok'] && count($r['ranking']) === 3, 'evaluation ranks all alternatives');
// Determinism: run twice -> identical
$r2 = CtDecisionSupport::evaluate($criteria, $alts);
check(json_encode($r) === json_encode($r2), 'scoring is deterministic (identical on re-run)');
// Winner is transparent: total recomputable from weighted breakdown
$top = $r['ranking'][0];
$sum = 0;
foreach ($top['breakdown'] as $b) {
    $sum += $b['weighted'];
}
check(round($sum, 6) === $top['total'], 'total equals the sum of weighted contributions (transparent)');

// Manual check: impact max=100, cost max=100.
// A: impact 80/100=0.8*(3/5)=0.48 ; cost (1-100/100=0)*(2/5)=0 -> 0.48
// B: impact 1.0*0.6=0.6 ; cost 0 -> 0.6
// C: impact 40/100=0.4*0.6=0.24 ; cost (1-20/100=0.8)*0.4=0.32 -> 0.56
check($r['winner'] === 'B', 'winner is B (highest weighted total)');
$byKey = array();
foreach ($r['ranking'] as $a) {
    $byKey[$a['key']] = $a['total'];
}
check($byKey['B'] === 0.6 && $byKey['C'] === 0.56 && $byKey['A'] === 0.48, 'per-alternative totals correct');

// --- Evidence carried ---
check($top['breakdown'][0]['criterion'] === 'impact', 'breakdown lists criteria');
$aRow = null;
foreach ($r['ranking'] as $a) {
    if ($a['key'] === 'A') {
        $aRow = $a;
    }
}
check($aRow['breakdown'][0]['evidence'] === 'stima interna', 'evidence carried into the breakdown');

// --- Validation ---
check(CtDecisionSupport::evaluate(array(), $alts)['error'] === 'invalid_criteria', 'empty criteria rejected');
check(CtDecisionSupport::evaluate(array(array('key' => 'x', 'weight' => 0)), $alts)['error'] === 'invalid_criteria', 'non-positive weight rejected');
check(CtDecisionSupport::evaluate($criteria, array(array('key' => 'Z', 'scores' => array('impact' => 1))))['error'] === 'missing_score', 'missing criterion score rejected');

// --- Sensitivity ---
$sens = CtDecisionSupport::sensitivity($criteria, $alts, 'cost', 5.0); // heavily boost cost weight
check($sens['ok'] && $sens['base_winner'] === 'B', 'sensitivity reports the base winner');
check($sens['new_winner'] === 'C' && $sens['changed'] === true, 'boosting the cost criterion changes the winner to C');
$sensSmall = CtDecisionSupport::sensitivity($criteria, $alts, 'impact', 0.01);
check($sensSmall['changed'] === false, 'a tiny weight change does not flip the winner');
check(CtDecisionSupport::sensitivity($criteria, $alts, 'nope', 1)['error'] === 'unknown_criterion', 'unknown criterion rejected');

// --- Explanation: deterministic by default; AI optional/local ---
$exp = CtDecisionSupport::explain($r);
check($exp['ok'] && $exp['source'] === 'deterministic' && strpos($exp['text'], 'Progetto B') !== false, 'deterministic explanation without AI');
// local ollama -> AI narrative
$ollama = new CtOllamaClient(array('url' => 'http://localhost:11434'), function ($m, $u, $b, $c, $t) {
    return array('response' => 'B prevale per impatto elevato.');
});
$expAi = CtDecisionSupport::explain($r, $ollama);
check($expAi['source'] === 'ollama_local' && strpos($expAi['text'], 'impatto') !== false, 'local AI explanation used when available');
// cloud ollama -> falls back to deterministic (never cloud)
$cloud = new CtOllamaClient(array('url' => 'https://api.openai.com'), function ($m, $u, $b, $c, $t) {
    return array('response' => 'should not be used');
});
check(CtDecisionSupport::explain($r, $cloud)['source'] === 'deterministic', 'non-local AI is not used (falls back to deterministic)');

echo ($failures === 0 ? "DSS TEST PASS\n" : "DSS TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
