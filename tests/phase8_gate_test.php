<?php
/* CulturaETS — Gate 8 (Biblioteca) acceptance suite (ACCEPTANCE_GATES.md). */
$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) { $failures++; }
}
$subset = array(
    'bibliographic_test.php',
    'holding_test.php',
    'circulation_test.php',
    'z3950_test.php',
    'marc_import_test.php',
    'opac_test.php',
    'library_api_test.php',
);
$php = PHP_BINARY;
foreach ($subset as $t) {
    $out = array(); $code = 1;
    exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $out, $code);
    $tail = trim(implode("\n", array_slice($out, -1)));
    check($code === 0 && strpos($tail, 'PASS') !== false, "Gate 8 subset green: $t ($tail)");
}
echo ($failures === 0 ? "PHASE 8 GATE TEST PASS\n" : "PHASE 8 GATE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
