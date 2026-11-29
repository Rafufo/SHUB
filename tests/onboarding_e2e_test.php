<?php
/*
 * CulturaETS — end-to-end onboarding: documents/RUNTS steps + completion transition.
 * uploads process asynchronously, required fields reviewed, RUNTS result integrated,
 * onboarding completes to dashboard.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOnboarding.php');
require($M . '/CtRuntsSnapshot.php');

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
$ORG = 990300;
$CF = '01234567897';
foreach (array('ct_onboarding_states', 'ct_document_versions', 'ct_runts_snapshots', 'ct_timeline_events', 'ct_audit_log') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $ORG");
}
mysqli_query($db, "DELETE FROM ct_runts_registry");
mysqli_query($db, "DELETE FROM ct_runts_datasets");

// Required identity steps.
CtOnboarding::saveStep($ORG, 'ENTE', array('denominazione' => 'Ente Cultura Viva', 'cf' => $CF));
CtOnboarding::saveStep($ORG, 'RAPPRESENTANTE', array('full_name' => 'Mario Rossi'));
CtOnboarding::saveStep($ORG, 'PROFILO', array('sede' => 'Bari'));

// --- Documents: uploads process asynchronously ---
mysqli_query($db, "INSERT INTO ct_document_versions (id, org_id, document_id, version_no, safe_filename, stored_path, sha256, processing_status, class_confidence, created_at) VALUES (771001,$ORG,1,1,'a.pdf','x','s1','processing',NULL,NOW())");
mysqli_query($db, "INSERT INTO ct_document_versions (id, org_id, document_id, version_no, safe_filename, stored_path, sha256, processing_status, class_confidence, created_at) VALUES (771002,$ORG,2,1,'b.pdf','y','s2','ready',0.9,NOW())");
CtOnboarding::saveDocumentsStep($ORG, array(771001, 771002));
$pending = CtOnboarding::documentsPending($ORG);
check($pending === array(771001), 'documents step saved while one upload still processing (async)');
check(in_array('DOCUMENTI', CtOnboarding::get($ORG)['completed_steps'], true), 'documents step recorded without blocking on processing');

// Async pipeline finishes the pending document later.
mysqli_query($db, "UPDATE ct_document_versions SET processing_status='ready', class_confidence=0.8 WHERE id=771001");
check(CtOnboarding::documentsPending($ORG) === array(), 'no documents pending once async processing completes');

// --- RUNTS result integrated ---
$CHK = str_repeat('c', 64);
mysqli_query($db, "INSERT INTO ct_runts_datasets (source_url, publication_date, retrieved_at, checksum, stored_path, status, created_at) VALUES ('https://servizi.lavoro.gov.it/runts/ds.xlsx','2026-02-01',NOW(),'$CHK','/x','current',NOW())");
$stmt = mysqli_prepare($db, "INSERT INTO ct_runts_registry (codice_fiscale, denominazione, sezione, numero_repertorio, data_iscrizione, dataset_checksum, imported_at) VALUES (?,?,?,?,?,?,NOW())");
$dn = 'Ente Cultura Viva';
$sz = 'APS';
$rp = 'REP-9';
$di = '2023-01-01';
mysqli_stmt_bind_param($stmt, 'ssssss', $CF, $dn, $sz, $rp, $di, $CHK);
mysqli_stmt_execute($stmt);

$runts = CtOnboarding::saveRuntsStep($ORG, $CF, 'owner@t.test');
check($runts['status'] === 'unique' && $runts['integrated'] === true, 'RUNTS unique match integrated');
check($runts['snapshot_id'] > 0 && CtRuntsSnapshot::current($ORG)['denomination'] === 'Ente Cultura Viva', 'RUNTS snapshot recorded for the organization');

// --- Completion blocked until required steps + fields reviewed ---
$early = CtOnboarding::complete($ORG, 'owner@t.test');
check($early['ok'] === false && in_array('CONTABILITA', $early['missing'], true), 'completion blocked while a required step is missing');

// Required-field review: a required field left empty blocks completion.
$ORG2 = 990301;
mysqli_query($db, "DELETE FROM ct_onboarding_states WHERE org_id = $ORG2");
CtOnboarding::saveStep($ORG2, 'ENTE', array('denominazione' => 'X', 'cf' => ''));
CtOnboarding::saveStep($ORG2, 'RAPPRESENTANTE', array('full_name' => 'Y'));
CtOnboarding::saveStep($ORG2, 'PROFILO', array());
CtOnboarding::saveStep($ORG2, 'CONTABILITA', array('regime' => 'ordinario'));
$rv = CtOnboarding::reviewRequiredFields($ORG2);
check(in_array('ENTE.cf', $rv, true), 'required field review flags empty CF');
check(CtOnboarding::complete($ORG2)['ok'] === false, 'completion blocked pending required-field review');

// --- Complete the required accounting step, then finish to dashboard ---
CtOnboarding::saveStep($ORG, 'CONTABILITA', array('regime' => 'ordinario'));
check(CtOnboarding::reviewRequiredFields($ORG) === array(), 'all required fields reviewed');
$done = CtOnboarding::complete($ORG, 'owner@t.test');
check($done['ok'] === true && $done['redirect'] === 'dashboard', 'onboarding completes to dashboard');
check(CtOnboarding::isComplete($ORG), 'onboarding state marked complete');
check(CtOnboarding::guardRedirect($ORG, 'dashboard') === null, 'dashboard route unlocked after completion');
check(in_array('COMPLETAMENTO', CtOnboarding::get($ORG)['completed_steps'], true), 'completion step recorded');

// cleanup
foreach (array($ORG, $ORG2) as $o) {
    foreach (array('ct_onboarding_states', 'ct_document_versions', 'ct_runts_snapshots', 'ct_timeline_events', 'ct_audit_log') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}
mysqli_query($db, "DELETE FROM ct_runts_registry");
mysqli_query($db, "DELETE FROM ct_runts_datasets");

echo ($failures === 0 ? "ONBOARDING E2E TEST PASS\n" : "ONBOARDING E2E TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
