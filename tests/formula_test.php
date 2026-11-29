<?php
/*
 * CulturaETS — indicator formula engine V1 unit suite.
 * specified formulas, zero denominator handled, percent aggregation mathematically correct.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtFormula.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

// --- Specified rate formulas ---
check(CtFormula::occupationRate(80, 100)['value'] === 0.8, 'occupation_rate = attendees/capacity');
check(CtFormula::costPerParticipant(1000, 40)['value'] === 25.0, 'cost_per_participant = cost/attendees');
check(CtFormula::newAudienceRate(60, 80)['value'] === 0.75, 'new_audience_rate = first_time/attendees');
check(CtFormula::localParticipationRate(50, 80)['value'] === 0.625, 'local_participation_rate = local/attendees');
check(CtFormula::returnRate(30, 120)['value'] === 0.25, 'return_rate = returned/eligible_first_time');

// --- knowledge_gain (difference, can be negative) ---
check(CtFormula::knowledgeGain(80, 55) === 25.0, 'knowledge_gain = post - pre');
check(CtFormula::knowledgeGain(40, 60) === -20.0, 'knowledge_gain can be negative');

// --- Numerator/denominator preserved (derivable/auditable) ---
$occ = CtFormula::occupationRate(80, 100);
check($occ['numerator'] == 80 && $occ['denominator'] == 100, 'rate carries numerator + denominator');

// --- Zero denominator handled (null, no divide-by-zero) ---
check(CtFormula::occupationRate(50, 0)['value'] === null, 'zero capacity -> null occupation');
check(CtFormula::newAudienceRate(10, 0)['value'] === null, 'zero attendees -> null new-audience');
check(CtFormula::returnRate(5, 0)['value'] === null, 'zero eligible -> null return rate');

// --- Percent aggregation mathematically correct (sum num/den, not mean of rates) ---
$agg = CtFormula::aggregateRate(array(array(80, 100), array(20, 300)));
check($agg['value'] === 0.25 && $agg['numerator'] == 100 && $agg['denominator'] == 400, 'aggregate = sum(num)/sum(den) = 100/400 = 0.25');
// naive mean would be (0.8 + 0.0667)/2 ≈ 0.433 -> must differ
check(abs($agg['value'] - ((0.8 + (20 / 300)) / 2)) > 0.1, 'aggregate is NOT the simple mean of per-event rates');
check(CtFormula::aggregateRate(array(array(0, 0), array(0, 0)))['value'] === null, 'all-zero denominators -> null aggregate');
check(CtFormula::aggregateRate(array())['value'] === null, 'empty aggregate -> null');

// --- target_progress with direction + edge cases ---
$tp = CtFormula::targetProgress(300, 100, 500, 'HIGHER_IS_BETTER');
check($tp['value'] === 0.5, 'target_progress higher = (current-baseline)/(target-baseline) = 200/400');
$tpl = CtFormula::targetProgress(40, 100, 20, 'LOWER_IS_BETTER');
check($tpl['value'] === 0.75, 'target_progress lower = (baseline-current)/(baseline-target) = 60/80');
check(CtFormula::targetProgress(150, 100, 100, 'HIGHER_IS_BETTER')['value'] === null, 'target==baseline -> undefined (null)');
check(CtFormula::targetProgress(100, 100, 500, 'HIGHER_IS_BETTER')['value'] === 0.0, 'no progress from baseline -> 0');
check(CtFormula::targetProgress(500, 100, 500, 'HIGHER_IS_BETTER')['value'] === 1.0, 'reaching target -> 1.0');

echo ($failures === 0 ? "FORMULA TEST PASS\n" : "FORMULA TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
