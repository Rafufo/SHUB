<?php
/*
 * CulturaETS — Gate 6 (Cultura) acceptance suite (ACCEPTANCE_GATES.md).
 */
$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}
$subset = array(
    'stakeholder_test.php',
    'place_test.php',
    'education_test.php',
    'audience_analytics_test.php',
    'funding_test.php',
    'bando_ai_test.php',
    'partnership_test.php',
    'impact_aggregation_test.php',
);
$php = PHP_BINARY;
foreach ($subset as $t) {
    $out = array();
    $code = 1;
    exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $out, $code);
    $tail = trim(implode("\n", array_slice($out, -1)));
    check($code === 0 && strpos($tail, 'PASS') !== false, "Gate 6 subset green: $t ($tail)");
}
echo ($failures === 0 ? "PHASE 6 GATE TEST PASS\n" : "PHASE 6 GATE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
