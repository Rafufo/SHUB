<?php
/*
 * CulturaETS — indicator formula engine V1 (PROJECT_IMPACT.md).
 * Pure, deterministic functions (no DB, no side effects). Every ratio returns its value together
 * with numerator/denominator and is null when the denominator is 0 (no invented value / no divide
 * by zero). Aggregation of percentages sums numerators and denominators — never a simple mean of
 * rates — so aggregates are mathematically correct even when denominators differ.
 */

class CtFormula
{
    /** occupation_rate = attendees / capacity */
    public static function occupationRate($attendees, $capacity)
    {
        return self::ratio($attendees, $capacity);
    }

    /** cost_per_participant = eligible_cost / attendees */
    public static function costPerParticipant($eligibleCost, $attendees)
    {
        return self::ratio($eligibleCost, $attendees);
    }

    /** new_audience_rate = first_time / attendees */
    public static function newAudienceRate($firstTime, $attendees)
    {
        return self::ratio($firstTime, $attendees);
    }

    /** local_participation_rate = local_attendees / attendees */
    public static function localParticipationRate($localAttendees, $attendees)
    {
        return self::ratio($localAttendees, $attendees);
    }

    /** return_rate = returned_within_window / eligible_first_time */
    public static function returnRate($returnedWithinWindow, $eligibleFirstTime)
    {
        return self::ratio($returnedWithinWindow, $eligibleFirstTime);
    }

    /** knowledge_gain = post_score - pre_score (may be negative; no denominator) */
    public static function knowledgeGain($postScore, $preScore)
    {
        return round((float) $postScore - (float) $preScore, 4);
    }

    /**
     * target_progress with edge cases and direction.
     * HIGHER_IS_BETTER: (current-baseline)/(target-baseline)
     * LOWER_IS_BETTER:  (baseline-current)/(baseline-target)
     * TARGET_RANGE:     1.0 inside [min,max], else proportional distance handled by caller.
     * Returns {value:?float, numerator, denominator}; null when target==baseline (undefined).
     *
     * @param  float  $current
     * @param  float  $baseline
     * @param  float  $target
     * @param  string $direction
     * @return array{value:?float,numerator:float,denominator:float}
     */
    public static function targetProgress($current, $baseline, $target, $direction = 'HIGHER_IS_BETTER')
    {
        $current = (float) $current;
        $baseline = (float) $baseline;
        $target = (float) $target;
        if ($direction === 'LOWER_IS_BETTER') {
            $num = $baseline - $current;
            $den = $baseline - $target;
        } else {
            $num = $current - $baseline;
            $den = $target - $baseline;
        }
        // target == baseline -> progress is undefined (no denominator).
        if (abs($den) < 1e-9) {
            return array('value' => null, 'numerator' => round($num, 4), 'denominator' => 0.0);
        }
        return array('value' => round($num / $den, 4), 'numerator' => round($num, 4), 'denominator' => round($den, 4));
    }

    /**
     * Aggregate a set of rate components correctly: sum numerators and denominators, then divide.
     * Each component is [numerator, denominator]. Returns {value:?float,numerator,denominator};
     * null when the summed denominator is 0.
     *
     * @param  array<int,array{0:float,1:float}> $components
     * @return array{value:?float,numerator:float,denominator:float}
     */
    public static function aggregateRate(array $components)
    {
        $num = 0.0;
        $den = 0.0;
        foreach ($components as $c) {
            $num += (float) $c[0];
            $den += (float) $c[1];
        }
        return self::ratio($num, $den);
    }

    /**
     * @param  float $num
     * @param  float $den
     * @return array{value:?float,numerator:float,denominator:float}
     */
    private static function ratio($num, $den)
    {
        $num = (float) $num;
        $den = (float) $den;
        $value = ($den != 0.0) ? round($num / $den, 4) : null;
        return array('value' => $value, 'numerator' => round($num, 4), 'denominator' => round($den, 4));
    }
}
