<?php
/*
 * CulturaETS — explainable reputation score test.
 * components/weights/period/confidence, missing data explicit, no magic opaque score.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtReputation.php');
require($M . '/CtReputationMetric.php');
require($M . '/CtReputationScore.php');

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
$CID = 99976;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_reputation_metrics', 'ct_reputation_sources', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Ente', $CID);
CtEntitlement::grant($A, 'REPUTATION_AI');
$src = CtReputation::createSource($A, array('source_type' => 'GOOGLE', 'name' => 'GBP'))['id'];

// metrics: rating avg 4 (of 5), sentiment avg 0.8 (of 1)
CtReputationMetric::record($A, $src, array('metric' => 'RATING', 'observed_at' => '2025-01-01', 'value' => 4.0));
CtReputationMetric::record($A, $src, array('metric' => 'RATING', 'observed_at' => '2025-02-01', 'value' => 4.0));
CtReputationMetric::record($A, $src, array('metric' => 'SENTIMENT', 'observed_at' => '2025-02-01', 'value' => 0.8));

$config = array(
    'period_from' => '2025-01-01 00:00:00',
    'period_to' => '2025-12-31 23:59:59',
    'components' => array(
        array('key' => 'stars', 'source_id' => $src, 'metric' => 'RATING', 'weight' => 2, 'max' => 5),
        array('key' => 'sentiment', 'source_id' => $src, 'metric' => 'SENTIMENT', 'weight' => 1, 'max' => 1),
        array('key' => 'complaints', 'source_id' => $src, 'metric' => 'COMPLAINTS', 'weight' => 1, 'max' => 10, 'direction' => 'LOWER_IS_BETTER'),
    ),
);
$r = CtReputationScore::compute($A, $config);
check($r['ok'], 'score computed');

// --- Components/weights transparent ---
$byKey = array();
foreach ($r['components'] as $c) {
    $byKey[$c['key']] = $c;
}
check($byKey['stars']['raw_value'] === 4.0 && $byKey['stars']['normalized'] === 0.8 && $byKey['stars']['weight'] === 2.0, 'rating component: raw 4, normalized 0.8, weight 2');
check($byKey['sentiment']['normalized'] === 0.8, 'sentiment component normalized 0.8');

// --- Missing data explicit ---
check($byKey['complaints']['has_data'] === false && in_array('complaints', $r['missing'], true), 'component without data flagged missing');

// --- No opaque score: score is the transparent weighted average of components with data ---
// (0.8*2 + 0.8*1) / (2+1) = 0.8
check($r['score'] === 0.8, 'score = weighted average of available components (0.8)');
// recompute from the returned breakdown to prove transparency
$num = 0; $den = 0;
foreach ($r['components'] as $c) {
    if ($c['has_data']) { $num += $c['normalized'] * $c['weight']; $den += $c['weight']; }
}
check(round($num / $den, 4) === $r['score'], 'score is recomputable from the published components/weights (not opaque)');

// --- Confidence = data coverage ---
check($r['confidence'] === round(2 / 3, 4), 'confidence = 2 of 3 components have data');

// --- Period filter excludes out-of-range data (score null when none) ---
$empty = CtReputationScore::compute($A, array('period_from' => '2030-01-01 00:00:00', 'period_to' => '2030-12-31 23:59:59', 'components' => $config['components']));
check($empty['score'] === null && $empty['confidence'] === 0.0 && count($empty['missing']) === 3, 'no in-period data -> null score, all components missing (no magic value)');

// --- Validation ---
check(CtReputationScore::compute($A, array('components' => array()))['error'] === 'missing_components', 'missing components rejected');
check(CtReputationScore::compute($A, array('components' => array(array('key' => 'x', 'metric' => 'RATING', 'weight' => 0))))['error'] === 'invalid_component', 'invalid weight rejected');

// cleanup
foreach (array('ct_reputation_metrics', 'ct_reputation_sources', 'ct_entitlements') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "REPUTATION SCORE TEST PASS\n" : "REPUTATION SCORE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
