<?php
/*
 * CulturaETS — organization Knowledge RAG (REPUTATION_AI_SPEC.md).
 * Retrieval-augmented answering, grounded on the tenant's own vector index (CtVectorIndex) and
 * answered by the LOCAL Ollama endpoint only. Every answer carries its source references. When no
 * sufficiently relevant source is found, it returns an explicit "insufficient evidence" response
 * instead of hallucinating. Tenant-safe.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtVectorIndex.php');
require_once(__DIR__ . '/CtOllamaClient.php');

class CtKnowledgeRag
{
    const MIN_SCORE = 0.2;
    const TOP_K = 4;
    const INSUFFICIENT_MSG = 'Evidenza insufficiente: nessuna fonte pertinente trovata nella base di conoscenza dell\'organizzazione.';

    /**
     * Answer a question grounded on the org's knowledge base.
     *
     * @param  int            $orgId
     * @param  string         $question
     * @param  CtOllamaClient  $ollama
     * @param  array          $opts  min_score, top_k, source_type
     * @return array{ok:bool,error:?string,answer:?string,sources:array,grounded:bool,insufficient:bool}
     */
    public static function answer($orgId, $question, CtOllamaClient $ollama, array $opts = array())
    {
        $orgId = (int) $orgId;
        if (trim((string) $question) === '') {
            return self::err('empty_question');
        }
        $topK = isset($opts['top_k']) ? (int) $opts['top_k'] : self::TOP_K;
        $minScore = isset($opts['min_score']) ? (float) $opts['min_score'] : self::MIN_SCORE;
        $sourceType = isset($opts['source_type']) ? (string) $opts['source_type'] : null;

        $retr = CtVectorIndex::searchByText($orgId, (string) $question, $ollama, $topK, $sourceType);
        if (!$retr['ok']) {
            return self::err($retr['error']); // includes non_local_endpoint / embedding_failed
        }
        // Keep only sufficiently relevant chunks (tenant-safe: results already org-scoped).
        $relevant = array();
        foreach ($retr['results'] as $r) {
            if ($r['score'] >= $minScore) {
                $relevant[] = $r;
            }
        }
        if (empty($relevant)) {
            // No-source behavior: explicit insufficient evidence, no hallucination.
            return array('ok' => true, 'error' => null, 'answer' => self::INSUFFICIENT_MSG, 'sources' => array(), 'grounded' => false, 'insufficient' => true);
        }

        $context = '';
        $sources = array();
        foreach ($relevant as $i => $r) {
            $tag = '[' . ($i + 1) . ']';
            $context .= $tag . ' ' . $r['text'] . "\n";
            $sources[] = array('ref' => $i + 1, 'source_type' => $r['source_type'], 'source_id' => $r['source_id'], 'chunk_id' => $r['chunk_id'], 'score' => $r['score']);
        }
        $prompt = "Rispondi alla domanda USANDO SOLO il contesto seguente. Se il contesto non è sufficiente, dichiara che l'evidenza è insufficiente. Cita le fonti tra parentesi quadre.\n\nCONTESTO:\n" . $context . "\nDOMANDA: " . $question;
        $gen = $ollama->generate($prompt);
        if (empty($gen['ok']) || !isset($gen['response'])) {
            return self::err('generation_failed');
        }
        return array('ok' => true, 'error' => null, 'answer' => (string) $gen['response'], 'sources' => $sources, 'grounded' => true, 'insufficient' => false);
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'answer' => null, 'sources' => array(), 'grounded' => false, 'insufficient' => false);
    }
}
