<?php
/*
 * CulturaETS — normalized reputation metric store (REPUTATION_AI_SPEC.md).
 * Stores one value per (source, metric, observed_at) as a normalized time series. Re-ingesting the
 * same data point is idempotent (dedupe by that key — updates the value, no duplicate row).
 * Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtReputationMetric
{
    /**
     * Record (or idempotently update) a metric data point.
     *
     * @param  array $data  metric(required), observed_at(required), value(required), unit, external_ref
     * @return array{ok:bool,error:?string,id:int,duplicate:bool}
     */
    public static function record($orgId, $sourceId, array $data)
    {
        $orgId = (int) $orgId;
        $sourceId = (int) $sourceId;
        if (!self::sourceExists($orgId, $sourceId)) {
            return self::err('source_not_found');
        }
        $metric = isset($data['metric']) ? strtoupper(trim((string) $data['metric'])) : '';
        if ($metric === '') {
            return self::err('missing_metric');
        }
        $observedAt = self::datetime($data, 'observed_at');
        if ($observedAt === false || $observedAt === null) {
            return self::err('invalid_observed_at');
        }
        if (!isset($data['value']) || !is_numeric($data['value'])) {
            return self::err('invalid_value');
        }
        $value = (float) $data['value'];
        $unit = isset($data['unit']) && $data['unit'] !== '' ? (string) $data['unit'] : null;
        $ref = isset($data['external_ref']) && $data['external_ref'] !== '' ? (string) $data['external_ref'] : null;

        $db = CtDb::conn();
        // Dedupe: existing point for this (org,source,metric,observed_at)?
        $existing = mysqli_fetch_row(mysqli_query($db, "SELECT id FROM ct_reputation_metrics WHERE org_id=$orgId AND source_id=$sourceId AND metric='" . mysqli_real_escape_string($db, $metric) . "' AND observed_at='" . mysqli_real_escape_string($db, $observedAt) . "' LIMIT 1"));
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_reputation_metrics` (`org_id`,`source_id`,`metric`,`observed_at`,`value`,`unit`,`external_ref`,`created_at`) VALUES (?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE value=VALUES(value), unit=VALUES(unit), external_ref=VALUES(external_ref)");
        mysqli_stmt_bind_param($stmt, 'iissdss', $orgId, $sourceId, $metric, $observedAt, $value, $unit, $ref);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        if ($existing) {
            return array('ok' => true, 'error' => null, 'id' => (int) $existing[0], 'duplicate' => true);
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db), 'duplicate' => false);
    }

    /**
     * Time series for a metric (chronological).
     *
     * @return array<int,array>
     */
    public static function series($orgId, $sourceId, $metric, $from = null, $to = null)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sourceId = (int) $sourceId;
        $metric = mysqli_real_escape_string($db, strtoupper((string) $metric));
        $where = "org_id=$orgId AND source_id=$sourceId AND metric='$metric'";
        if ($from !== null && $from !== '') {
            $where .= " AND observed_at >= '" . mysqli_real_escape_string($db, (string) $from) . "'";
        }
        if ($to !== null && $to !== '') {
            $where .= " AND observed_at <= '" . mysqli_real_escape_string($db, (string) $to) . "'";
        }
        $res = mysqli_query($db, "SELECT id, observed_at, value, unit FROM ct_reputation_metrics WHERE $where ORDER BY observed_at, id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Latest value for a metric.
     *
     * @return array|null
     */
    public static function latest($orgId, $sourceId, $metric)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sourceId = (int) $sourceId;
        $metric = mysqli_real_escape_string($db, strtoupper((string) $metric));
        $res = mysqli_query($db, "SELECT id, observed_at, value, unit FROM ct_reputation_metrics WHERE org_id=$orgId AND source_id=$sourceId AND metric='$metric' ORDER BY observed_at DESC, id DESC LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return int
     */
    public static function count($orgId, $sourceId, $metric = null)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sourceId = (int) $sourceId;
        $where = "org_id=$orgId AND source_id=$sourceId";
        if ($metric !== null) {
            $where .= " AND metric='" . mysqli_real_escape_string($db, strtoupper((string) $metric)) . "'";
        }
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_reputation_metrics WHERE $where"));
        return $row ? (int) $row[0] : 0;
    }

    private static function sourceExists($orgId, $sourceId)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_reputation_sources WHERE org_id=" . (int) $orgId . " AND id=" . (int) $sourceId . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }

    private static function datetime(array $data, $key)
    {
        if (!isset($data[$key]) || trim((string) $data[$key]) === '') {
            return null;
        }
        $v = trim((string) $data[$key]);
        foreach (array('Y-m-d H:i:s', 'Y-m-d') as $fmt) {
            $d = DateTime::createFromFormat($fmt, $v);
            if ($d && $d->format($fmt) === $v) {
                return $fmt === 'Y-m-d' ? $v . ' 00:00:00' : $v;
            }
        }
        return false;
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0, 'duplicate' => false);
    }
}
