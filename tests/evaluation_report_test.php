<?php
/*
 * CulturaETS — evaluation report export test.
 * required sections, baseline/target/result, limitations/confidence, no unsupported causal language.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtEvaluationReport.php');
require_once($M . '/CtEvent.php');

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
$A = 990490;
foreach (array('ct_measurements', 'ct_events', 'ct_indicators', 'ct_project_objectives', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
$proj = CtProject::create($A, array('title' => 'Festival', 'budget' => 10000, 'status' => 'CLOSED', 'period_start' => '2025-01-01', 'period_end' => '2025-12-31'))['id'];
CtObjective::create($A, $proj, array('title' => 'O1', 'level' => 'OUTPUT'));
$indA = CtIndicator::create($A, $proj, array('name' => 'Laboratori', 'type' => 'OUTPUT', 'unit' => 'n', 'direction' => 'HIGHER_IS_BETTER', 'baseline_value' => 0, 'target_value' => 10))['id'];
$indB = CtIndicator::create($A, $proj, array('name' => 'Soddisfazione', 'type' => 'OUTCOME', 'direction' => 'HIGHER_IS_BETTER', 'baseline_value' => 0, 'target_value' => 100))['id'];
CtMeasurement::record($A, $indA, array('measured_at' => '2025-06-01', 'value' => 8, 'confidence' => 'HIGH', 'evidence_document_version_id' => 11));
CtEvent::create($A, array('title' => 'E', 'start_date' => '2025-06-01', 'project_id' => $proj, 'capacity' => 100, 'actual_participants' => 80, 'first_time' => 40, 'local_participants' => 60, 'cost' => 3000, 'revenue' => 2000));

$r = CtEvaluationReport::build($A, $proj);
check($r !== null, 'report built');

// --- Baseline / target / result present per indicator ---
$indByName = array();
foreach ($r['indicators'] as $i) {
    $indByName[$i['name']] = $i;
}
check($indByName['Laboratori']['baseline'] === 0.0 && $indByName['Laboratori']['target'] === 10.0 && $indByName['Laboratori']['result'] === 8.0, 'indicator baseline/target/result reported');
check($indByName['Laboratori']['progress'] === 0.8, 'progress computed (8/10)');
check($indByName['Soddisfazione']['has_data'] === false && $indByName['Soddisfazione']['result'] === null, 'unmeasured indicator shown without a fake result');

// --- Confidence + limitations from real gaps ---
check(in_array($r['confidence'], array('ALTA', 'MEDIA', 'BASSA', 'INSUFFICIENTE'), true), 'overall confidence label present');
check($r['confidence'] === 'MEDIA', 'confidence MEDIA (1/2 indicators measured)');
check(count($r['limitations']) >= 1, 'limitations listed for missing measurements');
$limText = implode(' ', $r['limitations']);
check(strpos($limText, 'senza misurazioni') !== false, 'limitation names the unmeasured indicators');

// --- Markdown export contains all required sections ---
$md = CtEvaluationReport::toMarkdown($r);
foreach (CtEvaluationReport::SECTIONS as $sec) {
    check(strpos($md, '## ' . $sec) !== false, "export contains section: $sec");
}
check(strpos($md, 'baseline: 0') !== false && strpos($md, 'target: 10') !== false && strpos($md, 'risultato misurato: 8') !== false, 'export shows baseline/target/result');

// --- No unsupported causal language ---
check(CtEvaluationReport::containsCausalLanguage($md) === false, 'export uses no unsupported causal language');
// guard sanity: it does detect causal phrasing
check(CtEvaluationReport::containsCausalLanguage('Il progetto ha causato un aumento') === true, 'causal-language guard detects a causal claim');

// --- Tenant safety ---
check(CtEvaluationReport::build(999999, $proj) === null, 'cannot build report for another tenant');

// cleanup
foreach (array('ct_measurements', 'ct_events', 'ct_indicators', 'ct_project_objectives', 'ct_projects') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}

echo ($failures === 0 ? "EVALUATION REPORT TEST PASS\n" : "EVALUATION REPORT TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
