<?php
/*
 * CulturaETS — Libro Mastro (general ledger by account) view/report (ACCOUNTING_FISCAL.md).
 * Reads the EXISTING GAzie ledger (per-company gaz_NNNrigmoc righe + gaz_NNNtesmov testate);
 * it never writes accounting rows (single ledger). Produces, for one account and a date/exercise
 * range: opening balance, chronological debit/credit movements with a running balance and the
 * document reference, plus CSV export. The row source is injectable so the calculation can be
 * tested deterministically without a populated GAzie schema.
 */
require_once(__DIR__ . '/CtDb.php');

class CtLedgerMaster
{
    /**
     * Build the Libro Mastro report for a single account.
     *
     * @param  int         $companyId  GAzie company id (tenant)
     * @param  int         $codcon     account code (codcon) to filter on
     * @param  string      $from       'Y-m-d' inclusive range start (exercise start)
     * @param  string      $to         'Y-m-d' inclusive range end (exercise end)
     * @param  callable|null $rowSource rowSource(int $companyId): array<row>; each row =
     *                        [datreg,darave,import,codcon,caucon,numdoc,datdoc,descri,id_tes]
     * @return array{account:int,from:string,to:string,opening_balance:float,
     *                movements:array<int,array>,closing_balance:float,total_debit:float,total_credit:float}
     */
    public static function report($companyId, $codcon, $from, $to, $rowSource = null)
    {
        $codcon = (int) $codcon;
        $rows = self::fetchRows((int) $companyId, $rowSource);

        // Account filter + normalization.
        $acct = array();
        foreach ($rows as $r) {
            if ((int) $r['codcon'] !== $codcon) {
                continue; // account filter
            }
            $acct[] = array(
                'datreg' => (string) $r['datreg'],
                'debit' => self::isDebit($r['darave']) ? (float) $r['import'] : 0.0,
                'credit' => self::isDebit($r['darave']) ? 0.0 : (float) $r['import'],
                'caucon' => isset($r['caucon']) ? (string) $r['caucon'] : '',
                'numdoc' => isset($r['numdoc']) ? (string) $r['numdoc'] : '',
                'datdoc' => isset($r['datdoc']) ? (string) $r['datdoc'] : '',
                'descri' => isset($r['descri']) ? (string) $r['descri'] : '',
                'id_tes' => isset($r['id_tes']) ? (int) $r['id_tes'] : 0,
            );
        }

        // Opening balance = signed sum of everything strictly before the range start.
        $opening = 0.0;
        $inRange = array();
        foreach ($acct as $m) {
            if ($m['datreg'] < $from) {
                $opening += $m['debit'] - $m['credit'];
            } elseif ($m['datreg'] <= $to) {
                $inRange[] = $m;
            }
        }

        // Chronological order (by registration date, then movement id for stable sequence).
        usort($inRange, function ($a, $b) {
            if ($a['datreg'] === $b['datreg']) {
                return $a['id_tes'] <=> $b['id_tes'];
            }
            return strcmp($a['datreg'], $b['datreg']);
        });

        $running = $opening;
        $totDebit = 0.0;
        $totCredit = 0.0;
        $movements = array();
        foreach ($inRange as $m) {
            $running += $m['debit'] - $m['credit'];
            $totDebit += $m['debit'];
            $totCredit += $m['credit'];
            $movements[] = array(
                'date' => $m['datreg'],
                'causale' => $m['caucon'],
                'document' => self::docRef($m['numdoc'], $m['datdoc']),
                'description' => $m['descri'],
                'debit' => round($m['debit'], 2),
                'credit' => round($m['credit'], 2),
                'balance' => round($running, 2),
            );
        }

        return array(
            'account' => $codcon,
            'from' => $from,
            'to' => $to,
            'opening_balance' => round($opening, 2),
            'movements' => $movements,
            'closing_balance' => round($running, 2),
            'total_debit' => round($totDebit, 2),
            'total_credit' => round($totCredit, 2),
        );
    }

    /**
     * CSV export of a report (semicolon-separated, Italian locale friendly).
     *
     * @param  array $report
     * @return string
     */
    public static function toCsv(array $report)
    {
        $out = "Data;Causale;Documento;Descrizione;Dare;Avere;Saldo\n";
        $out .= ';;;Saldo iniziale;;;' . self::num($report['opening_balance']) . "\n";
        foreach ($report['movements'] as $m) {
            $out .= implode(';', array(
                $m['date'],
                self::csv($m['causale']),
                self::csv($m['document']),
                self::csv($m['description']),
                self::num($m['debit']),
                self::num($m['credit']),
                self::num($m['balance']),
            )) . "\n";
        }
        $out .= ';;;Totali;' . self::num($report['total_debit']) . ';' . self::num($report['total_credit']) . ';' . self::num($report['closing_balance']) . "\n";
        return $out;
    }

    /**
     * Fetch ledger rows: from the injected source (tests) or the real GAzie ledger tables.
     *
     * @param  int           $companyId
     * @param  callable|null $rowSource
     * @return array<int,array>
     */
    private static function fetchRows($companyId, $rowSource)
    {
        if (is_callable($rowSource)) {
            return (array) call_user_func($rowSource, $companyId);
        }
        $prefix = 'gaz_' . str_pad((string) (int) $companyId, 3, '0', STR_PAD_LEFT);
        $rig = $prefix . 'rigmoc';
        $tes = $prefix . 'tesmov';
        $db = CtDb::conn();
        $chk = mysqli_query($db, "SHOW TABLES LIKE '" . mysqli_real_escape_string($db, $rig) . "'");
        if (!$chk || mysqli_num_rows($chk) === 0) {
            return array(); // GAzie ledger not present for this company
        }
        $sql = "SELECT t.datreg, r.darave, r.import, r.codcon, t.caucon, t.numdoc, t.datdoc, t.descri, t.id_tes"
            . " FROM `" . $rig . "` r JOIN `" . $tes . "` t ON t.id_tes = r.id_tes";
        $res = mysqli_query($db, $sql);
        $rows = array();
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * @param  string $darave
     * @return bool
     */
    private static function isDebit($darave)
    {
        $d = strtoupper(substr((string) $darave, 0, 1));
        return $d === 'D';
    }

    /**
     * @param  string $numdoc
     * @param  string $datdoc
     * @return string
     */
    private static function docRef($numdoc, $datdoc)
    {
        $numdoc = trim((string) $numdoc);
        $datdoc = trim((string) $datdoc);
        if ($numdoc === '' || $numdoc === '0') {
            return '';
        }
        return $datdoc !== '' ? ($numdoc . ' del ' . $datdoc) : $numdoc;
    }

    /**
     * @param  float $n
     * @return string
     */
    private static function num($n)
    {
        return number_format((float) $n, 2, ',', '');
    }

    /**
     * @param  string $s
     * @return string
     */
    private static function csv($s)
    {
        $s = str_replace(array("\n", "\r", ';'), array(' ', ' ', ','), (string) $s);
        return $s;
    }
}
