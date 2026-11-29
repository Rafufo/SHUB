<?php
/*
 * CulturaETS — local sentiment/topic NLP pipeline (REPUTATION_AI_SPEC.md, AI_OCR_RUNTS.md).
 * Runs ONLY against the local Ollama endpoint (no cloud). Results are cached by text hash (so the
 * same text is never re-sent) and can be processed in batches. The model/version is stored with each
 * result. Output is structured (sentiment enum + score + topics); malformed output is rejected, not
 * invented. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtOllamaClient.php');

class CtReputationNlp
{
    const SENTIMENTS = array('POSITIVE', 'NEUTRAL', 'NEGATIVE');

    const SCHEMA = array(
        'type' => 'object',
        'properties' => array(
            'sentiment' => array('type' => 'string'),
            'score' => array('type' => 'number'),
            'topics' => array('type' => 'array', 'items' => array('type' => 'string')),
        ),
        'required' => array('sentiment'),
    );

    /**
     * Analyze one text (cache-first, local-only).
     *
     * @param  int            $orgId
     * @param  string         $text
     * @param  CtOllamaClient $ollama
     * @return array{ok:bool,error:?string,cached:bool,sentiment:?string,score:?float,topics:array,model:?string}
     */
    public static function analyze($orgId, $text, CtOllamaClient $ollama)
    {
        $orgId = (int) $orgId;
        $text = (string) $text;
        if (trim($text) === '') {
            return self::err('empty_text');
        }
        $hash = hash('sha256', $text);

        $cached = self::getCached($orgId, $hash);
        if ($cached !== null) {
            return array('ok' => true, 'error' => null, 'cached' => true, 'sentiment' => $cached['sentiment'], 'score' => $cached['score'], 'topics' => $cached['topics'], 'model' => $cached['model']);
        }

        if (!self::isLocalEndpoint($ollama->url())) {
            return self::err('non_local_endpoint');
        }

        $prompt = "Analizza il sentiment (POSITIVE/NEUTRAL/NEGATIVE), un punteggio 0..1 e i temi principali della recensione. Rispondi SOLO con JSON conforme allo schema.\n\nRECENSIONE:\n" . $text;
        $r = $ollama->structured($prompt, self::SCHEMA);
        if (!$r['ok'] || !is_array($r['data'])) {
            return self::err($r['ok'] ? 'bad_output' : $r['error']);
        }
        $data = $r['data'];
        $sentiment = isset($data['sentiment']) ? strtoupper((string) $data['sentiment']) : '';
        if (!in_array($sentiment, self::SENTIMENTS, true)) {
            return self::err('bad_sentiment'); // never invent a value
        }
        $score = (isset($data['score']) && is_numeric($data['score'])) ? max(0.0, min(1.0, (float) $data['score'])) : null;
        $topics = array();
        if (isset($data['topics']) && is_array($data['topics'])) {
            foreach ($data['topics'] as $t) {
                if (is_scalar($t) && trim((string) $t) !== '') {
                    $topics[] = (string) $t;
                }
            }
        }
        $model = (string) $ollama->model('extraction');

        $db = CtDb::conn();
        $topicsJson = json_encode($topics);
        // types: org_id(i) text_hash(s) sentiment(s) score(d) topics(s) model(s)
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_reputation_nlp` (`org_id`,`text_hash`,`sentiment`,`sentiment_score`,`topics`,`model`,`created_at`) VALUES (?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE sentiment=VALUES(sentiment), sentiment_score=VALUES(sentiment_score), topics=VALUES(topics), model=VALUES(model)");
        mysqli_stmt_bind_param($stmt, 'issdss', $orgId, $hash, $sentiment, $score, $topicsJson, $model);
        mysqli_stmt_execute($stmt);

        return array('ok' => true, 'error' => null, 'cached' => false, 'sentiment' => $sentiment, 'score' => $score, 'topics' => $topics, 'model' => $model);
    }

    /**
     * Analyze a batch of texts (cache reused per text). Returns per-text results + stats.
     *
     * @param  int            $orgId
     * @param  array<int,string> $texts
     * @param  CtOllamaClient $ollama
     * @return array{results:array,llm_calls:int,cache_hits:int,errors:int}
     */
    public static function analyzeBatch($orgId, array $texts, CtOllamaClient $ollama)
    {
        $results = array();
        $calls = 0;
        $hits = 0;
        $errors = 0;
        foreach ($texts as $text) {
            $r = self::analyze($orgId, $text, $ollama);
            if (!$r['ok']) {
                $errors++;
            } elseif ($r['cached']) {
                $hits++;
            } else {
                $calls++;
            }
            $results[] = $r;
        }
        return array('results' => $results, 'llm_calls' => $calls, 'cache_hits' => $hits, 'errors' => $errors);
    }

    /**
     * @return array|null
     */
    public static function getCached($orgId, $textHash)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $textHash = mysqli_real_escape_string($db, (string) $textHash);
        $res = mysqli_query($db, "SELECT sentiment, sentiment_score, topics, model FROM ct_reputation_nlp WHERE org_id=$orgId AND text_hash='$textHash' LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return null;
        }
        return array(
            'sentiment' => $row['sentiment'],
            'score' => $row['sentiment_score'] !== null ? (float) $row['sentiment_score'] : null,
            'topics' => $row['topics'] ? json_decode($row['topics'], true) : array(),
            'model' => $row['model'],
        );
    }

    private static function isLocalEndpoint($url)
    {
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        if (in_array($host, array('localhost', '127.0.0.1', '::1'), true)) {
            return true;
        }
        if (substr($host, -6) === '.local') {
            return true;
        }
        return (bool) (preg_match('/^10\./', $host) || preg_match('/^192\.168\./', $host) || preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $host));
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'cached' => false, 'sentiment' => null, 'score' => null, 'topics' => array(), 'model' => null);
    }
}
