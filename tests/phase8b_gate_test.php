<?php
/* CulturaETS — Gate 9A (API/Public portal) acceptance suite (ACCEPTANCE_GATES.md). */
$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) { $failures++; }
}
$subset = array(
    'api_auth_test.php',
    'project_event_api_test.php',
    'museum_archive_api_test.php',
    'public_portal_test.php',
    'export_test.php',
);
$php = PHP_BINARY;
foreach ($subset as $t) {
    $out = array(); $code = 1;
    exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $out, $code);
    $tail = trim(implode("\n", array_slice($out, -1)));
    check($code === 0 && strpos($tail, 'PASS') !== false, "Gate 9A subset green: $t ($tail)");
}
echo ($failures === 0 ? "PHASE 8B GATE TEST PASS\n" : "PHASE 8B GATE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
