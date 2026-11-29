<?php
/*
 * CulturaETS — survey templates + T0/T1/T2 response capture test.
 * question types, measurement moment, project/event link, privacy controls.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtSurvey.php');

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
$A = 990460;
$B = 990461;
foreach (array($A, $B) as $o) {
    foreach (array('ct_survey_answers', 'ct_survey_responses', 'ct_survey_questions', 'ct_survey_templates') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}

// --- Template + typed questions ---
$tpl = CtSurvey::createTemplate($A, array('title' => 'Gradimento evento', 'anonymous' => true));
check($tpl['ok'], 'template created');
$tid = $tpl['id'];
$qSat = CtSurvey::addQuestion($A, $tid, array('code' => 'satisfaction', 'text' => 'Soddisfazione', 'qtype' => 'LIKERT', 'position' => 1));
$qKnow = CtSurvey::addQuestion($A, $tid, array('code' => 'knowledge', 'text' => 'Punteggio conoscenza', 'qtype' => 'NUMERIC', 'position' => 2));
$qRet = CtSurvey::addQuestion($A, $tid, array('code' => 'intention', 'text' => 'Torneresti?', 'qtype' => 'BOOLEAN', 'position' => 3));
$qOrigin = CtSurvey::addQuestion($A, $tid, array('code' => 'origin', 'text' => 'Provenienza', 'qtype' => 'SINGLE_CHOICE', 'options' => array('locale', 'regionale', 'nazionale'), 'position' => 4));
$qNotes = CtSurvey::addQuestion($A, $tid, array('code' => 'notes', 'text' => 'Note', 'qtype' => 'TEXT', 'position' => 5));
check($qSat['ok'] && $qKnow['ok'] && $qRet['ok'] && $qOrigin['ok'] && $qNotes['ok'], 'typed questions added');
check(count(CtSurvey::questions($A, $tid)) === 5, 'questions listed');

// --- Question validation ---
check(CtSurvey::addQuestion($A, $tid, array('text' => 'X', 'qtype' => 'ZZ'))['error'] === 'invalid_qtype', 'invalid question type rejected');
check(CtSurvey::addQuestion($A, $tid, array('text' => 'X', 'qtype' => 'SINGLE_CHOICE'))['error'] === 'options_required', 'choice question requires options');

// --- Submit responses at each moment, linked to project/event ---
$r0 = CtSurvey::submitResponse($A, $tid, array('moment' => 'T0', 'event_id' => 555, 'respondent_ref' => 'person-1',
    'answers' => array($qSat['id'] => 3, $qKnow['id'] => 40, $qRet['id'] => 1, $qOrigin['id'] => 'locale', $qNotes['id'] => 'ok')));
check($r0['ok'], 'T0 response submitted');
$r1 = CtSurvey::submitResponse($A, $tid, array('moment' => 'T1', 'event_id' => 555, 'respondent_ref' => 'person-1',
    'answers' => array($qSat['id'] => 5, $qKnow['id'] => 80)));
check($r1['ok'], 'T1 response submitted');
$r2 = CtSurvey::submitResponse($A, $tid, array('moment' => 'T2', 'project_id' => 777, 'answers' => array($qRet['id'] => 0)));
check($r2['ok'], 'T2 response submitted');
check(count(CtSurvey::responses($A, $tid)) === 3, 'all responses captured');
check(count(CtSurvey::responses($A, $tid, 'T1')) === 1, 'responses filterable by moment');

// --- Moment + link recorded ---
$respT0 = CtSurvey::responses($A, $tid, 'T0')[0];
check($respT0['moment'] === 'T0' && (int) $respT0['event_id'] === 555, 'response carries moment + event link');

// --- Answer type validation ---
check(CtSurvey::submitResponse($A, $tid, array('moment' => 'T0', 'answers' => array($qSat['id'] => 9)))['error'] === 'invalid_answer', 'likert out of range rejected');
check(CtSurvey::submitResponse($A, $tid, array('moment' => 'T0', 'answers' => array($qKnow['id'] => 'abc')))['error'] === 'invalid_answer', 'non-numeric rejected');
check(CtSurvey::submitResponse($A, $tid, array('moment' => 'T0', 'answers' => array($qOrigin['id'] => 'marziano')))['error'] === 'invalid_answer', 'choice outside options rejected');
check(CtSurvey::submitResponse($A, $tid, array('moment' => 'ZZ', 'answers' => array()))['error'] === 'invalid_moment', 'invalid moment rejected');
check(CtSurvey::submitResponse($A, $tid, array('moment' => 'T0', 'answers' => array(999999 => 1)))['error'] === 'unknown_question', 'answer to unknown question rejected');

// --- Privacy controls: respondent_ref stored only as an opaque hash (no raw identity) ---
$storedRef = $respT0['respondent_ref'];
check($storedRef === hash('sha256', 'person-1'), 'respondent ref stored as a hash (pseudonymous linkage)');
check($storedRef !== 'person-1' && strlen($storedRef) === 64, 'raw identifier never persisted');
$src = file_get_contents($M . '/CtSurvey.php');
check(strpos($src, 'respondent_name') === false && strpos($src, 'email') === false, 'no identity columns in survey capture (no PII)');

// --- Answers stored by type (num vs text) ---
$ansT0 = CtSurvey::answers($A, $r0['id']);
$map = array();
foreach ($ansT0 as $a) {
    $map[(int) $a['question_id']] = $a;
}
check((float) $map[$qSat['id']]['value_num'] === 3.0 && $map[$qSat['id']]['value_text'] === null, 'likert stored as numeric');
check($map[$qOrigin['id']]['value_text'] === 'locale' && $map[$qOrigin['id']]['value_num'] === null, 'choice stored as text');

// --- Tenant scoping ---
check(CtSurvey::addQuestion($B, $tid, array('text' => 'X', 'qtype' => 'TEXT'))['error'] === 'template_not_found', 'cannot add question to another tenant template');
check(CtSurvey::responses($B, $tid) === array(), 'responses not visible cross-tenant');

// cleanup
foreach (array($A, $B) as $o) {
    foreach (array('ct_survey_answers', 'ct_survey_responses', 'ct_survey_questions', 'ct_survey_templates') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}

echo ($failures === 0 ? "SURVEY TEST PASS\n" : "SURVEY TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
