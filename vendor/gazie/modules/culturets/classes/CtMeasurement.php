<?php
/*
 * CulturaETS — immutable indicator measurements (PROJECT_IMPACT.md).
 * "Mai sovrascrivere una misura: nuova misura = nuova riga." Measurements are APPEND-ONLY:
 * there is deliberately no update/overwrite method. Each row records value + evidence, source,
 * sample size, collection method and confidence. Tenant + indicator scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtIndicator.php');

class CtMeasurement
{
    /** Allowed confidence labels. */
    const CONFIDENCE = array('HIGH', 'MEDIUM', 'LOW');

    /**
     * Record a new measurement (append-only). Returns [ok,error,id].
     *
     * @param  int   $orgId
     * @param  int   $indicatorId
     * @param  array $data  measured_at(required), value(required), activity_id, sample_size,
     *                      source, evidence_document_version_id, collection_method, confidence, notes
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function record($orgId, $indicatorId, array $data)
    {
        $orgId = (int) $orgId;
        $indicatorId = (int) $indicatorId;
        if (!CtIndicator::find($orgId, $indicatorId)) {
            return self::err('indicator_not_found'); // tenant + indicator relationship
        }
        if (!isset($data['value']) || $data['value'] === '' || !is_numeric($data['value'])) {
            return self::err('invalid_value');
        }
        $measuredAt = self::date($data, 'measured_at');
        if ($measuredAt === false || $measuredAt === null) {
            return self::err('invalid_measured_at');
        }
        $confidence = null;
        if (isset($data['confidence']) && $data['confidence'] !== '') {
            $confidence = strtoupper((string) $data['confidence']);
            if (!in_array($confidence, self::CONFIDENCE, true)) {
                return self::err('invalid_confidence');
            }
        }
        $sample = null;
        if (isset($data['sample_size']) && $data['sample_size'] !== '') {
            if (!is_numeric($data['sample_size']) || (int) $data['sample_size'] < 0) {
                return self::err('invalid_sample_size');
            }
            $sample = (int) $data['sample_size'];
        }

        $value = (float) $data['value'];
        $activity = isset($data['activity_id']) && $data['activity_id'] !== '' ? (int) $data['activity_id'] : null;
        $evidence = isset($data['evidence_document_version_id']) && $data['evidence_document_version_id'] !== '' ? (int) $data['evidence_document_version_id'] : null;
        $source = isset($data['source']) && $data['source'] !== '' ? (string) $data['source'] : null;
        $collection = isset($data['collection_method']) && $data['collection_method'] !== '' ? (string) $data['collection_method'] : null;
        $notes = isset($data['notes']) && $data['notes'] !== '' ? (string) $data['notes'] : null;

        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_measurements` (`org_id`,`indicator_id`,`activity_id`,`measured_at`,`value`,`sample_size`,`source`,`evidence_document_version_id`,`collection_method`,`confidence`,`notes`,`created_at`) VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiisdisisss', $orgId, $indicatorId, $activity, $measuredAt, $value, $sample, $source, $evidence, $collection, $confidence, $notes);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * All measurements for an indicator (tenant-scoped), chronological (oldest first).
     *
     * @return array<int,array>
     */
    public static function listForIndicator($orgId, $indicatorId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $indicatorId = (int) $indicatorId;
        $stmt = mysqli_prepare($db, "SELECT id, indicator_id, activity_id, measured_at, value, sample_size, source, evidence_document_version_id, collection_method, confidence, notes FROM `ct_measurements` WHERE org_id = ? AND indicator_id = ? ORDER BY measured_at, id");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $indicatorId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * The latest measurement for an indicator (by measured_at, then id), or null.
     *
     * @return array|null
     */
    public static function latest($orgId, $indicatorId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $indicatorId = (int) $indicatorId;
        $stmt = mysqli_prepare($db, "SELECT id, indicator_id, measured_at, value, confidence FROM `ct_measurements` WHERE org_id = ? AND indicator_id = ? ORDER BY measured_at DESC, id DESC LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $indicatorId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return int
     */
    public static function count($orgId, $indicatorId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $indicatorId = (int) $indicatorId;
        $res = mysqli_query($db, "SELECT COUNT(*) FROM ct_measurements WHERE org_id = $orgId AND indicator_id = $indicatorId");
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }

    /**
     * @return string|null|false
     */
    private static function date(array $data, $key)
    {
        if (!isset($data[$key]) || trim((string) $data[$key]) === '') {
            return null;
        }
        $v = trim((string) $data[$key]);
        $d = DateTime::createFromFormat('Y-m-d', $v);
        return ($d && $d->format('Y-m-d') === $v) ? $v : false;
    }

    /**
     * @param  string $code
     * @return array
     */
    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
