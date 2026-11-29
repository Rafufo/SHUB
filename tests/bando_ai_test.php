<?php
/*
 * CulturaETS — local AI bando extraction/eligibility draft test (AI contract fixture).
 * Ollama local, requirements/evidence, confidence, draft not official decision.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtBandoAssist.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

// Fixture transport: emulates the local Ollama /api/generate returning structured JSON.
function ollamaFixture($extraction)
{
    return function ($method, $url, $body, $ct, $timeout) use ($extraction) {
        // record that the call goes to a local endpoint
        global $LAST_URL;
        $LAST_URL = $url;
        return array('response' => json_encode($extraction));
    };
}

$extraction = array(
    'requirements' => array(
        array('code' => 'RUNTS', 'description' => 'Iscrizione al RUNTS', 'evidence_hint' => 'visura RUNTS'),
        array('code' => 'SEDE', 'description' => 'Sede legale in regione'),
        array('description' => 'Bilancio approvato'), // no code -> auto-coded
    ),
    'confidence' => 0.82,
);

$ollama = new CtOllamaClient(array('url' => 'http://localhost:11434'), ollamaFixture($extraction));

// --- Local endpoint enforced ---
$bad = new CtOllamaClient(array('url' => 'https://api.openai.com'), ollamaFixture($extraction));
check(CtBandoAssist::extractRequirements('testo', $bad)['error'] === 'non_local_endpoint', 'non-local endpoint refused (Ollama local only)');

// --- Extraction via local Ollama ---
$ex = CtBandoAssist::extractRequirements('Bando: iscrizione RUNTS, sede in regione, bilancio approvato.', $ollama);
check($ex['ok'] && $ex['source'] === 'ollama_local' && $ex['is_draft'] === true, 'extraction ran locally, flagged as draft');
check(count($ex['requirements']) === 3, 'all requirements extracted');
check($ex['requirements'][0]['code'] === 'RUNTS' && $ex['requirements'][0]['evidence_hint'] === 'visura RUNTS', 'requirement code + evidence hint parsed');
check($ex['requirements'][2]['code'] === 'R3', 'requirement without a code gets an auto code');
check($ex['confidence'] === 0.82, 'confidence carried from the model output');
global $LAST_URL;
check(strpos($LAST_URL, 'localhost:11434') !== false, 'request sent to the local Ollama endpoint');

// --- Missing values not invented (empty extraction) ---
$empty = new CtOllamaClient(array('url' => 'http://localhost:11434'), ollamaFixture(array('requirements' => array())));
$exEmpty = CtBandoAssist::extractRequirements('vuoto', $empty);
check($exEmpty['ok'] && $exEmpty['requirements'] === array() && $exEmpty['confidence'] === null, 'empty extraction -> no invented requirements, null confidence');
check(CtBandoAssist::extractRequirements('', $ollama)['error'] === 'empty_text', 'empty input rejected');

// --- Deterministic eligibility draft (LLM is not the decision-maker) ---
// Provide evidence for two of three requirements -> one unknown -> not decidable
$assess1 = CtBandoAssist::assessEligibility($ex['requirements'], array('RUNTS' => true, 'SEDE' => true));
check($assess1['summary'] === array('met' => 2, 'unmet' => 0, 'unknown' => 1, 'total' => 3), 'eligibility summary counts met/unmet/unknown');
check($assess1['eligible_draft'] === null, 'not decidable while a requirement is unknown');
check($assess1['is_official_decision'] === false && strpos($assess1['disclaimer'], 'non vincolante') !== false, 'result is an explicit non-binding draft, not an official decision');

// All met -> eligible draft true (still non-official)
$assess2 = CtBandoAssist::assessEligibility($ex['requirements'], array('RUNTS' => true, 'SEDE' => true, 'R3' => true));
check($assess2['eligible_draft'] === true && $assess2['is_official_decision'] === false, 'all met -> eligible DRAFT (non-official)');

// A failing requirement -> not eligible draft
$assess3 = CtBandoAssist::assessEligibility($ex['requirements'], array('RUNTS' => true, 'SEDE' => false, 'R3' => true));
check($assess3['eligible_draft'] === false && $assess3['summary']['unmet'] === 1, 'an unmet requirement -> not eligible (draft)');

echo ($failures === 0 ? "BANDO AI TEST PASS\n" : "BANDO AI TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
