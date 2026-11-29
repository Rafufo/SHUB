<?php
/*
 * CulturaETS — organization-level cultural impact aggregation (PROJECT_IMPACT.md, CULTURA_SPEC.md).
 * Rolls impact up the event -> project -> organization hierarchy. Audience percentages use summed
 * numerators/denominators (correct denominators, never a mean of rates). A period filter constrains
 * events (by start_date) and indicator measurements (by measured_at). Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtAudienceAnalytics.php');
require_once(__DIR__ . '/CtIndicator.php');
require_once(__DIR__ . '/CtFormula.php');

class CtImpactAggregation
{
    /**
     * Organization impact aggregation with optional period filter.
     *
     * @param  int   $orgId
     * @param  array $filters  date_from ('Y-m-d'), date_to ('Y-m-d')
     * @return array
     */
    public static function organizationImpact($orgId, array $filters = array())
    {
        $orgId = (int) $orgId;
        $period = array(
            'date_from' => isset($filters['date_from']) ? $filters['date_from'] : null,
            'date_to' => isset($filters['date_to']) ? $filters['date_to'] : null,
        );

        // Org-wide audience (correct denominators inside CtAudienceAnalytics).
        $audience = CtAudienceAnalytics::aggregate($orgId, $filters);

        // Per-project rollup (event -> project) and org indicator rollup by level.
        $db = CtDb::conn();
        $projRes = mysqli_query($db, "SELECT id, title FROM ct_projects WHERE org_id = $orgId ORDER BY id");
        $byProject = array();
        $levelAgg = array('OUTPUT' => array(), 'OUTCOME' => array(), 'IMPACT' => array());
        while ($projRes && ($p = mysqli_fetch_assoc($projRes))) {
            $pid = (int) $p['id'];
            $pAudience = CtAudienceAnalytics::aggregate($orgId, array_merge($filters, array('project_id' => $pid)));
            $progressVals = array();
            foreach (CtIndicator::listForProject($orgId, $pid) as $indRow) {
                $ind = CtIndicator::find($orgId, (int) $indRow['id']);
                $latest = self::latestMeasurementInPeriod($orgId, (int) $ind['id'], $period);
                if ($latest === null || $ind['direction'] === 'TARGET_RANGE') {
                    continue; // undecidable / range handled elsewhere
                }
                $baseline = $ind['baseline_value'] !== null ? (float) $ind['baseline_value'] : 0.0;
                $prog = CtFormula::targetProgress((float) $latest, $baseline, (float) $ind['target_value'], $ind['direction'])['value'];
                if ($prog !== null) {
                    $progressVals[] = $prog;
                    $lvl = in_array($ind['type'], array('OUTPUT', 'OUTCOME', 'IMPACT'), true) ? $ind['type'] : 'OUTPUT';
                    $levelAgg[$lvl][] = $prog;
                }
            }
            $byProject[] = array(
                'project_id' => $pid,
                'title' => $p['title'],
                'events' => $pAudience['events'],
                'attendees' => $pAudience['totals']['attendees'],
                'avg_indicator_progress' => count($progressVals) > 0 ? round(array_sum($progressVals) / count($progressVals), 4) : null,
            );
        }

        $byLevel = array();
        foreach (array('OUTPUT', 'OUTCOME', 'IMPACT') as $lvl) {
            $vals = $levelAgg[$lvl];
            $byLevel[$lvl] = array(
                'measured' => count($vals),
                'avg_progress' => count($vals) > 0 ? round(array_sum($vals) / count($vals), 4) : null,
            );
        }

        return array(
            'period' => $period,
            'projects' => count($byProject),
            'events' => $audience['events'],
            'audience' => $audience,
            'by_project' => $byProject,
            'indicators_by_level' => $byLevel,
        );
    }

    /**
     * Latest measurement value for an indicator within the period (or overall if no period).
     *
     * @return float|null
     */
    private static function latestMeasurementInPeriod($orgId, $indicatorId, array $period)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $indicatorId = (int) $indicatorId;
        $where = "org_id=$orgId AND indicator_id=$indicatorId";
        if (!empty($period['date_from'])) {
            $where .= " AND measured_at >= '" . mysqli_real_escape_string($db, (string) $period['date_from']) . "'";
        }
        if (!empty($period['date_to'])) {
            $where .= " AND measured_at <= '" . mysqli_real_escape_string($db, (string) $period['date_to']) . "'";
        }
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT value FROM ct_measurements WHERE $where ORDER BY measured_at DESC, id DESC LIMIT 1"));
        return $row ? (float) $row[0] : null;
    }
}
