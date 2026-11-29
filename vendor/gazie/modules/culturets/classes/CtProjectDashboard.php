<?php
/*
 * CulturaETS — project dashboard aggregation (PROJECT_IMPACT.md, UX_FLOW.md).
 * Builds the project dashboard data model from REAL data: progress (per indicator, by level),
 * economy (budget vs cost/revenue), people (audience aggregates), output/outcome/impact counts,
 * evidence coverage and alerts. Missing data is reported as an explicit missing-data state
 * (has_data=false, null values, alerts) — never as a fabricated number.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtProject.php');
require_once(__DIR__ . '/CtObjective.php');
require_once(__DIR__ . '/CtIndicator.php');
require_once(__DIR__ . '/CtMeasurement.php');
require_once(__DIR__ . '/CtEvent.php');
require_once(__DIR__ . '/CtAudienceMetrics.php');
require_once(__DIR__ . '/CtFormula.php');

class CtProjectDashboard
{
    /**
     * Build the dashboard model for a project, or null if the project is not in the tenant.
     *
     * @param  int $orgId
     * @param  int $projectId
     * @return array|null
     */
    public static function build($orgId, $projectId)
    {
        $orgId = (int) $orgId;
        $projectId = (int) $projectId;
        $project = CtProject::find($orgId, $projectId);
        if (!$project) {
            return null;
        }

        $indicators = CtIndicator::listForProject($orgId, $projectId);
        $alerts = array();

        // --- Progress per indicator (from latest measurement vs baseline/target) ---
        $progress = array();
        $levelBuckets = array('OUTPUT' => array(), 'OUTCOME' => array(), 'IMPACT' => array(), 'INPUT' => array());
        foreach ($indicators as $indRow) {
            $ind = CtIndicator::find($orgId, (int) $indRow['id']);
            $latest = CtMeasurement::latest($orgId, (int) $ind['id']);
            $hasData = $latest !== null;
            $prog = null;
            if ($hasData) {
                if ($ind['direction'] === 'TARGET_RANGE') {
                    $v = (float) $latest['value'];
                    $inRange = ($ind['target_min'] !== null && $ind['target_max'] !== null
                        && $v >= (float) $ind['target_min'] && $v <= (float) $ind['target_max']);
                    $prog = array('value' => $inRange ? 1.0 : null, 'numerator' => null, 'denominator' => null);
                    if (!$inRange) {
                        $alerts[] = self::alert('target_range_unmet', 'Indicatore fuori intervallo target', (int) $ind['id']);
                    }
                } else {
                    $baseline = $ind['baseline_value'] !== null ? (float) $ind['baseline_value'] : 0.0;
                    $prog = CtFormula::targetProgress((float) $latest['value'], $baseline, (float) $ind['target_value'], $ind['direction']);
                    if ($prog['value'] === null) {
                        $alerts[] = self::alert('target_undefined', 'Target uguale alla baseline: progresso non calcolabile', (int) $ind['id']);
                    }
                }
            } else {
                $alerts[] = self::alert('indicator_no_measurement', 'Indicatore senza misurazioni', (int) $ind['id']);
            }
            $level = in_array($ind['type'], array('OUTPUT', 'OUTCOME', 'IMPACT', 'INPUT'), true) ? $ind['type'] : 'OUTPUT';
            $entry = array(
                'indicator_id' => (int) $ind['id'],
                'name' => $ind['name'],
                'level' => $level,
                'direction' => $ind['direction'],
                'has_data' => $hasData,
                'latest_value' => $hasData ? (float) $latest['value'] : null,
                'progress' => $prog !== null ? $prog['value'] : null,
            );
            $progress[] = $entry;
            if ($prog !== null && $prog['value'] !== null) {
                $levelBuckets[$level][] = $prog['value'];
            }
        }

        // Per-level average progress (only over indicators that have a computable value).
        $byLevel = array();
        foreach (array('OUTPUT', 'OUTCOME', 'IMPACT') as $lvl) {
            $vals = $levelBuckets[$lvl];
            $byLevel[$lvl] = array(
                'indicators' => self::countLevel($indicators, $lvl),
                'measured' => count($vals),
                'avg_progress' => count($vals) > 0 ? round(array_sum($vals) / count($vals), 4) : null,
            );
        }

        // --- Economy (budget vs event cost/revenue) ---
        $events = CtEvent::listForProject($orgId, $projectId);
        $totCost = 0.0;
        $totRev = 0.0;
        foreach ($events as $ev) {
            $totCost += (float) ($ev['cost'] ?? 0);
            $totRev += (float) ($ev['revenue'] ?? 0);
        }
        $budget = $project['budget'] !== null ? (float) $project['budget'] : null;
        $economy = array(
            'budget' => $budget,
            'total_cost' => round($totCost, 2),
            'total_revenue' => round($totRev, 2),
            'balance' => round($totRev - $totCost, 2),
            'budget_used_rate' => ($budget !== null && $budget > 0) ? round($totCost / $budget, 4) : null,
        );
        if ($budget !== null && $totCost > $budget) {
            $alerts[] = self::alert('budget_exceeded', 'Costi superiori al budget di progetto', $projectId);
        }
        if (empty($events)) {
            $alerts[] = self::alert('no_events', 'Nessun evento/attività registrato', $projectId);
        }

        // --- People (audience aggregates) ---
        $people = CtAudienceMetrics::projectAggregate($orgId, $projectId);

        // --- Evidence coverage ---
        $evidence = self::evidence($orgId, $projectId);

        return array(
            'project' => array(
                'id' => (int) $project['id'],
                'title' => $project['title'],
                'status' => $project['status'],
                'period_start' => $project['period_start'],
                'period_end' => $project['period_end'],
            ),
            'progress' => $progress,
            'progress_by_level' => $byLevel,
            'economy' => $economy,
            'people' => $people,
            'levels' => array(
                'objectives' => array(
                    'OUTPUT' => count(CtObjective::listForProject($orgId, $projectId, 'OUTPUT')),
                    'OUTCOME' => count(CtObjective::listForProject($orgId, $projectId, 'OUTCOME')),
                    'IMPACT' => count(CtObjective::listForProject($orgId, $projectId, 'IMPACT')),
                ),
                'indicators' => array(
                    'OUTPUT' => self::countLevel($indicators, 'OUTPUT'),
                    'OUTCOME' => self::countLevel($indicators, 'OUTCOME'),
                    'IMPACT' => self::countLevel($indicators, 'IMPACT'),
                ),
            ),
            'evidence' => $evidence,
            'alerts' => $alerts,
        );
    }

    /**
     * @return array{measurements:int,with_evidence:int,coverage:?float}
     */
    private static function evidence($orgId, $projectId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $projectId = (int) $projectId;
        // Measurements of indicators belonging to this project.
        $sql = "SELECT COUNT(*) total, SUM(CASE WHEN m.evidence_document_version_id IS NOT NULL THEN 1 ELSE 0 END) with_ev
                FROM ct_measurements m JOIN ct_indicators i ON i.id = m.indicator_id AND i.org_id = m.org_id
                WHERE m.org_id = $orgId AND i.project_id = $projectId";
        $row = mysqli_fetch_assoc(mysqli_query($db, $sql));
        $total = (int) ($row['total'] ?? 0);
        $withEv = (int) ($row['with_ev'] ?? 0);
        return array(
            'measurements' => $total,
            'with_evidence' => $withEv,
            'coverage' => $total > 0 ? round($withEv / $total, 4) : null,
        );
    }

    /**
     * @param  array<int,array> $indicators
     * @param  string           $level
     * @return int
     */
    private static function countLevel(array $indicators, $level)
    {
        $n = 0;
        foreach ($indicators as $i) {
            if ($i['type'] === $level) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * @param  string $type
     * @param  string $message
     * @param  int    $ref
     * @return array
     */
    private static function alert($type, $message, $ref)
    {
        return array('type' => $type, 'message' => $message, 'ref' => (int) $ref);
    }
}
