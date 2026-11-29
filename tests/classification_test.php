<?php
/*
 * CulturaETS — document classification test (deterministic hints + Ollama fallback).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOllamaClient.php');
require($M . '/CtOrganization.php');
require($M . '/CtDocument.php');
require($M . '/CtDocumentClassifier.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

// Ollama stub: if used, returns a structured classification.
function ollamaStub($response)
{
    return new CtOllamaClient(array('url' => 'http://ollama:11434'), function ($m, $u, $b, $c, $t) use ($response) {
        return array('response' => $response);
    });
}
$boom = new CtOllamaClient(array('url' => 'http://ollama:11434'), function ($m, $u, $b, $c, $t) {
    throw new Exception('Ollama must not be called for deterministic hints');
});

// --- Deterministic hints per V1 type ---
$cases = array(
    'STATUTO' => 'Il presente STATUTO dell\'associazione disciplina...',
    'ATTO_COSTITUTIVO' => 'ATTO COSTITUTIVO dell\'associazione, in data odierna...',
    'ATTRIBUZIONE_CF_PIVA' => 'Agenzia delle Entrate - attribuzione del codice fiscale n. ...',
    'RUNTS_PROVVEDIMENTO' => 'Provvedimento di iscrizione al RUNTS ...',
    'VISURA_CAMERALE' => 'Visura ordinaria - Camera di Commercio, Registro delle Imprese',
    'VERBALE' => 'Verbale dell\'assemblea ordinaria dei soci',
    'BILANCIO' => 'Bilancio di esercizio - stato patrimoniale e rendiconto gestionale',
    'AFFILIAZIONE' => 'Certificato di affiliazione e tesseramento',
    'ASSICURAZIONE' => 'Polizza assicurazione per i volontari',
    'CONVENZIONE' => 'Convenzione con il Comune per la gestione',
    'CONTRATTO' => 'Contratto di fornitura servizi',
);
foreach ($cases as $expected => $text) {
    $r = CtDocumentClassifier::classify($text, null, $boom);
    check($r['type'] === $expected && $r['source'] === 'deterministic' && $r['confidence'] >= 0.9, "deterministic: $expected");
}

// --- Filename hint ---
$rf = CtDocumentClassifier::classify('', 'statuto_2024.pdf', $boom);
check($rf['type'] === 'STATUTO', 'filename hint classifies STATUTO');

// --- Every result carries confidence + source ---
check(isset($rf['confidence']) && isset($rf['source']), 'result has confidence + source');

// --- Ollama fallback for ambiguous text ---
$amb = 'documento generico senza parole chiave riconoscibili qui';
$r2 = CtDocumentClassifier::classify($amb, null, ollamaStub('{"type":"VERBALE","confidence":0.72}'));
check($r2['type'] === 'VERBALE' && $r2['source'] === 'ollama' && abs($r2['confidence'] - 0.72) < 0.001, 'Ollama fallback classifies ambiguous text');

// --- Fallback when no Ollama / LLM fails ---
$r3 = CtDocumentClassifier::classify($amb, null, null);
check($r3['type'] === 'ALTRO' && $r3['source'] === 'fallback', 'no LLM -> ALTRO fallback');

// --- Store + user correction; NO profile mutation ---
$db = CtDb::conn();
$CID = 990130;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    foreach (array('ct_document_versions', 'ct_documents', 'ct_org_profile') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = " . (int) $o['id']);
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Class Org', $CID);
$pdf = "%PDF-1.4\n4 0 obj<</Length 10>>\nstream\nBT (statuto) Tj ET\nendstream\nendobj\n%%EOF\n";
$p = tempnam(sys_get_temp_dir(), 'c') . '.pdf';
file_put_contents($p, $pdf);
$up = CtDocument::upload($org, 'doc', $p, 'doc.pdf', 'u');
$cl = CtDocumentClassifier::classify('statuto', 'doc.pdf', $boom);
check(CtDocumentClassifier::store($org, $up['version_id'], $cl), 'classification stored on version');
$vr = mysqli_fetch_assoc(mysqli_query($db, "SELECT doc_type, class_source, class_confidence FROM ct_document_versions WHERE id = " . (int) $up['version_id']));
check($vr['doc_type'] === 'STATUTO' && $vr['class_source'] === 'deterministic', 'stored type + source on version');

$corr = CtDocumentClassifier::correct($org, $up['version_id'], 'CONTRATTO');
check($corr['ok'], 'user correction applied');
$vr2 = mysqli_fetch_assoc(mysqli_query($db, "SELECT doc_type, class_source, class_confidence FROM ct_document_versions WHERE id = " . (int) $up['version_id']));
check($vr2['doc_type'] === 'CONTRATTO' && $vr2['class_source'] === 'user' && (float) $vr2['class_confidence'] === 1.0, 'corrected type/source/confidence');
check(CtDocumentClassifier::correct($org, $up['version_id'], 'NOPE')['error'] === 'invalid_type', 'invalid correction type rejected');

// no DB profile mutation
$prof = (int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_org_profile WHERE org_id = $org"))[0];
check($prof === 0, 'classification did not mutate organization profile');

// cleanup
foreach (array('ct_document_versions', 'ct_documents', 'ct_org_profile') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $org");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");
$sd = realpath(__DIR__ . '/../vendor/gazie/modules/culturets/classes/../../../../..') . '/storage/organization/' . $org;
if (is_dir($sd)) {
    exec('rm -rf ' . escapeshellarg($sd));
}

echo ($failures === 0 ? "CLASSIFICATION TEST PASS\n" : "CLASSIFICATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
