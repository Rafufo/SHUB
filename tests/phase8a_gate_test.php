<?php
/* CulturaETS — Gate 8A (Archive) acceptance suite (ACCEPTANCE_GATES.md). */
$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) { $failures++; }
}
$subset = array(
    'archive_hierarchy_test.php',
    'archive_authority_test.php',
    'archive_asset_test.php',
    'archive_search_test.php',
);
$php = PHP_BINARY;
foreach ($subset as $t) {
    $out = array(); $code = 1;
    exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $out, $code);
    $tail = trim(implode("\n", array_slice($out, -1)));
    check($code === 0 && strpos($tail, 'PASS') !== false, "Gate 8A subset green: $t ($tail)");
}
echo ($failures === 0 ? "PHASE 8A GATE TEST PASS\n" : "PHASE 8A GATE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
