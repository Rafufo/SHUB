<?php
/*
 * CulturaETS — AI reputation strategy + campaign drafts (REPUTATION_AI_SPEC.md).
 * Generates a 30/90-day plan and campaign drafts via the LOCAL Ollama endpoint only. Everything is
 * created as a DRAFT (never auto-approved/executed); each draft records the source metric references
 * that informed it (traceability) and the model used. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtOllamaClient.php');

class CtReputationCampaign
{
    const STATUSES = array('DRAFT', 'APPROVED', 'ARCHIVED');
    const HORIZONS = array(30, 90);

    const SCHEMA = array(
        'type' => 'object',
        'properties' => array(
            'title' => array('type' => 'string'),
            'horizon_30' => array('type' => 'array', 'items' => array('type' => 'string')),
            'horizon_90' => array('type' => 'array', 'items' => array('type' => 'string')),
        ),
        'required' => array('horizon_30', 'horizon_90'),
    );

    /**
     * Generate a 30/90-day strategy as two campaign DRAFTS from a reputation context.
     *
     * @param  int            $orgId
     * @param  array          $context  metrics_ref (traceability), summary (text for the prompt)
     * @param  CtOllamaClient  $ollama
     * @return array{ok:bool,error:?string,drafts:array,model:?string}
     */
    public static function generateStrategy($orgId, array $context, CtOllamaClient $ollama)
    {
        $orgId = (int) $orgId;
        if (!self::isLocalEndpoint($ollama->url())) {
            return array('ok' => false, 'error' => 'non_local_endpoint', 'drafts' => array(), 'model' => null);
        }
        $summary = isset($context['summary']) ? (string) $context['summary'] : '';
        $prompt = "Sei un consulente reputazione. Sulla base dei dati, proponi azioni concrete a 30 e 90 giorni. "
            . "Rispondi SOLO con JSON conforme allo schema.\n\nDATI:\n" . $summary;
        $r = $ollama->structured($prompt, self::SCHEMA);
        if (!$r['ok'] || !is_array($r['data'])) {
            return array('ok' => false, 'error' => $r['ok'] ? 'bad_output' : $r['error'], 'drafts' => array(), 'model' => null);
        }
        $data = $r['data'];
        $title = isset($data['title']) && $data['title'] !== '' ? (string) $data['title'] : 'Piano reputazione';
        $model = (string) $ollama->model('general');
        $metricsRef = isset($context['metrics_ref']) ? $context['metrics_ref'] : null;

        $drafts = array();
        foreach (self::HORIZONS as $h) {
            $key = 'horizon_' . $h;
            $actions = (isset($data[$key]) && is_array($data[$key])) ? array_values(array_filter(array_map('strval', $data[$key]), function ($s) { return trim($s) !== ''; })) : array();
            $body = json_encode(array('actions' => $actions));
            $id = self::insertDraft($orgId, $title . ' (' . $h . 'gg)', $h, $body, $metricsRef, $model);
            $drafts[] = array('id' => $id, 'horizon_days' => $h, 'actions' => $actions);
        }
        return array('ok' => true, 'error' => null, 'drafts' => $drafts, 'model' => $model);
    }

    /**
     * Transition a draft's status (human decision; DRAFT->APPROVED->ARCHIVED).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function setStatus($orgId, $id, $status)
    {
        $status = strtoupper((string) $status);
        if (!in_array($status, self::STATUSES, true)) {
            return array('ok' => false, 'error' => 'invalid_status');
        }
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $allowed = array('DRAFT' => array('APPROVED', 'ARCHIVED'), 'APPROVED' => array('ARCHIVED'), 'ARCHIVED' => array());
        if ($status !== $cur['status'] && !in_array($status, $allowed[$cur['status']], true)) {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE ct_reputation_campaigns SET status=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, title, horizon_days, body, status, metrics_ref, model FROM ct_reputation_campaigns WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return array<int,array>
     */
    public static function drafts($orgId, $status = 'DRAFT')
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $status = mysqli_real_escape_string($db, strtoupper((string) $status));
        $res = mysqli_query($db, "SELECT id, title, horizon_days, status FROM ct_reputation_campaigns WHERE org_id=$orgId AND status='$status' ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    // ---- helpers ------------------------------------------------------

    private static function insertDraft($orgId, $title, $horizon, $body, $metricsRef, $model)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $horizon = (int) $horizon;
        $ref = $metricsRef !== null ? json_encode($metricsRef) : null;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_reputation_campaigns` (`org_id`,`title`,`horizon_days`,`body`,`status`,`metrics_ref`,`model`,`created_at`) VALUES (?,?,?,?, 'DRAFT', ?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'isisss', $orgId, $title, $horizon, $body, $ref, $model);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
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
}
