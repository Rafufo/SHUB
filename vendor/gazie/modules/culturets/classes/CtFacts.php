<?php
/*
 * CulturaETS — organization facts (ARCHITECTURE.md §5/§6).
 * Distinguishes machine EXTRACTION (interpretation, not current) from CONFIRMED facts.
 * The current profile projection is deterministic and uses only current facts (confirmed,
 * or RUNTS external-observed marked distinctly). History is preserved: superseding a fact
 * keeps the old row (is_current=0, valid_to set, supersedes chain). Every fact is traceable
 * to its source (type, document version, external reference, confirmer).
 */
require_once(__DIR__ . '/CtDb.php');

class CtFacts
{
    /**
     * Record a machine-extracted fact (NOT current until confirmed).
     *
     * @param  int         $orgId
     * @param  string      $factKey
     * @param  mixed       $value            Structured value (json-encoded)
     * @param  string|null $normalized       Normalized scalar (for querying/projection)
     * @param  string      $sourceType       e.g. 'extraction'
     * @param  int|null    $sourceVersionId  Document version id
     * @param  float|null  $confidence
     * @return int fact id
     */
    public static function recordExtracted($orgId, $factKey, $value, $normalized, $sourceType, $sourceVersionId = null, $confidence = null)
    {
        return self::insert((int) $orgId, $factKey, $value, $normalized, $sourceType, $sourceVersionId, null, $confidence, 0, null, null, null);
    }

    /**
     * Record an external-observed fact (e.g. RUNTS), marked and set current.
     *
     * @param  int         $orgId
     * @param  string      $factKey
     * @param  mixed       $value
     * @param  string|null $normalized
     * @param  string      $externalRef
     * @return int
     */
    public static function recordExternalObserved($orgId, $factKey, $value, $normalized, $externalRef)
    {
        $db = CtDb::conn();
        mysqli_begin_transaction($db);
        try {
            $prev = self::currentId((int) $orgId, $factKey);
            self::demoteCurrent((int) $orgId, $factKey);
            $id = self::insert((int) $orgId, $factKey, $value, $normalized, 'runts_external', null, $externalRef, null, 1, null, null, $prev, true);
            mysqli_commit($db);
            return $id;
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return 0;
        }
    }

    /**
     * Confirm an extracted fact: it becomes current and supersedes the previous current fact.
     *
     * @param  int    $factId
     * @param  string $confirmedBy
     * @return bool
     */
    public static function confirm($factId, $confirmedBy)
    {
        $db = CtDb::conn();
        $factId = (int) $factId;
        $f = self::find($factId);
        if (!$f) {
            return false;
        }
        mysqli_begin_transaction($db);
        try {
            $prev = self::currentId((int) $f['org_id'], $f['fact_key']);
            self::demoteCurrent((int) $f['org_id'], $f['fact_key']);
            $stmt = mysqli_prepare($db, "UPDATE `ct_facts` SET confirmed_at = NOW(), confirmed_by = ?, valid_from = NOW(), is_current = 1, supersedes_fact_id = ? WHERE id = ?");
            $prevVal = $prev > 0 ? $prev : null;
            mysqli_stmt_bind_param($stmt, 'sii', $confirmedBy, $prevVal, $factId);
            mysqli_stmt_execute($stmt);
            mysqli_commit($db);
            return true;
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return false;
        }
    }

    /**
     * Current value for a fact key (deterministic), or null.
     *
     * @param  int    $orgId
     * @param  string $factKey
     * @return array|null
     */
    public static function currentValue($orgId, $factKey)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, fact_key, value_json, normalized_value, source_type, source_document_version_id, source_external_reference, confidence, confirmed_by FROM `ct_facts` WHERE org_id = ? AND fact_key = ? AND is_current = 1 LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'is', $orgId, $factKey);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Current profile projection: fact_key => current fact (deterministic).
     *
     * @param  int $orgId
     * @return array<string,array>
     */
    public static function currentProjection($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT fact_key, normalized_value, value_json, source_type, source_document_version_id, source_external_reference, confirmed_by, confidence FROM `ct_facts` WHERE org_id = ? AND is_current = 1 ORDER BY fact_key");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[$r['fact_key']] = $r;
        }
        return $out;
    }

    /**
     * Full history for a fact key (append-only), newest first.
     *
     * @param  int    $orgId
     * @param  string $factKey
     * @return array<int,array>
     */
    public static function history($orgId, $factKey)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, normalized_value, source_type, is_current, confirmed_at, confirmed_by, supersedes_fact_id, valid_from, valid_to FROM `ct_facts` WHERE org_id = ? AND fact_key = ? ORDER BY id DESC");
        mysqli_stmt_bind_param($stmt, 'is', $orgId, $factKey);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @param  int $factId
     * @return array|null
     */
    public static function find($factId)
    {
        $db = CtDb::conn();
        $factId = (int) $factId;
        $stmt = mysqli_prepare($db, "SELECT id, org_id, fact_key, is_current, confirmed_at FROM `ct_facts` WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $factId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return int current fact id for (org,key), or 0
     */
    private static function currentId($orgId, $factKey)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT id FROM `ct_facts` WHERE org_id = ? AND fact_key = ? AND is_current = 1 LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'is', $orgId, $factKey);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }

    /**
     * Demote the current fact for a key (keeps the row; sets valid_to).
     *
     * @return void
     */
    private static function demoteCurrent($orgId, $factKey)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "UPDATE `ct_facts` SET is_current = 0, valid_to = NOW() WHERE org_id = ? AND fact_key = ? AND is_current = 1");
        mysqli_stmt_bind_param($stmt, 'is', $orgId, $factKey);
        mysqli_stmt_execute($stmt);
    }

    /**
     * Low-level insert.
     *
     * @return int fact id
     */
    private static function insert($orgId, $factKey, $value, $normalized, $sourceType, $sourceVersionId, $externalRef, $confidence, $isCurrent, $confirmedAt, $confirmedBy, $supersedes, $setValidFrom = false)
    {
        $db = CtDb::conn();
        $valueJson = is_string($value) ? $value : json_encode($value);
        $validFrom = $setValidFrom ? date('Y-m-d H:i:s') : null;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_facts`
            (`org_id`,`fact_key`,`value_json`,`normalized_value`,`source_type`,`source_document_version_id`,`source_external_reference`,`valid_from`,`observed_at`,`confidence`,`is_current`,`supersedes_fact_id`,`created_at`)
            VALUES (?,?,?,?,?,?,?,?,NOW(),?,?,?,NOW())");
        $svid = $sourceVersionId !== null ? (int) $sourceVersionId : null;
        $sup = $supersedes !== null && $supersedes > 0 ? (int) $supersedes : null;
        mysqli_stmt_bind_param($stmt, 'issssissdii', $orgId, $factKey, $valueJson, $normalized, $sourceType, $svid, $externalRef, $validFrom, $confidence, $isCurrent, $sup);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
    }
}
