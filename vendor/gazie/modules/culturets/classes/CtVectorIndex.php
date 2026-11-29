<?php
/*
 * CulturaETS — local embeddings / vector index abstraction (REPUTATION_AI_SPEC.md, AI_OCR_RUNTS.md).
 * Embeddings come from the LOCAL Ollama endpoint only. Vectors are tenant-separated and keyed by
 * (source_type, source_id, chunk_id); a source can be reindexed atomically. Similarity search uses
 * cosine similarity within the tenant. No cloud calls.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtOllamaClient.php');

class CtVectorIndex
{
    /**
     * Index (upsert) one chunk's embedding.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function index($orgId, $sourceType, $sourceId, $chunkId, $text, CtOllamaClient $ollama)
    {
        if (!self::isLocalEndpoint($ollama->url())) {
            return self::err('non_local_endpoint');
        }
        $emb = $ollama->embeddings((string) $text);
        if (empty($emb['ok']) || !is_array($emb['embedding']) || count($emb['embedding']) === 0) {
            return self::err('embedding_failed');
        }
        return self::store((int) $orgId, (string) $sourceType, (int) $sourceId, (string) $chunkId, (string) $text, $emb['embedding'], (string) $ollama->model('embedding'));
    }

    /**
     * Reindex a source: replace all its chunks with the provided set (atomic).
     *
     * @param  array $chunks  [chunk_id => text]
     * @return array{ok:bool,error:?string,count:int}
     */
    public static function reindex($orgId, $sourceType, $sourceId, array $chunks, CtOllamaClient $ollama)
    {
        if (!self::isLocalEndpoint($ollama->url())) {
            return array('ok' => false, 'error' => 'non_local_endpoint', 'count' => 0);
        }
        // Embed all first (so a failure doesn't wipe the existing index).
        $embedded = array();
        foreach ($chunks as $chunkId => $text) {
            $emb = $ollama->embeddings((string) $text);
            if (empty($emb['ok']) || !is_array($emb['embedding'])) {
                return array('ok' => false, 'error' => 'embedding_failed', 'count' => 0);
            }
            $embedded[(string) $chunkId] = array('text' => (string) $text, 'vec' => $emb['embedding']);
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sourceId = (int) $sourceId;
        $st = mysqli_real_escape_string($db, (string) $sourceType);
        mysqli_begin_transaction($db);
        try {
            mysqli_query($db, "DELETE FROM ct_vector_index WHERE org_id=$orgId AND source_type='$st' AND source_id=$sourceId");
            $model = (string) $ollama->model('embedding');
            foreach ($embedded as $chunkId => $e) {
                $r = self::store($orgId, (string) $sourceType, $sourceId, $chunkId, $e['text'], $e['vec'], $model);
                if (!$r['ok']) {
                    throw new \RuntimeException('store_failed');
                }
            }
            mysqli_commit($db);
            return array('ok' => true, 'error' => null, 'count' => count($embedded));
        } catch (\Throwable $ex) {
            mysqli_rollback($db);
            return array('ok' => false, 'error' => 'db_failed', 'count' => 0);
        }
    }

    /**
     * Cosine-similarity search within a tenant, given a query vector.
     *
     * @return array<int,array>  top-K [{source_type,source_id,chunk_id,score,text}]
     */
    public static function searchByVector($orgId, array $queryVec, $topK = 5, $sourceType = null)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $where = "org_id = $orgId";
        if ($sourceType !== null) {
            $where .= " AND source_type='" . mysqli_real_escape_string($db, (string) $sourceType) . "'";
        }
        $res = mysqli_query($db, "SELECT source_type, source_id, chunk_id, text, embedding FROM ct_vector_index WHERE $where");
        $scored = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $vec = json_decode($r['embedding'], true);
            if (!is_array($vec)) {
                continue;
            }
            $score = self::cosine($queryVec, $vec);
            $scored[] = array(
                'source_type' => $r['source_type'],
                'source_id' => (int) $r['source_id'],
                'chunk_id' => $r['chunk_id'],
                'text' => $r['text'],
                'score' => round($score, 6),
            );
        }
        usort($scored, function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });
        return array_slice($scored, 0, max(1, (int) $topK));
    }

    /**
     * Search by text (embeds the query locally, then cosine search).
     *
     * @return array{ok:bool,error:?string,results:array}
     */
    public static function searchByText($orgId, $text, CtOllamaClient $ollama, $topK = 5, $sourceType = null)
    {
        if (!self::isLocalEndpoint($ollama->url())) {
            return array('ok' => false, 'error' => 'non_local_endpoint', 'results' => array());
        }
        $emb = $ollama->embeddings((string) $text);
        if (empty($emb['ok']) || !is_array($emb['embedding'])) {
            return array('ok' => false, 'error' => 'embedding_failed', 'results' => array());
        }
        return array('ok' => true, 'error' => null, 'results' => self::searchByVector($orgId, $emb['embedding'], $topK, $sourceType));
    }

    /**
     * @return int
     */
    public static function count($orgId, $sourceType = null)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $where = "org_id=$orgId";
        if ($sourceType !== null) {
            $where .= " AND source_type='" . mysqli_real_escape_string($db, (string) $sourceType) . "'";
        }
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_vector_index WHERE $where"));
        return $row ? (int) $row[0] : 0;
    }

    /**
     * @return bool
     */
    public static function deleteSource($orgId, $sourceType, $sourceId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sourceId = (int) $sourceId;
        $st = mysqli_real_escape_string($db, (string) $sourceType);
        return (bool) mysqli_query($db, "DELETE FROM ct_vector_index WHERE org_id=$orgId AND source_type='$st' AND source_id=$sourceId");
    }

    // ---- helpers ------------------------------------------------------

    private static function store($orgId, $sourceType, $sourceId, $chunkId, $text, array $vec, $model)
    {
        $db = CtDb::conn();
        $json = json_encode(array_map('floatval', $vec));
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_vector_index` (`org_id`,`source_type`,`source_id`,`chunk_id`,`text`,`embedding`,`model`,`created_at`) VALUES (?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE text=VALUES(text), embedding=VALUES(embedding), model=VALUES(model)");
        mysqli_stmt_bind_param($stmt, 'isissss', $orgId, $sourceType, $sourceId, $chunkId, $text, $json, $model);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        $id = (int) mysqli_insert_id($db);
        return array('ok' => true, 'error' => null, 'id' => $id);
    }

    private static function cosine(array $a, array $b)
    {
        $n = min(count($a), count($b));
        if ($n === 0) {
            return 0.0;
        }
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $x = (float) $a[$i];
            $y = (float) $b[$i];
            $dot += $x * $y;
            $na += $x * $x;
            $nb += $y * $y;
        }
        if ($na <= 0 || $nb <= 0) {
            return 0.0;
        }
        return $dot / (sqrt($na) * sqrt($nb));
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
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
