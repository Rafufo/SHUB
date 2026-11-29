<?php
/*
 * CulturaETS — explainable reputation score (REPUTATION_AI_SPEC.md).
 * Computes a composite score over a period from named, weighted components (each mapped to a
 * reputation metric). The result is fully explainable: it returns every component's raw value,
 * normalized value, weight and data availability, the confidence (data coverage) and the explicit
 * list of missing components. There is NO opaque magic number — the score is a transparent weighted
 * average of the components that have data, or null when none do.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtReputationMetric.php');

class CtReputationScore
{
    /**
     * @param  int   $orgId
     * @param  array $config  period_from, period_to, components:[{key,source_id,metric,weight,max,direction}]
     * @return array{ok:bool,error:?string,period:array,components:array,score:?float,confidence:float,missing:array}
     */
    public static function compute($orgId, array $config)
    {
        $orgId = (int) $orgId;
        $from = isset($config['period_from']) ? (string) $config['period_from'] : null;
        $to = isset($config['period_to']) ? (string) $config['period_to'] : null;
        if (empty($config['components']) || !is_array($config['components'])) {
            return self::err('missing_components');
        }

        $components = array();
        $missing = array();
        $weightedSum = 0.0;
        $weightWithData = 0.0;
        $withData = 0;
        $total = 0;

        foreach ($config['components'] as $c) {
            if (!is_array($c) || empty($c['key']) || empty($c['metric']) || !isset($c['weight']) || !is_numeric($c['weight']) || (float) $c['weight'] <= 0) {
                return self::err('invalid_component');
            }
            $total++;
            $key = (string) $c['key'];
            $weight = (float) $c['weight'];
            $max = (isset($c['max']) && is_numeric($c['max']) && (float) $c['max'] > 0) ? (float) $c['max'] : 1.0;
            $direction = isset($c['direction']) ? strtoupper((string) $c['direction']) : 'HIGHER_IS_BETTER';
            $sourceId = isset($c['source_id']) ? (int) $c['source_id'] : 0;

            $raw = self::metricAverage($orgId, $sourceId, (string) $c['metric'], $from, $to);
            $hasData = $raw !== null;
            $normalized = null;
            if ($hasData) {
                $normalized = max(0.0, min(1.0, $raw / $max));
                if ($direction === 'LOWER_IS_BETTER') {
                    $normalized = 1.0 - $normalized;
                }
                $weightedSum += $normalized * $weight;
                $weightWithData += $weight;
                $withData++;
            } else {
                $missing[] = $key;
            }

            $components[] = array(
                'key' => $key,
                'metric' => strtoupper((string) $c['metric']),
                'weight' => $weight,
                'raw_value' => $hasData ? round($raw, 4) : null,
                'normalized' => $normalized !== null ? round($normalized, 4) : null,
                'has_data' => $hasData,
            );
        }

        $score = ($weightWithData > 0) ? round($weightedSum / $weightWithData, 4) : null;
        $confidence = $total > 0 ? round($withData / $total, 4) : 0.0;

        return array(
            'ok' => true,
            'error' => null,
            'period' => array('from' => $from, 'to' => $to),
            'components' => $components,
            'score' => $score,
            'confidence' => $confidence,
            'missing' => $missing,
        );
    }

    /**
     * Average of a metric's values in the period, or null if no data points.
     *
     * @return float|null
     */
    public static function metricAverage($orgId, $sourceId, $metric, $from = null, $to = null)
    {
        $series = CtReputationMetric::series($orgId, $sourceId, $metric, $from, $to);
        if (empty($series)) {
            return null;
        }
        $sum = 0.0;
        foreach ($series as $p) {
            $sum += (float) $p['value'];
        }
        return $sum / count($series);
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'period' => array(), 'components' => array(), 'score' => null, 'confidence' => 0.0, 'missing' => array());
    }
}
