<?php
/*
 * CulturaETS — extraction review. Builds a field-by-field review model (current fact vs
 * machine-extracted value, with source/page/confidence) and applies accept/reject/edit
 * decisions, which confirm/supersede facts. Confirmations are audited (incl. batch).
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtFacts.php');
require_once(__DIR__ . '/CtAudit.php');
require_once(__DIR__ . '/CtTimeline.php');

class CtExtractionReview
{
    /**
     * Build the review model for a document version's latest extraction.
     *
     * @param  int $orgId
     * @param  int $versionId
     * @return array{doc_type:?string,version_id:int,fields:array<int,array>}
     */
    public static function build($orgId, $versionId)
    {
        $orgId = (int) $orgId;
        $versionId = (int) $versionId;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT doc_type, schema_version, data, model FROM `ct_document_extractions` WHERE org_id = ? AND version_id = ? ORDER BY id DESC LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $versionId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $extr = $res ? mysqli_fetch_assoc($res) : null;
        if (!$extr) {
            return array('doc_type' => null, 'version_id' => $versionId, 'fields' => array());
        }

        // Confidence proxy: the version's classification confidence.
        $confRow = mysqli_fetch_assoc(mysqli_query($db, "SELECT class_confidence FROM ct_document_versions WHERE id = " . $versionId));
        $conf = $confRow && $confRow['class_confidence'] !== null ? (float) $confRow['class_confidence'] : null;

        $data = $extr['data'] ? json_decode($extr['data'], true) : array();
        $fields = array();
        foreach ((array) $data as $field => $extracted) {
            $current = CtFacts::currentValue($orgId, $field);
            $fields[] = array(
                'field' => $field,
                'extracted_value' => $extracted,
                'current_value' => $current ? $current['normalized_value'] : null,
                'confidence' => $conf,
                'source' => array('version_id' => $versionId, 'doc_type' => $extr['doc_type'], 'page' => 1),
            );
        }
        return array('doc_type' => $extr['doc_type'], 'version_id' => $versionId, 'fields' => $fields);
    }

    /**
     * Accept an extracted field as a confirmed fact.
     *
     * @return bool
     */
    public static function accept($orgId, $versionId, $field, $userName)
    {
        $value = self::extractedValue($orgId, $versionId, $field);
        if ($value === null) {
            return false;
        }
        return self::confirmValue($orgId, $versionId, $field, $value, 'extraction', $userName, 'accept');
    }

    /**
     * Reject a field (no fact change); audited.
     *
     * @return bool
     */
    public static function reject($orgId, $versionId, $field, $userName)
    {
        CtAudit::log($orgId, $userName, 'fact.reject', 'extraction_field', $versionId . ':' . $field, null, null, 'review');
        return true;
    }

    /**
     * Edit a field to a user-provided value and confirm it.
     *
     * @return bool
     */
    public static function edit($orgId, $versionId, $field, $newValue, $userName)
    {
        return self::confirmValue($orgId, $versionId, $field, $newValue, 'user_edit', $userName, 'edit');
    }

    /**
     * Apply a batch of decisions ([field => ['action'=>accept|reject|edit,'value'=>?]]) atomically-ish.
     * The whole batch is audited (plus per-field audit entries).
     *
     * @param  int    $orgId
     * @param  int    $versionId
     * @param  array  $decisions
     * @param  string $userName
     * @return array{applied:int,accepted:int,rejected:int,edited:int}
     */
    public static function batchConfirm($orgId, $versionId, array $decisions, $userName)
    {
        $summary = array('applied' => 0, 'accepted' => 0, 'rejected' => 0, 'edited' => 0);
        foreach ($decisions as $field => $d) {
            $action = isset($d['action']) ? $d['action'] : 'accept';
            $done = false;
            if ($action === 'accept') {
                $done = self::accept($orgId, $versionId, $field, $userName);
                $summary['accepted'] += $done ? 1 : 0;
            } elseif ($action === 'edit') {
                $done = self::edit($orgId, $versionId, $field, isset($d['value']) ? $d['value'] : null, $userName);
                $summary['edited'] += $done ? 1 : 0;
            } elseif ($action === 'reject') {
                $done = self::reject($orgId, $versionId, $field, $userName);
                $summary['rejected'] += $done ? 1 : 0;
            }
            $summary['applied'] += $done ? 1 : 0;
        }
        CtAudit::log($orgId, $userName, 'review.batch_confirm', 'document_version', $versionId, null, $summary, 'review');
        return $summary;
    }

    /**
     * @return mixed|null extracted value for a field
     */
    private static function extractedValue($orgId, $versionId, $field)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT data FROM `ct_document_extractions` WHERE org_id = ? AND version_id = ? ORDER BY id DESC LIMIT 1");
        $orgId = (int) $orgId;
        $versionId = (int) $versionId;
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $versionId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return null;
        }
        $data = json_decode($row['data'], true);
        return (is_array($data) && array_key_exists($field, $data)) ? $data[$field] : null;
    }

    /**
     * Create + confirm a fact for a field, with audit.
     *
     * @return bool
     */
    private static function confirmValue($orgId, $versionId, $field, $value, $sourceType, $userName, $action)
    {
        $normalized = is_scalar($value) ? (string) $value : json_encode($value);
        $before = CtFacts::currentValue($orgId, $field);
        $factId = CtFacts::recordExtracted($orgId, $field, $value, $normalized, $sourceType, $versionId, null);
        if ($factId <= 0) {
            return false;
        }
        if (!CtFacts::confirm($factId, $userName)) {
            return false;
        }
        $beforeVal = $before ? $before['normalized_value'] : null;
        CtAudit::log($orgId, $userName, 'fact.' . $action, 'fact', $field, $beforeVal, $normalized, 'review');
        // Confirmed change -> timeline event (no event when the value is unchanged).
        if ((string) $beforeVal !== (string) $normalized) {
            CtTimeline::recordFactChange($orgId, $field, $beforeVal, $normalized, 'review', $versionId, $userName);
        }
        return true;
    }
}
