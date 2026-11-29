<?php
/*
 * CulturaETS — Gate 4 (Projects/Events) acceptance suite (ACCEPTANCE_GATES.md, TEST_MATRIX.md).
 * Runs the phase-4 subset (progetto/budget/event/objective/indicator/measurement/survey/report/
 * formule) and asserts every suite is green.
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
    'project_crud_test.php',
    'objective_test.php',
    'indicator_test.php',
    'measurement_test.php',
    'event_crud_test.php',
    'audience_metrics_test.php',
    'survey_test.php',
    'formula_test.php',
    'project_dashboard_test.php',
    'event_dashboard_test.php',
    'evaluation_report_test.php',
);
$php = PHP_BINARY;
foreach ($subset as $t) {
    $out = array();
    $code = 1;
    exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $out, $code);
    $tail = trim(implode("\n", array_slice($out, -1)));
    check($code === 0 && strpos($tail, 'PASS') !== false, "Gate 4 subset green: $t ($tail)");
}
echo ($failures === 0 ? "PHASE 4 GATE TEST PASS\n" : "PHASE 4 GATE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
