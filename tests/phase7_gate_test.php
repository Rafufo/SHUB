<?php
/* CulturaETS — Gate 7 (Museo) acceptance suite (ACCEPTANCE_GATES.md). */
$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) { $failures++; }
}
$subset = array(
    'collection_test.php',
    'schema_engine_test.php',
    'catalog_validation_test.php',
    'schema_import_test.php',
    'movement_test.php',
    'loan_workflow_test.php',
    'conservation_test.php',
    'dam_test.php',
    'rights_test.php',
);
$php = PHP_BINARY;
foreach ($subset as $t) {
    $out = array(); $code = 1;
    exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $out, $code);
    $tail = trim(implode("\n", array_slice($out, -1)));
    check($code === 0 && strpos($tail, 'PASS') !== false, "Gate 7 subset green: $t ($tail)");
}
echo ($failures === 0 ? "PHASE 7 GATE TEST PASS\n" : "PHASE 7 GATE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
