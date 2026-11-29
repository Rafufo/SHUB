<?php
/*
 * CulturaETS — document classifier. Deterministic keyword/filename hints first; when no
 * confident hint matches, an Ollama structured call classifies into the V1 type list.
 * Every result carries a confidence and a source. The user can correct the result.
 * Classification never mutates the organization profile (documents are interpretation,
 * not confirmed facts — see ARCHITECTURE.md §5/§6).
 */
require_once(__DIR__ . '/CtDb.php');

class CtDocumentClassifier
{
    /** V1 supported document types (AI_OCR_RUNTS.md). */
    const TYPES = array(
        'STATUTO', 'ATTO_COSTITUTIVO', 'ATTRIBUZIONE_CF_PIVA', 'RUNTS_PROVVEDIMENTO',
        'VISURA_CAMERALE', 'VERBALE', 'BILANCIO', 'AFFILIAZIONE', 'ASSICURAZIONE',
        'CONVENZIONE', 'CONTRATTO', 'ALTRO',
    );

    /** Ordered deterministic hints (most specific first). */
    private static function hints()
    {
        return array(
            'ATTRIBUZIONE_CF_PIVA' => '/attribuzione[^.]{0,40}(codice fiscale|partita iva)|agenzia delle entrate[^.]{0,60}(codice fiscale|partita iva)/i',
            'RUNTS_PROVVEDIMENTO' => '/\brunts\b|registro unico nazionale del terzo settore/i',
            'VISURA_CAMERALE' => '/\bvisura\b|camera di commercio|registro delle imprese/i',
            'ATTO_COSTITUTIVO' => '/atto costitutivo|costituzione dell/i',
            'STATUTO' => '/\bstatuto\b/i',
            'VERBALE' => '/\bverbale\b|assemblea (ordinaria|straordinaria)/i',
            'BILANCIO' => '/\bbilancio\b|rendiconto gestionale|stato patrimoniale/i',
            'AFFILIAZIONE' => '/affiliazione|tesseramento/i',
            'ASSICURAZIONE' => '/assicurazione|\bpolizza\b/i',
            'CONVENZIONE' => '/\bconvenzione\b/i',
            'CONTRATTO' => '/\bcontratto\b/i',
        );
    }

    /**
     * Classify a document from its extracted text (+ optional filename).
     *
     * @param  string             $text
     * @param  string|null        $filename
     * @param  CtOllamaClient|null $ollama Injected LLM client for the fallback (optional)
     * @return array{type:string,confidence:float,source:string}
     */
    public static function classify($text, $filename = null, $ollama = null)
    {
        // Normalize filename separators (_ - .) to spaces so word boundaries match.
        $fn = str_replace(array('_', '-', '.'), ' ', (string) $filename);
        $hay = strtolower((string) $text . ' ' . $fn);

        foreach (self::hints() as $type => $regex) {
            if (preg_match($regex, $hay)) {
                return array('type' => $type, 'confidence' => 0.9, 'source' => 'deterministic');
            }
        }

        // No deterministic hint -> Ollama structured fallback (if available).
        if ($ollama instanceof CtOllamaClient) {
            $schema = array(
                'type' => 'object',
                'properties' => array(
                    'type' => array('type' => 'string', 'enum' => self::TYPES),
                    'confidence' => array('type' => 'number'),
                ),
                'required' => array('type'),
            );
            $prompt = "Classifica il seguente documento italiano di un ente del terzo settore in UNO dei tipi "
                . implode(', ', self::TYPES) . ". Rispondi solo con JSON {type, confidence}.\n\nTESTO:\n"
                . substr((string) $text, 0, 2000);
            $r = $ollama->structured($prompt, $schema);
            if ($r['ok'] && isset($r['data']['type']) && in_array($r['data']['type'], self::TYPES, true)) {
                $conf = isset($r['data']['confidence']) ? (float) $r['data']['confidence'] : 0.5;
                if ($conf < 0) {
                    $conf = 0.0;
                }
                if ($conf > 1) {
                    $conf = 1.0;
                }
                return array('type' => $r['data']['type'], 'confidence' => $conf, 'source' => 'ollama');
            }
        }

        return array('type' => 'ALTRO', 'confidence' => 0.3, 'source' => 'fallback');
    }

    /**
     * Persist a classification suggestion on a document version (no profile mutation).
     *
     * @param  int    $orgId
     * @param  int    $versionId
     * @param  array  $classification result of classify()
     * @return bool
     */
    public static function store($orgId, $versionId, array $classification)
    {
        return self::write((int) $orgId, (int) $versionId, $classification['type'], $classification['source'], (float) $classification['confidence']);
    }

    /**
     * Apply a user's correction (source = 'user', confidence = 1.0). No profile mutation.
     *
     * @param  int    $orgId
     * @param  int    $versionId
     * @param  string $type
     * @return array{ok:bool,error:?string}
     */
    public static function correct($orgId, $versionId, $type)
    {
        if (!in_array($type, self::TYPES, true)) {
            return array('ok' => false, 'error' => 'invalid_type');
        }
        return array('ok' => self::write((int) $orgId, (int) $versionId, $type, 'user', 1.0), 'error' => null);
    }

    /**
     * @param  int    $orgId
     * @param  int    $versionId
     * @param  string $type
     * @param  string $source
     * @param  float  $confidence
     * @return bool
     */
    private static function write($orgId, $versionId, $type, $source, $confidence)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "UPDATE `ct_document_versions` SET doc_type = ?, class_source = ?, class_confidence = ? WHERE id = ? AND org_id = ?");
        mysqli_stmt_bind_param($stmt, 'ssdii', $type, $source, $confidence, $versionId, $orgId);
        return (bool) mysqli_stmt_execute($stmt);
    }
}
