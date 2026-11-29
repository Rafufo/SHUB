<?php
/*
 * CulturaETS — document diff + timeline events test.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtDiff.php');
require($M . '/CtFacts.php');
require($M . '/CtTimeline.php');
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

// --- Diff (pure): shows changed fields ---
$old = array('denominazione' => 'Ente X', 'rea' => 'BA-1', 'sede' => 'Bari');
$new = array('denominazione' => 'Ente X APS', 'rea' => 'BA-1', 'data' => '2025-01-01');
$ch = CtDiff::fields($old, $new);
$map = array();
foreach ($ch as $c) {
    $map[$c['field']] = $c;
}
check(!isset($map['rea']), 'unchanged field not in diff');
check($map['denominazione']['type'] === 'modified' && $map['denominazione']['new'] === 'Ente X APS', 'modified field shown');
check($map['sede']['type'] === 'removed', 'removed field shown');
check($map['data']['type'] === 'added', 'added field shown');
check(CtDiff::hasChanges($old, $new) && !CtDiff::hasChanges($old, $old), 'hasChanges');

// --- Timeline: only confirmed changes create events ---
$db = CtDb::conn();
$ORG = 990180;
$VER = 670001;
foreach (array('ct_facts', 'ct_timeline_events', 'ct_audit_log', 'ct_document_extractions', 'ct_document_versions') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $ORG");
}
mysqli_query($db, "INSERT INTO ct_document_versions (id, org_id, document_id, version_no, safe_filename, stored_path, sha256, processing_status, class_confidence, created_at) VALUES ($VER,$ORG,1,1,'d.pdf','x','sha','ready',0.9,NOW()) ON DUPLICATE KEY UPDATE class_confidence=0.9");
mysqli_query($db, "INSERT INTO ct_document_extractions (org_id, version_id, doc_type, schema_version, data, model, source, created_at) VALUES ($ORG,$VER,'STATUTO',1,'" . mysqli_real_escape_string($db, json_encode(array('denominazione' => 'Ente X'))) . "','m','ollama',NOW())");

// Unconfirmed AI output: recording an extracted fact must NOT create a timeline event.
CtFacts::recordExtracted($ORG, 'denominazione', 'Ente X', 'Ente X', 'extraction', $VER, 0.8);
check(CtTimeline::count($ORG) === 0, 'no timeline event for unconfirmed AI output');

// Confirm (accept) a NEW value -> timeline event.
CtExtractionReview::accept($ORG, $VER, 'denominazione', 'owner@t.test');
check(CtTimeline::count($ORG) === 1, 'confirmed change creates a timeline event');
$ev = CtTimeline::events($ORG)[0];
check($ev['field'] === 'denominazione' && $ev['new_value'] === 'Ente X' && $ev['old_value'] === null && $ev['actor'] === 'owner@t.test', 'timeline event carries field/old/new/actor');

// Confirm the SAME value again -> no new event.
CtExtractionReview::accept($ORG, $VER, 'denominazione', 'owner@t.test');
check(CtTimeline::count($ORG) === 1, 'no event when confirmed value is unchanged');

// Edit to a different value -> new event.
CtExtractionReview::edit($ORG, $VER, 'denominazione', 'Ente X APS', 'owner@t.test');
check(CtTimeline::count($ORG) === 2, 'edit to new value creates a timeline event');
$ev2 = CtTimeline::events($ORG)[0];
check($ev2['old_value'] === 'Ente X' && $ev2['new_value'] === 'Ente X APS', 'event shows old->new');

// Reject -> no event.
CtExtractionReview::reject($ORG, $VER, 'denominazione', 'owner@t.test');
check(CtTimeline::count($ORG) === 2, 'reject creates no timeline event');

// cleanup
foreach (array('ct_facts', 'ct_timeline_events', 'ct_audit_log', 'ct_document_extractions', 'ct_document_versions') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $ORG");
}

echo ($failures === 0 ? "DIFF/TIMELINE TEST PASS\n" : "DIFF/TIMELINE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
