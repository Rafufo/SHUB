<?php
/*
 * CulturaETS — pricing catalog unit/feature test (framework-free, run via php).
 * Verifies the single-source catalog, stable entitlement codes, and that the pricing
 * template renders from the catalog (no duplicated hardcoded content).
 */
$GAZIE = __DIR__ . '/../vendor/gazie';
require($GAZIE . '/modules/culturets/classes/CtCatalog.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    if ($cond) {
        echo "  ok: $msg\n";
    } else {
        echo "  FAIL: $msg\n";
        $failures++;
    }
}

// --- Stable entitlement codes (BILLING_TENANCY.md) ---
$expected = array('BASE', 'ETS', 'CULTURA', 'MUSEO', 'BIBLIOTECA', 'REPUTATION_AI', 'USER_SLOT');
$codes = CtCatalog::codes();
check(count($codes) === count($expected), 'catalog has exactly ' . count($expected) . ' items (got ' . count($codes) . ')');
foreach ($expected as $c) {
    check(in_array($c, $codes, true), "stable code present: $c");
}
foreach ($codes as $c) {
    check(in_array($c, $expected, true), "no unexpected code: $c");
}

// --- Base plan ---
$base = CtCatalog::base();
check(!empty($base), 'base plan exists');
check(isset($base['code']) && $base['code'] === 'BASE', 'base code is BASE');
check(!empty($base['mandatory']), 'base is mandatory');
check(isset($base['base_slots']) && (int) $base['base_slots'] === 5, 'base includes 5 slots');

// --- Add-ons ---
$addons = CtCatalog::addons();
check(count($addons) === 5, 'five add-ons (got ' . count($addons) . ')');
foreach ($addons as $a) {
    check($a['kind'] === 'addon', 'add-on kind for ' . $a['code']);
    check(!empty($a['features']), 'add-on ' . $a['code'] . ' has features');
}

// --- Slots ---
$slots = CtCatalog::slots();
check(count($slots) === 1 && isset($slots['USER_SLOT']), 'USER_SLOT slot product present');

// --- Lookup ---
check(CtCatalog::byCode('ETS') !== null, 'byCode(ETS) resolves');
check(CtCatalog::byCode('NOPE') === null, 'byCode(unknown) is null');

// --- Feature: pricing template reads the catalog (no duplicated hardcoded cards) ---
$landing = file_get_contents($GAZIE . '/modules/culturets/public/landing.php');
check(strpos($landing, 'CtCatalog::') !== false, 'landing renders from CtCatalog');
foreach (CtCatalog::all() as $item) {
    // Names must NOT be hardcoded as literal card text; they come from the catalog config.
    check(strpos($landing, "'" . $item['name'] . "'") === false && strpos($landing, '<h3>' . $item['name'] . '</h3>') === false,
        'no hardcoded literal for ' . $item['code']);
}

echo ($failures === 0 ? "PRICING TEST PASS\n" : "PRICING TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
