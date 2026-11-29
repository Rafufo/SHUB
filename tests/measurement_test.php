<?php
/*
 * CulturaETS — immutable measurements test.
 * new measurement rows do not overwrite, evidence/source/sample/confidence, tenant-safe.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtMeasurement.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

$db = CtDb::conn();
$A = 990430;
$B = 990431;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_measurements WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_indicators WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $o");
}
$projA = CtProject::create($A, array('title' => 'Progetto A'))['id'];
$projB = CtProject::create($B, array('title' => 'Progetto B'))['id'];
$indA = CtIndicator::create($A, $projA, array('name' => 'Partecipanti', 'type' => 'OUTCOME', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 500))['id'];
$indB = CtIndicator::create($B, $projB, array('name' => 'X', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 10))['id'];

// --- Record a measurement with full evidence ---
$m1 = CtMeasurement::record($A, $indA, array(
    'measured_at' => '2025-03-31', 'value' => 120, 'sample_size' => 200, 'source' => 'biglietteria',
    'evidence_document_version_id' => 4242, 'collection_method' => 'estrazione', 'confidence' => 'high', 'notes' => 'Q1',
));
check($m1['ok'] && $m1['id'] > 0, 'measurement recorded');
$row = CtMeasurement::listForIndicator($A, $indA)[0];
check((float) $row['value'] === 120.0 && (int) $row['sample_size'] === 200, 'value + sample size persisted');
check($row['source'] === 'biglietteria' && (int) $row['evidence_document_version_id'] === 4242, 'source + evidence document persisted');
check($row['confidence'] === 'HIGH' && $row['collection_method'] === 'estrazione', 'confidence + collection method persisted');

// --- New measurement = new row (never overwrite) ---
$m2 = CtMeasurement::record($A, $indA, array('measured_at' => '2025-06-30', 'value' => 260, 'confidence' => 'MEDIUM'));
check($m2['ok'] && CtMeasurement::count($A, $indA) === 2, 'second measurement adds a row (previous retained)');
$all = CtMeasurement::listForIndicator($A, $indA);
check((float) $all[0]['value'] === 120.0 && (float) $all[1]['value'] === 260.0, 'both measurements retained in chronological order');
$latest = CtMeasurement::latest($A, $indA);
check((float) $latest['value'] === 260.0 && $latest['measured_at'] === '2025-06-30', 'latest reflects the newest measurement');

// same measured_at day still appends a distinct row
$m3 = CtMeasurement::record($A, $indA, array('measured_at' => '2025-06-30', 'value' => 999));
check($m3['ok'] && CtMeasurement::count($A, $indA) === 3, 'same-day re-measurement is a new row (no overwrite)');

// --- Immutability: there is no update/overwrite method ---
check(method_exists('CtMeasurement', 'update') === false && method_exists('CtMeasurement', 'setValue') === false, 'measurements are append-only (no update method)');

// --- Validation ---
check(CtMeasurement::record($A, $indA, array('measured_at' => '2025-01-01', 'value' => 'abc'))['error'] === 'invalid_value', 'non-numeric value rejected');
check(CtMeasurement::record($A, $indA, array('measured_at' => '2025-99-99', 'value' => 1))['error'] === 'invalid_measured_at', 'invalid date rejected');
check(CtMeasurement::record($A, $indA, array('value' => 1))['error'] === 'invalid_measured_at', 'missing date rejected');
check(CtMeasurement::record($A, $indA, array('measured_at' => '2025-01-01', 'value' => 1, 'confidence' => 'ZZ'))['error'] === 'invalid_confidence', 'invalid confidence rejected');
check(CtMeasurement::record($A, $indA, array('measured_at' => '2025-01-01', 'value' => 1, 'sample_size' => -5))['error'] === 'invalid_sample_size', 'negative sample size rejected');

// --- Tenant safe ---
check(CtMeasurement::record($A, $indB, array('measured_at' => '2025-01-01', 'value' => 1))['error'] === 'indicator_not_found', 'cannot measure another tenant indicator');
check(CtMeasurement::listForIndicator($B, $indA) === array(), 'measurements not visible cross-tenant');
check(CtMeasurement::count($A, $indA) === 3, 'tenant A count unaffected by cross-tenant attempts');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_measurements WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_indicators WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_projects WHERE org_id = $o");
}

echo ($failures === 0 ? "MEASUREMENT TEST PASS\n" : "MEASUREMENT TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
