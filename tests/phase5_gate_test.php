<?php
/*
 * CulturaETS — Gate 5 (ETS) acceptance suite (ACCEPTANCE_GATES.md).
 * Runs the phase-5 subset (governance/soci/volontari/compliance/accounting mapping/reporting/
 * fundraising/trasparenza) and asserts every suite is green.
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
    'ets_module_test.php',
    'governance_test.php',
    'meeting_test.php',
    'membership_test.php',
    'soci_test.php',
    'volunteer_test.php',
    'rule_evaluation_test.php',
    'compliance_test.php',
    'mapping_test.php',
    'report_calc_test.php',
    'fundraising_test.php',
    'visibility_test.php',
);
$php = PHP_BINARY;
foreach ($subset as $t) {
    $out = array();
    $code = 1;
    exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $out, $code);
    $tail = trim(implode("\n", array_slice($out, -1)));
    check($code === 0 && strpos($tail, 'PASS') !== false, "Gate 5 subset green: $t ($tail)");
}
echo ($failures === 0 ? "PHASE 5 GATE TEST PASS\n" : "PHASE 5 GATE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
