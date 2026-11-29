<?php
/*
 * CulturaETS — evaluation report export (PROJECT_IMPACT.md).
 * Assembles a structured evaluation report with the required sections (summary, objectives,
 * indicators with baseline/target/result, audience, economy, evidence, limitations & confidence,
 * methodology) and a Markdown export. The narrative is strictly observational: it reports measured
 * results and observed variations and never uses unsupported causal language (no "ha causato",
 * "grazie al progetto", "dimostra che", ...). Confidence and limitations are computed from data
 * completeness/quality — nothing is invented.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtProject.php');
require_once(__DIR__ . '/CtObjective.php');
require_once(__DIR__ . '/CtIndicator.php');
require_once(__DIR__ . '/CtMeasurement.php');
require_once(__DIR__ . '/CtProjectDashboard.php');
require_once(__DIR__ . '/CtFormula.php');

class CtEvaluationReport
{
    /** Required report sections (order preserved in the export). */
    const SECTIONS = array(
        'Sintesi del progetto',
        'Obiettivi',
        'Indicatori: baseline, target e risultato',
        'Partecipazione e pubblico',
        'Economia',
        'Evidenze',
        'Limitazioni e livello di confidenza',
        'Nota metodologica',
    );

    /** Causal phrases that must never appear in an observational evaluation report. */
    const CAUSAL_TERMS = array(
        'ha causato', 'ha determinato', 'grazie al progetto', 'grazie all', 'per merito del progetto',
        'dimostra che', 'prova che', 'dovuto al progetto', 'ha prodotto un aumento', 'a causa del progetto',
    );

    /**
     * Build the structured report for a project, or null if not in tenant.
     *
     * @param  int $orgId
     * @param  int $projectId
     * @return array|null
     */
    public static function build($orgId, $projectId)
    {
        $orgId = (int) $orgId;
        $projectId = (int) $projectId;
        $dash = CtProjectDashboard::build($orgId, $projectId);
        if ($dash === null) {
            return null;
        }
        $project = CtProject::find($orgId, $projectId);

        // Indicators: baseline / target / result (latest) / progress / confidence.
        $indicators = array();
        $measuredCount = 0;
        $totalInd = 0;
        foreach (CtIndicator::listForProject($orgId, $projectId) as $indRow) {
            $ind = CtIndicator::find($orgId, (int) $indRow['id']);
            $latest = CtMeasurement::latest($orgId, (int) $ind['id']);
            $totalInd++;
            $result = $latest !== null ? (float) $latest['value'] : null;
            if ($latest !== null) {
                $measuredCount++;
            }
            $target = $ind['direction'] === 'TARGET_RANGE'
                ? array('min' => self::f($ind['target_min']), 'max' => self::f($ind['target_max']))
                : self::f($ind['target_value']);
            $progress = null;
            if ($result !== null && $ind['direction'] !== 'TARGET_RANGE') {
                $baseline = $ind['baseline_value'] !== null ? (float) $ind['baseline_value'] : 0.0;
                $progress = CtFormula::targetProgress($result, $baseline, (float) $ind['target_value'], $ind['direction'])['value'];
            }
            $indicators[] = array(
                'name' => $ind['name'],
                'level' => $ind['type'],
                'unit' => $ind['unit'],
                'baseline' => self::f($ind['baseline_value']),
                'target' => $target,
                'result' => $result,
                'progress' => $progress,
                'confidence' => $latest !== null && isset($latest['confidence']) ? $latest['confidence'] : null,
                'has_data' => $latest !== null,
            );
        }

        // Deterministic overall confidence from coverage + evidence.
        $coverage = $totalInd > 0 ? $measuredCount / $totalInd : 0.0;
        $evCoverage = $dash['evidence']['coverage'];
        $confidence = self::confidenceLabel($coverage, $evCoverage, $totalInd);

        // Limitations from real gaps.
        $limitations = array();
        if ($totalInd === 0) {
            $limitations[] = 'Nessun indicatore definito per il progetto.';
        }
        if ($totalInd > 0 && $measuredCount < $totalInd) {
            $limitations[] = ($totalInd - $measuredCount) . ' indicatori senza misurazioni: risultati parziali.';
        }
        if ($evCoverage !== null && $evCoverage < 1.0) {
            $limitations[] = 'Non tutte le misurazioni dispongono di evidenza documentale.';
        }
        if ($dash['people']['occupation_rate']['value'] === null) {
            $limitations[] = 'Dati di capienza/partecipazione insufficienti per calcolare l\'occupazione.';
        }
        foreach ($dash['alerts'] as $a) {
            if ($a['type'] === 'target_undefined') {
                $limitations[] = 'Per almeno un indicatore target e baseline coincidono: progresso non calcolabile.';
                break;
            }
        }

        return array(
            'project' => array(
                'title' => $project['title'],
                'status' => $project['status'],
                'period_start' => $project['period_start'],
                'period_end' => $project['period_end'],
            ),
            'objectives' => $dash['levels']['objectives'],
            'indicators' => $indicators,
            'people' => $dash['people'],
            'economy' => $dash['economy'],
            'evidence' => $dash['evidence'],
            'confidence' => $confidence,
            'limitations' => $limitations,
            'coverage' => round($coverage, 4),
        );
    }

    /**
     * Render the report as Markdown with all required sections (observational language only).
     *
     * @param  array $r
     * @return string
     */
    public static function toMarkdown(array $r)
    {
        $p = $r['project'];
        $md = "# Report di valutazione\n\n";
        $md .= "## Sintesi del progetto\n";
        $md .= "- Progetto: " . self::s($p['title']) . "\n";
        $md .= "- Stato: " . self::s($p['status']) . "\n";
        $md .= "- Periodo: " . self::s($p['period_start']) . " – " . self::s($p['period_end']) . "\n\n";

        $md .= "## Obiettivi\n";
        $md .= "- Output: " . (int) $r['objectives']['OUTPUT'] . " · Outcome: " . (int) $r['objectives']['OUTCOME'] . " · Impact: " . (int) $r['objectives']['IMPACT'] . "\n\n";

        $md .= "## Indicatori: baseline, target e risultato\n";
        if (empty($r['indicators'])) {
            $md .= "- Nessun indicatore definito.\n";
        }
        foreach ($r['indicators'] as $i) {
            $target = is_array($i['target']) ? ('[' . self::s($i['target']['min']) . '–' . self::s($i['target']['max']) . ']') : self::s($i['target']);
            $result = $i['has_data'] ? self::s($i['result']) : 'non misurato';
            $prog = $i['progress'] !== null ? (round($i['progress'] * 100, 1) . '%') : 'n/d';
            $md .= "- [" . self::s($i['level']) . "] " . self::s($i['name'])
                . " — baseline: " . self::s($i['baseline'])
                . ", target: " . $target
                . ", risultato misurato: " . $result
                . " (avanzamento osservato: " . $prog . ")\n";
        }
        $md .= "\n";

        $md .= "## Partecipazione e pubblico\n";
        $t = $r['people']['totals'];
        $md .= "- Partecipanti totali osservati: " . (int) $t['attendees'] . "\n";
        $md .= "- Nuovo pubblico (quota): " . self::rate($r['people']['new_audience_rate']) . "\n";
        $md .= "- Partecipazione locale (quota): " . self::rate($r['people']['local_participation_rate']) . "\n\n";

        $md .= "## Economia\n";
        $md .= "- Budget: " . self::s($r['economy']['budget']) . "\n";
        $md .= "- Costi rilevati: " . self::s($r['economy']['total_cost']) . " · Ricavi rilevati: " . self::s($r['economy']['total_revenue']) . "\n\n";

        $md .= "## Evidenze\n";
        $md .= "- Misurazioni: " . (int) $r['evidence']['measurements'] . ", con evidenza documentale: " . (int) $r['evidence']['with_evidence'] . "\n\n";

        $md .= "## Limitazioni e livello di confidenza\n";
        $md .= "- Livello di confidenza complessivo: " . self::s($r['confidence']) . " (copertura misurazioni: " . round($r['coverage'] * 100, 1) . "%)\n";
        if (empty($r['limitations'])) {
            $md .= "- Nessuna limitazione rilevante rilevata.\n";
        }
        foreach ($r['limitations'] as $l) {
            $md .= "- " . self::s($l) . "\n";
        }
        $md .= "\n";

        $md .= "## Nota metodologica\n";
        $md .= "I valori riportati sono risultati misurati e variazioni osservate nel periodo. ";
        $md .= "Il report non attribuisce nessi di causa-effetto: le variazioni sono descritte come osservazioni associate al periodo di attività, non come effetti attribuibili con certezza al progetto.\n";

        return $md;
    }

    /**
     * True if the text contains unsupported causal language.
     *
     * @param  string $text
     * @return bool
     */
    public static function containsCausalLanguage($text)
    {
        $lower = mb_strtolower((string) $text);
        foreach (self::CAUSAL_TERMS as $term) {
            if (strpos($lower, $term) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param  float      $coverage    fraction of indicators measured
     * @param  float|null $evCoverage  fraction of measurements with evidence
     * @param  int        $totalInd
     * @return string
     */
    private static function confidenceLabel($coverage, $evCoverage, $totalInd)
    {
        if ($totalInd === 0) {
            return 'INSUFFICIENTE';
        }
        $ev = $evCoverage === null ? 0.0 : $evCoverage;
        if ($coverage >= 0.8 && $ev >= 0.8) {
            return 'ALTA';
        }
        if ($coverage >= 0.5) {
            return 'MEDIA';
        }
        return 'BASSA';
    }

    /**
     * @param  array $rate
     * @return string
     */
    private static function rate($rate)
    {
        return $rate['value'] === null ? 'n/d' : (round($rate['value'] * 100, 1) . '%');
    }

    /**
     * @return float|null
     */
    private static function f($v)
    {
        return ($v === null || $v === '') ? null : (float) $v;
    }

    /**
     * @param  mixed $v
     * @return string
     */
    private static function s($v)
    {
        if ($v === null || $v === '') {
            return 'n/d';
        }
        return (string) $v;
    }
}
