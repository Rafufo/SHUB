<?php
/*
 * CulturaETS — event dashboard / evaluation (PROJECT_IMPACT.md).
 * Builds an event's evaluation from REAL data: attendance (planned vs actual, occupation),
 * cost/revenue (cost per participant), new-audience/local/returning rates, survey aggregates
 * (per-question averages by moment + paired T0->T1 gain), indicator contributions, and target
 * comparisons. Missing data yields nulls, never fabricated figures.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtEvent.php');
require_once(__DIR__ . '/CtIndicator.php');
require_once(__DIR__ . '/CtFormula.php');

class CtEventDashboard
{
    /**
     * @param  int $orgId
     * @param  int $eventId
     * @return array|null  null if the event is not in the tenant
     */
    public static function build($orgId, $eventId)
    {
        $orgId = (int) $orgId;
        $eventId = (int) $eventId;
        $ev = CtEvent::find($orgId, $eventId);
        if (!$ev) {
            return null;
        }

        $capacity = self::n($ev['capacity']);
        $planned = self::n($ev['planned_participants']);
        $actual = self::n($ev['actual_participants']);
        $firstTime = self::n($ev['first_time']);
        $returning = self::n($ev['returning']);
        $local = self::n($ev['local_participants']);
        $cost = self::f($ev['cost']);
        $revenue = self::f($ev['revenue']);

        // --- Attendance + comparison to planned ---
        $attendance = array(
            'capacity' => $capacity,
            'planned' => $planned,
            'actual' => $actual,
            'occupation_rate' => CtFormula::occupationRate((float) ($actual ?? 0), (float) ($capacity ?? 0))['value'],
            'planned_vs_actual' => ($planned !== null && $actual !== null) ? array(
                'delta' => $actual - $planned,
                'attainment' => CtFormula::aggregateRate(array(array($actual, $planned)))['value'],
            ) : null,
        );

        // --- Cost / revenue ---
        $economy = array(
            'cost' => $cost,
            'revenue' => $revenue,
            'balance' => ($cost !== null || $revenue !== null) ? round((float) ($revenue ?? 0) - (float) ($cost ?? 0), 2) : null,
            'cost_per_participant' => CtFormula::costPerParticipant((float) ($cost ?? 0), (float) ($actual ?? 0))['value'],
        );

        // --- Audience classifications ---
        $audience = array(
            'new_audience_rate' => CtFormula::newAudienceRate((float) ($firstTime ?? 0), (float) ($actual ?? 0))['value'],
            'returning_rate' => CtFormula::returnRate((float) ($returning ?? 0), (float) ($actual ?? 0))['value'],
            'local_participation_rate' => CtFormula::localParticipationRate((float) ($local ?? 0), (float) ($actual ?? 0))['value'],
        );

        // --- Survey aggregates ---
        $survey = self::surveyAggregate($orgId, $eventId);

        // --- Indicator contributions + target comparison ---
        $contributions = array();
        foreach (CtEvent::contributions($orgId, $eventId) as $c) {
            $ind = CtIndicator::find($orgId, (int) $c['indicator_id']);
            $target = null;
            $progress = null;
            if ($ind) {
                if ($ind['direction'] === 'TARGET_RANGE') {
                    $target = array('min' => self::f($ind['target_min']), 'max' => self::f($ind['target_max']));
                    $v = (float) $c['value'];
                    $progress = ($ind['target_min'] !== null && $ind['target_max'] !== null && $v >= (float) $ind['target_min'] && $v <= (float) $ind['target_max']) ? 1.0 : null;
                } else {
                    $target = self::f($ind['target_value']);
                    $baseline = $ind['baseline_value'] !== null ? (float) $ind['baseline_value'] : 0.0;
                    $progress = CtFormula::targetProgress((float) $c['value'], $baseline, (float) $ind['target_value'], $ind['direction'])['value'];
                }
            }
            $contributions[] = array(
                'indicator_id' => (int) $c['indicator_id'],
                'indicator_name' => $ind ? $ind['name'] : null,
                'measured_at' => $c['measured_at'],
                'value' => (float) $c['value'],
                'target' => $target,
                'progress_vs_target' => $progress,
            );
        }

        return array(
            'event' => array(
                'id' => (int) $ev['id'],
                'title' => $ev['title'],
                'start_date' => $ev['start_date'],
                'project_id' => $ev['project_id'] !== null ? (int) $ev['project_id'] : null,
            ),
            'attendance' => $attendance,
            'economy' => $economy,
            'audience' => $audience,
            'survey' => $survey,
            'indicator_contributions' => $contributions,
        );
    }

    /**
     * Aggregate survey answers for an event: per numeric/likert question average by moment,
     * response counts by moment, and paired T0->T1 gain (matched by respondent_ref).
     *
     * @param  int $orgId
     * @param  int $eventId
     * @return array
     */
    private static function surveyAggregate($orgId, $eventId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $eventId = (int) $eventId;

        // Response counts by moment.
        $counts = array('T0' => 0, 'T1' => 0, 'T2' => 0);
        $res = mysqli_query($db, "SELECT moment, COUNT(*) c FROM ct_survey_responses WHERE org_id = $orgId AND event_id = $eventId GROUP BY moment");
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            if (isset($counts[$r['moment']])) {
                $counts[$r['moment']] = (int) $r['c'];
            }
        }

        // Per question average (numeric answers only) by moment.
        $sql = "SELECT a.question_id, r.moment, q.code, q.text, AVG(a.value_num) avg_val, COUNT(a.value_num) n
                FROM ct_survey_answers a
                JOIN ct_survey_responses r ON r.id = a.response_id AND r.org_id = a.org_id
                JOIN ct_survey_questions q ON q.id = a.question_id AND q.org_id = a.org_id
                WHERE a.org_id = $orgId AND r.event_id = $eventId AND a.value_num IS NOT NULL
                GROUP BY a.question_id, r.moment, q.code, q.text";
        $byQuestion = array();
        $res = mysqli_query($db, $sql);
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $qid = (int) $r['question_id'];
            if (!isset($byQuestion[$qid])) {
                $byQuestion[$qid] = array('question_id' => $qid, 'code' => $r['code'], 'text' => $r['text'], 'by_moment' => array());
            }
            $byQuestion[$qid]['by_moment'][$r['moment']] = array('avg' => round((float) $r['avg_val'], 4), 'n' => (int) $r['n']);
        }

        // Paired T0->T1 gain per question (same respondent_ref answered both).
        $gainSql = "SELECT a0.question_id, AVG(a1.value_num - a0.value_num) gain, COUNT(*) n
                    FROM ct_survey_responses r0
                    JOIN ct_survey_answers a0 ON a0.response_id = r0.id AND a0.org_id = r0.org_id
                    JOIN ct_survey_responses r1 ON r1.org_id = r0.org_id AND r1.event_id = r0.event_id
                        AND r1.respondent_ref = r0.respondent_ref AND r1.moment = 'T1'
                    JOIN ct_survey_answers a1 ON a1.response_id = r1.id AND a1.org_id = r1.org_id AND a1.question_id = a0.question_id
                    WHERE r0.org_id = $orgId AND r0.event_id = $eventId AND r0.moment = 'T0'
                        AND r0.respondent_ref IS NOT NULL AND a0.value_num IS NOT NULL AND a1.value_num IS NOT NULL
                    GROUP BY a0.question_id";
        $gains = array();
        $res = mysqli_query($db, $gainSql);
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $gains[(int) $r['question_id']] = array('avg_gain' => round((float) $r['gain'], 4), 'pairs' => (int) $r['n']);
        }

        return array(
            'responses_by_moment' => $counts,
            'questions' => array_values($byQuestion),
            'paired_gain' => $gains,
        );
    }

    /**
     * @return int|null
     */
    private static function n($v)
    {
        return ($v === null || $v === '') ? null : (int) $v;
    }

    /**
     * @return float|null
     */
    private static function f($v)
    {
        return ($v === null || $v === '') ? null : (float) $v;
    }
}
