<?php
/*
 * CulturaETS — structured extraction / schema validation test.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOllamaClient.php');
require($M . '/CtExtraction.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}
function ollamaReturning($json)
{
    return new CtOllamaClient(array('url' => 'http://ollama:11434'), function ($m, $u, $b, $c, $t) use ($json) {
        return array('response' => $json);
    });
}

// --- Schemas are versioned ---
$s = CtExtractionSchema::forType('ATTRIBUZIONE_CF_PIVA');
check($s !== null && $s['version'] === 1 && isset($s['schema']['properties']['codice_fiscale']), 'schema versioned + defined');
check(CtExtractionSchema::forType('ALTRO') === null, 'no schema for ALTRO');

// --- Ollama structured output used; valid extraction ---
$r = CtExtraction::extract('ATTRIBUZIONE_CF_PIVA', 'Agenzia Entrate CF 01234567897', ollamaReturning('{"codice_fiscale":"01234567897","partita_iva":"01234567897","data":"2023-01-10"}'));
check($r['ok'] && $r['data']['codice_fiscale'] === '01234567897' && $r['schema_version'] === 1, 'valid structured extraction');

// --- Missing values remain null, not invented ---
$r2 = CtExtraction::extract('ATTRIBUZIONE_CF_PIVA', '...', ollamaReturning('{"codice_fiscale":"01234567897","partita_iva":null}'));
check($r2['ok'] && $r2['data']['partita_iva'] === null && $r2['data']['data'] === null, 'missing values stay null (not invented)');

// --- Invalid output rejected: wrong type ---
$r3 = CtExtraction::extract('BILANCIO', '...', ollamaReturning('{"esercizio":"non-un-numero"}'));
check($r3['ok'] === false && $r3['error'] === 'invalid_output', 'wrong type rejected');

// --- Invalid output rejected: enum violation ---
$r4 = CtExtraction::extract('VERBALE', '...', ollamaReturning('{"tipo_assemblea":"plenaria","data":"2025-01-01"}'));
check($r4['ok'] === false && $r4['error'] === 'invalid_output', 'enum violation rejected');
$r5 = CtExtraction::extract('VERBALE', '...', ollamaReturning('{"tipo_assemblea":"ordinaria","data":"2025-01-01","oggetto":"approvazione bilancio"}'));
check($r5['ok'] && $r5['data']['tipo_assemblea'] === 'ordinaria', 'valid enum accepted');

// --- Required key entirely absent -> malformed ---
$r6 = CtExtraction::extract('ATTRIBUZIONE_CF_PIVA', '...', ollamaReturning('{"partita_iva":"01234567897"}'));
check($r6['ok'] === false && $r6['error'] === 'invalid_output', 'required key absent rejected');

// --- Non-JSON / non-object output rejected ---
$r7 = CtExtraction::extract('STATUTO', '...', ollamaReturning('not json at all'));
check($r7['ok'] === false, 'non-JSON output rejected');

// --- Numbers valid ---
$r8 = CtExtraction::extract('BILANCIO', '...', ollamaReturning('{"esercizio":2025,"totale_proventi":23500.5,"totale_oneri":21200}'));
check($r8['ok'] && $r8['data']['esercizio'] === 2025 && $r8['data']['totale_proventi'] === 23500.5, 'numeric fields validated');

// --- Persistence ---
$db = CtDb::conn();
$ORG = 990140;
$VER = 555001;
mysqli_query($db, "DELETE FROM ct_document_extractions WHERE org_id = $ORG");
$rs = CtExtraction::extractAndStore($ORG, $VER, 'BILANCIO', '...', ollamaReturning('{"esercizio":2025,"totale_proventi":100,"totale_oneri":50}'));
$row = mysqli_fetch_assoc(mysqli_query($db, "SELECT doc_type, schema_version, data FROM ct_document_extractions WHERE org_id = $ORG AND version_id = $VER"));
check($rs['ok'] && $row && $row['doc_type'] === 'BILANCIO' && (int) $row['schema_version'] === 1, 'extraction persisted with schema version');
check(json_decode($row['data'], true)['esercizio'] === 2025, 'stored data matches');
mysqli_query($db, "DELETE FROM ct_document_extractions WHERE org_id = $ORG");

echo ($failures === 0 ? "EXTRACTION TEST PASS\n" : "EXTRACTION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
