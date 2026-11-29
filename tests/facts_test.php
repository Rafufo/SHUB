<?php
/*
 * CulturaETS — facts: extraction vs confirmed, history, current projection, traceability.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtFacts.php');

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
$ORG = 990150;
mysqli_query($db, "DELETE FROM ct_facts WHERE org_id = $ORG");

// --- Machine extraction is NOT current (separate from confirmed) ---
$f1 = CtFacts::recordExtracted($ORG, 'denominazione', array('v' => 'Ente Alfa'), 'Ente Alfa', 'extraction', 7001, 0.8);
check($f1 > 0, 'extracted fact recorded');
check(CtFacts::currentValue($ORG, 'denominazione') === null, 'extraction is not current (not in projection)');
check(count(CtFacts::currentProjection($ORG)) === 0, 'projection empty before confirmation');

// --- Confirmation makes it current, traceable ---
check(CtFacts::confirm($f1, 'owner@x.test'), 'fact confirmed');
$cur = CtFacts::currentValue($ORG, 'denominazione');
check($cur && $cur['normalized_value'] === 'Ente Alfa', 'confirmed fact is current');
check((int) $cur['source_document_version_id'] === 7001 && $cur['confirmed_by'] === 'owner@x.test' && $cur['source_type'] === 'extraction', 'source traceable (version + confirmer + type)');
check(count(CtFacts::currentProjection($ORG)) === 1, 'projection has the confirmed fact');

// --- New extraction does not change current until confirmed ---
$f2 = CtFacts::recordExtracted($ORG, 'denominazione', array('v' => 'Ente Alfa APS'), 'Ente Alfa APS', 'extraction', 7002, 0.9);
check(CtFacts::currentValue($ORG, 'denominazione')['normalized_value'] === 'Ente Alfa', 'current unchanged by unconfirmed extraction');

// --- Confirming supersedes: history preserved ---
check(CtFacts::confirm($f2, 'owner@x.test'), 'confirm new value');
check(CtFacts::currentValue($ORG, 'denominazione')['normalized_value'] === 'Ente Alfa APS', 'current is the new confirmed value');
$hist = CtFacts::history($ORG, 'denominazione');
check(count($hist) === 2, 'history keeps both facts');
$old = null;
$new = null;
foreach ($hist as $h) {
    if ((int) $h['id'] === $f1) {
        $old = $h;
    }
    if ((int) $h['id'] === $f2) {
        $new = $h;
    }
}
check($old && (int) $old['is_current'] === 0 && $old['valid_to'] !== null, 'old fact demoted, valid_to set');
check($new && (int) $new['is_current'] === 1 && (int) $new['supersedes_fact_id'] === $f1, 'new fact supersedes old (traceable chain)');

// --- Deterministic projection ---
$p1 = CtFacts::currentProjection($ORG);
$p2 = CtFacts::currentProjection($ORG);
check($p1 == $p2 && $p1['denominazione']['normalized_value'] === 'Ente Alfa APS', 'projection deterministic');

// --- External-observed (RUNTS) fact: marked, current, distinct source ---
$fe = CtFacts::recordExternalObserved($ORG, 'runts_sezione', array('sezione' => 'APS'), 'APS', 'runts:2026-01-01');
check($fe > 0, 'external RUNTS fact recorded');
$curE = CtFacts::currentValue($ORG, 'runts_sezione');
check($curE && $curE['source_type'] === 'runts_external' && $curE['source_external_reference'] === 'runts:2026-01-01', 'RUNTS fact current + traceable (external, marked)');
check(isset(CtFacts::currentProjection($ORG)['runts_sezione']), 'RUNTS external fact appears in projection');

// cleanup
mysqli_query($db, "DELETE FROM ct_facts WHERE org_id = $ORG");

echo ($failures === 0 ? "FACTS TEST PASS\n" : "FACTS TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
