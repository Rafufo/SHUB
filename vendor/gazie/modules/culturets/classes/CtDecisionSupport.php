<?php
/*
 * CulturaETS — decision support (MCDA) (REPUTATION_AI_SPEC.md).
 * Deterministic multi-criteria scoring: alternatives are scored against weighted criteria
 * (benefit/cost), producing a transparent weighted-sum total and ranking with a per-criterion
 * breakdown and the supplied evidence. A basic sensitivity analysis reports whether the top choice
 * changes when a criterion's weight shifts. An optional AI explanation is generated ONLY from a
 * local Ollama endpoint; without it a deterministic explanation is returned. Pure/no side effects.
 */
require_once(__DIR__ . '/CtDb.php');

class CtDecisionSupport
{
    /**
     * Evaluate alternatives against criteria.
     *
     * @param  array $criteria      [{key,weight,direction(BENEFIT|COST)}]
     * @param  array $alternatives  [{key,name,scores:{crit=>num},evidence:{crit=>text}}]
     * @return array{ok:bool,error:?string,ranking:array,winner:?string}
     */
    public static function evaluate(array $criteria, array $alternatives)
    {
        $normCrit = self::normalizeCriteria($criteria);
        if ($normCrit === false) {
            return array('ok' => false, 'error' => 'invalid_criteria', 'ranking' => array(), 'winner' => null);
        }
        if (empty($alternatives)) {
            return array('ok' => false, 'error' => 'no_alternatives', 'ranking' => array(), 'winner' => null);
        }

        // Max observed per criterion (for normalization).
        $maxByCrit = array();
        foreach ($normCrit as $c) {
            $maxByCrit[$c['key']] = 0.0;
        }
        foreach ($alternatives as $alt) {
            foreach ($normCrit as $c) {
                $v = self::rawScore($alt, $c['key']);
                if ($v === null) {
                    return array('ok' => false, 'error' => 'missing_score', 'ranking' => array(), 'winner' => null);
                }
                if ($v > $maxByCrit[$c['key']]) {
                    $maxByCrit[$c['key']] = $v;
                }
            }
        }
        $totalWeight = 0.0;
        foreach ($normCrit as $c) {
            $totalWeight += $c['weight'];
        }

        $ranking = array();
        foreach ($alternatives as $alt) {
            $total = 0.0;
            $breakdown = array();
            foreach ($normCrit as $c) {
                $raw = self::rawScore($alt, $c['key']);
                $max = $maxByCrit[$c['key']];
                $norm = ($max > 0) ? ($raw / $max) : 0.0;
                if ($c['direction'] === 'COST') {
                    $norm = 1.0 - $norm; // lower cost -> higher desirability
                }
                $weighted = $norm * ($c['weight'] / $totalWeight);
                $total += $weighted;
                $breakdown[] = array(
                    'criterion' => $c['key'],
                    'raw' => round($raw, 4),
                    'normalized' => round($norm, 4),
                    'weighted' => round($weighted, 4),
                    'evidence' => self::evidence($alt, $c['key']),
                );
            }
            $ranking[] = array(
                'key' => (string) $alt['key'],
                'name' => isset($alt['name']) ? (string) $alt['name'] : (string) $alt['key'],
                'total' => round($total, 6),
                'breakdown' => $breakdown,
            );
        }
        usort($ranking, function ($a, $b) {
            if ($a['total'] === $b['total']) {
                return strcmp($a['key'], $b['key']);
            }
            return $b['total'] <=> $a['total'];
        });
        return array('ok' => true, 'error' => null, 'ranking' => $ranking, 'winner' => $ranking[0]['key']);
    }

    /**
     * Basic sensitivity: does the winner change if $criterionKey's weight is multiplied by (1+$delta)?
     *
     * @return array{ok:bool,error:?string,base_winner:?string,new_winner:?string,changed:bool}
     */
    public static function sensitivity(array $criteria, array $alternatives, $criterionKey, $delta)
    {
        $base = self::evaluate($criteria, $alternatives);
        if (!$base['ok']) {
            return array('ok' => false, 'error' => $base['error'], 'base_winner' => null, 'new_winner' => null, 'changed' => false);
        }
        $adjusted = array();
        $found = false;
        foreach ($criteria as $c) {
            $c2 = $c;
            if (isset($c['key']) && (string) $c['key'] === (string) $criterionKey) {
                $c2['weight'] = max(0.0001, (float) $c['weight'] * (1.0 + (float) $delta));
                $found = true;
            }
            $adjusted[] = $c2;
        }
        if (!$found) {
            return array('ok' => false, 'error' => 'unknown_criterion', 'base_winner' => $base['winner'], 'new_winner' => null, 'changed' => false);
        }
        $new = self::evaluate($adjusted, $alternatives);
        return array(
            'ok' => true,
            'error' => null,
            'base_winner' => $base['winner'],
            'new_winner' => $new['winner'],
            'changed' => $base['winner'] !== $new['winner'],
        );
    }

    /**
     * Explanation of a result. If a LOCAL Ollama client is supplied, generate a narrative; otherwise
     * return a deterministic explanation built from the breakdown.
     *
     * @param  array       $result   from evaluate()
     * @param  mixed|null  $ollama   CtOllamaClient or null
     * @return array{ok:bool,source:string,text:string}
     */
    public static function explain(array $result, $ollama = null)
    {
        if (empty($result['ok']) || empty($result['ranking'])) {
            return array('ok' => false, 'source' => 'none', 'text' => '');
        }
        $winner = $result['ranking'][0];
        $deterministic = self::deterministicExplanation($winner, $result['ranking']);

        if ($ollama !== null && method_exists($ollama, 'url') && self::isLocalEndpoint($ollama->url())) {
            $prompt = "Spiega in modo sintetico perché l'alternativa scelta prevale, sulla base di questo risultato: " . json_encode($result['ranking']);
            $r = $ollama->generate($prompt);
            if (!empty($r['ok']) && isset($r['response']) && trim((string) $r['response']) !== '') {
                return array('ok' => true, 'source' => 'ollama_local', 'text' => (string) $r['response']);
            }
        }
        return array('ok' => true, 'source' => 'deterministic', 'text' => $deterministic);
    }

    // ---- helpers ------------------------------------------------------

    private static function normalizeCriteria(array $criteria)
    {
        if (empty($criteria)) {
            return false;
        }
        $out = array();
        $seen = array();
        foreach ($criteria as $c) {
            if (!is_array($c) || empty($c['key']) || !isset($c['weight']) || !is_numeric($c['weight']) || (float) $c['weight'] <= 0) {
                return false;
            }
            $key = (string) $c['key'];
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
            $dir = isset($c['direction']) ? strtoupper((string) $c['direction']) : 'BENEFIT';
            if (!in_array($dir, array('BENEFIT', 'COST'), true)) {
                return false;
            }
            $out[] = array('key' => $key, 'weight' => (float) $c['weight'], 'direction' => $dir);
        }
        return $out;
    }

    private static function rawScore(array $alt, $key)
    {
        if (!isset($alt['scores'][$key]) || !is_numeric($alt['scores'][$key])) {
            return null;
        }
        return (float) $alt['scores'][$key];
    }

    private static function evidence(array $alt, $key)
    {
        return (isset($alt['evidence'][$key]) && $alt['evidence'][$key] !== '') ? (string) $alt['evidence'][$key] : null;
    }

    private static function deterministicExplanation(array $winner, array $ranking)
    {
        $txt = "Alternativa scelta: " . $winner['name'] . " (punteggio " . $winner['total'] . "). ";
        $parts = array();
        foreach ($winner['breakdown'] as $b) {
            $parts[] = $b['criterion'] . '=' . $b['weighted'];
        }
        $txt .= "Contributi ponderati: " . implode(', ', $parts) . ". ";
        if (count($ranking) > 1) {
            $txt .= "Seconda: " . $ranking[1]['name'] . " (" . $ranking[1]['total'] . ").";
        }
        return $txt;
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
