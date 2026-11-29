<?php
/*
 * CulturaETS — event dashboard / evaluation feature test.
 * attendance/cost/new audience/survey/indicator contribution, real data, comparison target.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtEventDashboard.php');
require_once($M . '/CtProject.php');
require_once($M . '/CtSurvey.php');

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
$A = 990480;
foreach (array('ct_survey_answers', 'ct_survey_responses', 'ct_survey_questions', 'ct_survey_templates', 'ct_measurements', 'ct_events', 'ct_indicators', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
$proj = CtProject::create($A, array('title' => 'Progetto'))['id'];
$ind = CtIndicator::create($A, $proj, array('name' => 'Partecipanti', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'baseline_value' => 0, 'target_value' => 100))['id'];

$ev = CtEvent::create($A, array('title' => 'Concerto', 'start_date' => '2025-07-01', 'project_id' => $proj,
    'capacity' => 200, 'planned_participants' => 150, 'actual_participants' => 160, 'first_time' => 100, 'returning' => 60, 'local_participants' => 120,
    'cost' => 4000, 'revenue' => 5000))['id'];

$d = CtEventDashboard::build($A, $ev);
check($d !== null && $d['event']['title'] === 'Concerto', 'event dashboard built');

// --- Attendance + planned comparison ---
check($d['attendance']['occupation_rate'] === 0.8 && $d['attendance']['actual'] === 160, 'attendance occupation 160/200');
check($d['attendance']['planned_vs_actual']['delta'] === 10 && $d['attendance']['planned_vs_actual']['attainment'] === round(160 / 150, 4), 'planned vs actual comparison');

// --- Cost ---
check($d['economy']['cost'] === 4000.0 && $d['economy']['balance'] === 1000.0, 'cost/revenue/balance');
check($d['economy']['cost_per_participant'] === 25.0, 'cost per participant 4000/160');

// --- New audience ---
check($d['audience']['new_audience_rate'] === round(100 / 160, 4) && $d['audience']['local_participation_rate'] === 0.75, 'new-audience + local rates');

// --- Indicator contribution + target comparison ---
CtEvent::contributeToIndicator($A, $ev, $ind, array('measured_at' => '2025-07-02', 'value' => 60));
$d = CtEventDashboard::build($A, $ev);
check(count($d['indicator_contributions']) === 1, 'indicator contribution present');
$c = $d['indicator_contributions'][0];
check($c['value'] === 60.0 && $c['target'] === 100.0 && $c['progress_vs_target'] === 0.6, 'contribution compared to indicator target (60/100)');

// --- Survey aggregates (per-question avg by moment + paired T0->T1 gain) ---
$tpl = CtSurvey::createTemplate($A, array('title' => 'Q'))['id'];
$qKnow = CtSurvey::addQuestion($A, $tpl, array('code' => 'knowledge', 'text' => 'Conoscenza', 'qtype' => 'NUMERIC'))['id'];
$qSat = CtSurvey::addQuestion($A, $tpl, array('code' => 'satisfaction', 'text' => 'Soddisfazione', 'qtype' => 'LIKERT'))['id'];
// respondent p1: T0 knowledge 30, T1 knowledge 70 (gain 40); p2: T0 40, T1 80 (gain 40)
CtSurvey::submitResponse($A, $tpl, array('moment' => 'T0', 'event_id' => $ev, 'respondent_ref' => 'p1', 'answers' => array($qKnow => 30)));
CtSurvey::submitResponse($A, $tpl, array('moment' => 'T1', 'event_id' => $ev, 'respondent_ref' => 'p1', 'answers' => array($qKnow => 70, $qSat => 5)));
CtSurvey::submitResponse($A, $tpl, array('moment' => 'T0', 'event_id' => $ev, 'respondent_ref' => 'p2', 'answers' => array($qKnow => 40)));
CtSurvey::submitResponse($A, $tpl, array('moment' => 'T1', 'event_id' => $ev, 'respondent_ref' => 'p2', 'answers' => array($qKnow => 80, $qSat => 3)));

$d = CtEventDashboard::build($A, $ev);
check($d['survey']['responses_by_moment']['T0'] === 2 && $d['survey']['responses_by_moment']['T1'] === 2, 'survey response counts by moment');
$qById = array();
foreach ($d['survey']['questions'] as $q) {
    $qById[$q['question_id']] = $q;
}
check($qById[$qKnow]['by_moment']['T0']['avg'] === 35.0 && $qById[$qKnow]['by_moment']['T1']['avg'] === 75.0, 'per-question average by moment (knowledge 35->75)');
check($qById[$qSat]['by_moment']['T1']['avg'] === 4.0, 'satisfaction average (T1 = 4)');
check($d['survey']['paired_gain'][$qKnow]['avg_gain'] === 40.0 && $d['survey']['paired_gain'][$qKnow]['pairs'] === 2, 'paired T0->T1 knowledge gain = 40 over 2 respondents');

// --- Missing-data state ---
$evEmpty = CtEvent::create($A, array('title' => 'Vuoto', 'start_date' => '2025-08-01', 'capacity' => 0, 'actual_participants' => 0))['id'];
$de = CtEventDashboard::build($A, $evEmpty);
check($de['attendance']['occupation_rate'] === null && $de['economy']['cost_per_participant'] === null, 'zero denominators -> null (no fake values)');
check($de['survey']['responses_by_moment']['T0'] === 0 && $de['indicator_contributions'] === array(), 'no survey/contributions for empty event');

// --- Tenant safety ---
check(CtEventDashboard::build(999999, $ev) === null, 'cannot build dashboard for another tenant event');

// cleanup
foreach (array('ct_survey_answers', 'ct_survey_responses', 'ct_survey_questions', 'ct_survey_templates', 'ct_measurements', 'ct_events', 'ct_indicators', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}

echo ($failures === 0 ? "EVENT DASHBOARD TEST PASS\n" : "EVENT DASHBOARD TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
