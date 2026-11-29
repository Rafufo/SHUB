<?php
/*
 * CulturaETS — local AI bando extraction + eligibility DRAFT (CULTURA_SPEC.md, AI_OCR_RUNTS.md).
 * Requirement extraction runs ONLY through the local Ollama client (no cloud). Extraction is an
 * interpretation (carries a confidence, missing values stay null — never invented). Eligibility is
 * assessed DETERMINISTICALLY against evidence the organization provides — the LLM is never the
 * decision-maker — and the result is explicitly a non-binding draft, not an official decision.
 */
require_once(__DIR__ . '/CtOllamaClient.php');

class CtBandoAssist
{
    /** JSON schema for requirement extraction (structured output). */
    const SCHEMA = array(
        'type' => 'object',
        'properties' => array(
            'requirements' => array(
                'type' => 'array',
                'items' => array(
                    'type' => 'object',
                    'properties' => array(
                        'code' => array('type' => 'string'),
                        'description' => array('type' => 'string'),
                        'evidence_hint' => array('type' => 'string'),
                    ),
                    'required' => array('description'),
                ),
            ),
            'confidence' => array('type' => 'number'),
        ),
        'required' => array('requirements'),
    );

    /**
     * Extract bando requirements from text using the local Ollama client.
     *
     * @param  string         $bandoText
     * @param  CtOllamaClient  $ollama
     * @return array{ok:bool,error:?string,requirements:array,confidence:?float,source:string,is_draft:bool}
     */
    public static function extractRequirements($bandoText, CtOllamaClient $ollama)
    {
        // Enforce local-only: refuse if the client is not pointing at a local/private endpoint.
        if (!self::isLocalEndpoint($ollama->url())) {
            return self::extractErr('non_local_endpoint');
        }
        if (trim((string) $bandoText) === '') {
            return self::extractErr('empty_text');
        }
        $prompt = "Estrai i requisiti di ammissibilità dal seguente bando. Rispondi SOLO con JSON conforme allo schema. "
            . "Non inventare requisiti non presenti nel testo.\n\nTESTO BANDO:\n" . $bandoText;
        $r = $ollama->structured($prompt, self::SCHEMA);
        if (!$r['ok'] || !is_array($r['data'])) {
            return self::extractErr($r['ok'] ? 'bad_response' : $r['error']);
        }
        $data = $r['data'];
        $requirements = array();
        if (isset($data['requirements']) && is_array($data['requirements'])) {
            $i = 0;
            foreach ($data['requirements'] as $req) {
                if (!is_array($req) || empty($req['description'])) {
                    continue; // skip malformed / empty (never invent)
                }
                $i++;
                $requirements[] = array(
                    'code' => isset($req['code']) && $req['code'] !== '' ? (string) $req['code'] : ('R' . $i),
                    'description' => (string) $req['description'],
                    'evidence_hint' => isset($req['evidence_hint']) && $req['evidence_hint'] !== '' ? (string) $req['evidence_hint'] : null,
                );
            }
        }
        $confidence = (isset($data['confidence']) && is_numeric($data['confidence'])) ? (float) $data['confidence'] : null;
        return array(
            'ok' => true,
            'error' => null,
            'requirements' => $requirements,
            'confidence' => $confidence,
            'source' => 'ollama_local',
            'is_draft' => true,
        );
    }

    /**
     * Deterministically assess eligibility against provided evidence. NOT an official decision.
     * Evidence: [requirement_code => bool]. Absent evidence => 'unknown' (never assumed).
     *
     * @param  array $requirements  from extractRequirements()
     * @param  array $evidence      code => bool
     * @return array
     */
    public static function assessEligibility(array $requirements, array $evidence)
    {
        $items = array();
        $met = 0;
        $unmet = 0;
        $unknown = 0;
        foreach ($requirements as $req) {
            $code = isset($req['code']) ? (string) $req['code'] : '';
            if (!array_key_exists($code, $evidence)) {
                $status = 'unknown';
                $unknown++;
            } elseif ((bool) $evidence[$code]) {
                $status = 'met';
                $met++;
            } else {
                $status = 'unmet';
                $unmet++;
            }
            $items[] = array('code' => $code, 'description' => isset($req['description']) ? $req['description'] : null, 'status' => $status);
        }
        // Draft outcome: only decidable when nothing is unknown; still non-binding.
        $eligibleDraft = null;
        if ($unknown === 0 && !empty($requirements)) {
            $eligibleDraft = ($unmet === 0);
        }
        return array(
            'items' => $items,
            'summary' => array('met' => $met, 'unmet' => $unmet, 'unknown' => $unknown, 'total' => count($requirements)),
            'eligible_draft' => $eligibleDraft,
            'is_official_decision' => false,
            'disclaimer' => 'Valutazione preliminare non vincolante generata come bozza; non sostituisce la decisione ufficiale dell\'ente erogatore.',
        );
    }

    /**
     * @param  string $url
     * @return bool
     */
    private static function isLocalEndpoint($url)
    {
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        if (in_array($host, array('localhost', '127.0.0.1', '::1'), true)) {
            return true;
        }
        // Private ranges (RFC1918) and *.local are treated as local/private.
        if (substr($host, -6) === '.local') {
            return true;
        }
        if (preg_match('/^10\./', $host) || preg_match('/^192\.168\./', $host) || preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $host)) {
            return true;
        }
        return false;
    }

    private static function extractErr($code)
    {
        return array('ok' => false, 'error' => $code, 'requirements' => array(), 'confidence' => null, 'source' => 'ollama_local', 'is_draft' => true);
    }
}
