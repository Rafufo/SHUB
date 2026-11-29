<?php
/*
 * CulturaETS — participant aggregate metrics & audience classifications (PROJECT_IMPACT.md,
 * SECURITY_PRIVACY.md). Computes first-time / returning / local audience rates and occupation /
 * cost-per-participant from EVENT COUNTS only (no personal data — no PII). Aggregation sums the
 * numerators and denominators (never averages rates with differing denominators), and every rate
 * is returned together with its numerator/denominator so the denominator is persisted/derivable
 * and the figure is auditable. A rate is null when its denominator is 0 (no invented value).
 */
require_once(__DIR__ . '/CtDb.php');

class CtAudienceMetrics
{
    /**
     * Metrics for a single event.
     *
     * @param  int $orgId
     * @param  int $eventId
     * @return array|null  null if the event does not exist in the tenant
     */
    public static function eventMetrics($orgId, $eventId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $eventId = (int) $eventId;
        $stmt = mysqli_prepare($db, "SELECT capacity, actual_participants, first_time, returning, local_participants, cost, revenue FROM `ct_events` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $eventId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return null;
        }
        return self::compute(self::totalsFromRows(array($row)), 1);
    }

    /**
     * Aggregate metrics across all events of a project (tenant + project scoped).
     *
     * @param  int $orgId
     * @param  int $projectId
     * @return array
     */
    public static function projectAggregate($orgId, $projectId)
    {
        return self::aggregateWhere("org_id = " . (int) $orgId . " AND project_id = " . (int) $projectId);
    }

    /**
     * Aggregate metrics across all events of an organization.
     *
     * @param  int $orgId
     * @return array
     */
    public static function orgAggregate($orgId)
    {
        return self::aggregateWhere("org_id = " . (int) $orgId);
    }

    /**
     * @param  string $where
     * @return array
     */
    private static function aggregateWhere($where)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT capacity, actual_participants, first_time, returning, local_participants, cost, revenue FROM `ct_events` WHERE $where");
        $rows = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $rows[] = $r;
        }
        return self::compute(self::totalsFromRows($rows), count($rows));
    }

    /**
     * Sum event counts into denominators/numerators (nulls treated as 0).
     *
     * @param  array<int,array> $rows
     * @return array<string,float>
     */
    private static function totalsFromRows(array $rows)
    {
        $t = array('capacity' => 0.0, 'attendees' => 0.0, 'first_time' => 0.0, 'returning' => 0.0, 'local' => 0.0, 'cost' => 0.0, 'revenue' => 0.0);
        foreach ($rows as $r) {
            $t['capacity'] += (float) ($r['capacity'] ?? 0);
            $t['attendees'] += (float) ($r['actual_participants'] ?? 0);
            $t['first_time'] += (float) ($r['first_time'] ?? 0);
            $t['returning'] += (float) ($r['returning'] ?? 0);
            $t['local'] += (float) ($r['local_participants'] ?? 0);
            $t['cost'] += (float) ($r['cost'] ?? 0);
            $t['revenue'] += (float) ($r['revenue'] ?? 0);
        }
        return $t;
    }

    /**
     * Compute rates from summed totals. Each rate carries numerator + denominator.
     *
     * @param  array $t
     * @param  int   $eventCount
     * @return array
     */
    private static function compute(array $t, $eventCount)
    {
        return array(
            'events' => (int) $eventCount,
            'totals' => array(
                'attendees' => (int) $t['attendees'],
                'capacity' => (int) $t['capacity'],
                'first_time' => (int) $t['first_time'],
                'returning' => (int) $t['returning'],
                'local' => (int) $t['local'],
                'cost' => round($t['cost'], 2),
                'revenue' => round($t['revenue'], 2),
            ),
            'occupation_rate' => self::rate($t['attendees'], $t['capacity']),
            'new_audience_rate' => self::rate($t['first_time'], $t['attendees']),
            'returning_rate' => self::rate($t['returning'], $t['attendees']),
            'local_participation_rate' => self::rate($t['local'], $t['attendees']),
            'cost_per_participant' => self::rate($t['cost'], $t['attendees']),
        );
    }

    /**
     * Rate = numerator / denominator, with numerator/denominator preserved; null if denom 0.
     *
     * @param  float $num
     * @param  float $den
     * @return array{value:?float,numerator:float,denominator:float}
     */
    private static function rate($num, $den)
    {
        $value = ($den > 0) ? round($num / $den, 4) : null;
        return array('value' => $value, 'numerator' => round($num, 2), 'denominator' => round($den, 2));
    }
}
