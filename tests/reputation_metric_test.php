<?php
/*
 * CulturaETS — reputation metric store test.
 * source/time/metric/value, tenant, dedupe.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtReputation.php');
require($M . '/CtReputationMetric.php');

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
$CID = 99977;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    mysqli_query($db, "DELETE FROM ct_reputation_metrics WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_reputation_sources WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Ente', $CID);
CtEntitlement::grant($A, 'REPUTATION_AI');
$src = CtReputation::createSource($A, array('source_type' => 'GOOGLE', 'name' => 'GBP'))['id'];

// --- Record metric data points (source/time/metric/value) ---
check(CtReputationMetric::record($A, $src, array('metric' => 'rating', 'observed_at' => '2025-01-01', 'value' => 4.2, 'unit' => 'stars'))['ok'], 'rating point recorded');
check(CtReputationMetric::record($A, $src, array('metric' => 'RATING', 'observed_at' => '2025-02-01', 'value' => 4.4))['ok'], 'second rating point');
check(CtReputationMetric::record($A, $src, array('metric' => 'REVIEW_COUNT', 'observed_at' => '2025-02-01', 'value' => 150))['ok'], 'review count point');
$row = CtReputationMetric::series($A, $src, 'RATING')[0];
check((float) $row['value'] === 4.2 && $row['unit'] === 'stars', 'value + unit persisted; metric normalized uppercase');

// --- Dedupe: same (source,metric,observed_at) does not duplicate ---
$dup = CtReputationMetric::record($A, $src, array('metric' => 'rating', 'observed_at' => '2025-01-01', 'value' => 4.5));
check($dup['ok'] && $dup['duplicate'] === true, 're-ingested point flagged as duplicate');
check(CtReputationMetric::count($A, $src, 'RATING') === 2, 'no duplicate row (still 2 rating points)');
check((float) CtReputationMetric::series($A, $src, 'RATING')[0]['value'] === 4.5, 'duplicate re-ingest updates the value (idempotent)');

// --- Series + latest ---
check(count(CtReputationMetric::series($A, $src, 'RATING')) === 2, 'rating series has 2 points');
check((float) CtReputationMetric::latest($A, $src, 'RATING')['value'] === 4.4 && CtReputationMetric::latest($A, $src, 'RATING')['observed_at'] === '2025-02-01 00:00:00', 'latest rating is the newest point');
$ranged = CtReputationMetric::series($A, $src, 'RATING', '2025-01-15 00:00:00', '2025-03-01 00:00:00');
check(count($ranged) === 1, 'series respects the date range');

// --- Validation ---
check(CtReputationMetric::record($A, 999999, array('metric' => 'rating', 'observed_at' => '2025-01-01', 'value' => 1))['error'] === 'source_not_found', 'metric requires an existing source');
check(CtReputationMetric::record($A, $src, array('metric' => '', 'observed_at' => '2025-01-01', 'value' => 1))['error'] === 'missing_metric', 'missing metric rejected');
check(CtReputationMetric::record($A, $src, array('metric' => 'rating', 'observed_at' => 'bad', 'value' => 1))['error'] === 'invalid_observed_at', 'invalid observed_at rejected');
check(CtReputationMetric::record($A, $src, array('metric' => 'rating', 'observed_at' => '2025-01-01', 'value' => 'x'))['error'] === 'invalid_value', 'non-numeric value rejected');

// --- Tenant scoping ---
check(CtReputationMetric::series(999999, $src, 'RATING') === array(), 'metrics tenant-scoped');

// cleanup
mysqli_query($db, "DELETE FROM ct_reputation_metrics WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_reputation_sources WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "REPUTATION METRIC TEST PASS\n" : "REPUTATION METRIC TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
