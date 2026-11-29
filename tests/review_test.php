<?php
/*
 * CulturaETS — extraction review feature test.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtExtractionReview.php');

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
$ORG = 990160;
$VER = 660001;
foreach (array('ct_facts', 'ct_audit_log', 'ct_document_extractions', 'ct_document_versions') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $ORG");
}
// seed a version row (for confidence) + an extraction
mysqli_query($db, "INSERT INTO ct_document_versions (id, org_id, document_id, version_no, safe_filename, stored_path, sha256, processing_status, class_confidence, created_at) VALUES ($VER, $ORG, 1, 1, 'd.pdf', 'x', 'sha', 'ready', 0.9, NOW()) ON DUPLICATE KEY UPDATE class_confidence=0.9");
$data = json_encode(array('denominazione' => 'Ente X', 'codice_fiscale' => '01234567897', 'sede' => 'Via Roma'));
mysqli_query($db, "INSERT INTO ct_document_extractions (org_id, version_id, doc_type, schema_version, data, model, source, created_at) VALUES ($ORG, $VER, 'STATUTO', 1, '" . mysqli_real_escape_string($db, $data) . "', 'llama3.1', 'ollama', NOW())");

// --- Build review: current vs extracted, source/confidence ---
$r = CtExtractionReview::build($ORG, $VER);
check($r['doc_type'] === 'STATUTO' && count($r['fields']) === 3, 'review lists extracted fields');
$byField = array();
foreach ($r['fields'] as $f) {
    $byField[$f['field']] = $f;
}
check($byField['denominazione']['extracted_value'] === 'Ente X' && $byField['denominazione']['current_value'] === null, 'shows extracted vs current (none yet)');
check($byField['denominazione']['confidence'] === 0.9 && $byField['denominazione']['source']['version_id'] === $VER && $byField['denominazione']['source']['page'] === 1, 'shows confidence + source/page');

// --- Accept ---
check(CtExtractionReview::accept($ORG, $VER, 'denominazione', 'owner@r.test'), 'accept denominazione');
$r2 = CtExtractionReview::build($ORG, $VER);
$cur = null;
foreach ($r2['fields'] as $f) {
    if ($f['field'] === 'denominazione') {
        $cur = $f['current_value'];
    }
}
check($cur === 'Ente X', 'accepted value becomes current');
check(CtAudit::countAction($ORG, 'fact.accept') === 1, 'accept audited');

// --- Edit ---
check(CtExtractionReview::edit($ORG, $VER, 'sede', 'Via Milano 5', 'owner@r.test'), 'edit sede');
check(CtFacts::currentValue($ORG, 'sede')['normalized_value'] === 'Via Milano 5', 'edited value stored/current');
check(CtAudit::countAction($ORG, 'fact.edit') === 1, 'edit audited');

// --- Reject ---
check(CtExtractionReview::reject($ORG, $VER, 'codice_fiscale', 'owner@r.test'), 'reject cf');
check(CtFacts::currentValue($ORG, 'codice_fiscale') === null, 'rejected field is not a fact');
check(CtAudit::countAction($ORG, 'fact.reject') === 1, 'reject audited');

// --- Batch confirmation audited ---
mysqli_query($db, "UPDATE ct_document_extractions SET data='" . mysqli_real_escape_string($db, json_encode(array('denominazione' => 'Ente X APS', 'codice_fiscale' => '01234567897', 'sede' => 'Via Roma'))) . "' WHERE org_id=$ORG AND version_id=$VER");
$sum = CtExtractionReview::batchConfirm($ORG, $VER, array(
    'denominazione' => array('action' => 'accept'),
    'codice_fiscale' => array('action' => 'edit', 'value' => '01234567897'),
    'sede' => array('action' => 'reject'),
), 'owner@r.test');
check($sum['applied'] === 3 && $sum['accepted'] === 1 && $sum['edited'] === 1 && $sum['rejected'] === 1, 'batch applied all decisions');
check(CtFacts::currentValue($ORG, 'denominazione')['normalized_value'] === 'Ente X APS', 'batch accept superseded to new value');
check(CtFacts::currentValue($ORG, 'codice_fiscale')['normalized_value'] === '01234567897', 'batch edit created fact');
check(CtAudit::countAction($ORG, 'review.batch_confirm') === 1, 'batch confirmation audited');

// cleanup
foreach (array('ct_facts', 'ct_audit_log', 'ct_document_extractions', 'ct_document_versions') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $ORG");
}

echo ($failures === 0 ? "REVIEW TEST PASS\n" : "REVIEW TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
