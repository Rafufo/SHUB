<?php
/*
 * CulturaETS — Libro Mastro calculation/report test.
 * account filter, date/exercise, opening balance, chronological debit/credit,
 * running balance, document reference, export.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtLedgerMaster.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

// Ledger fixture (stands in for GAzie gaz_NNNrigmoc + tesmov). Two accounts, two exercises.
$rows = array(
    // account 1810 (banca)
    array('datreg' => '2024-11-30', 'darave' => 'D', 'import' => 1000.00, 'codcon' => 1810, 'caucon' => 'GIR', 'numdoc' => '', 'datdoc' => '', 'descri' => 'Apertura', 'id_tes' => 1),
    array('datreg' => '2024-12-31', 'darave' => 'A', 'import' => 200.00, 'codcon' => 1810, 'caucon' => 'PAG', 'numdoc' => '10', 'datdoc' => '2024-12-31', 'descri' => 'Pagamento', 'id_tes' => 2),
    array('datreg' => '2025-03-10', 'darave' => 'D', 'import' => 500.00, 'codcon' => 1810, 'caucon' => 'INC', 'numdoc' => '55', 'datdoc' => '2025-03-09', 'descri' => 'Incasso fattura', 'id_tes' => 5),
    array('datreg' => '2025-03-10', 'darave' => 'A', 'import' => 150.00, 'codcon' => 1810, 'caucon' => 'PAG', 'numdoc' => '56', 'datdoc' => '2025-03-10', 'descri' => 'Bonifico', 'id_tes' => 6),
    array('datreg' => '2025-07-01', 'darave' => 'D', 'import' => 75.50, 'codcon' => 1810, 'caucon' => 'INC', 'numdoc' => '77', 'datdoc' => '2025-07-01', 'descri' => 'Incasso', 'id_tes' => 9),
    array('datreg' => '2026-01-05', 'darave' => 'D', 'import' => 9999.00, 'codcon' => 1810, 'caucon' => 'INC', 'numdoc' => '80', 'datdoc' => '2026-01-05', 'descri' => 'Fuori range', 'id_tes' => 12),
    // account 6005 (other) — must be excluded by the account filter
    array('datreg' => '2025-04-01', 'darave' => 'D', 'import' => 300.00, 'codcon' => 6005, 'caucon' => 'ACQ', 'numdoc' => '1', 'datdoc' => '2025-04-01', 'descri' => 'Altro conto', 'id_tes' => 7),
);
$source = function ($companyId) use ($rows) {
    return $rows;
};

$rep = CtLedgerMaster::report(1, 1810, '2025-01-01', '2025-12-31', $source);

// --- Account filter ---
foreach ($rep['movements'] as $m) {
    // no movement from account 6005 (its unique amount 300 / descr 'Altro conto')
}
check($rep['account'] === 1810, 'report is for the filtered account');
check(count($rep['movements']) === 3, 'only in-range movements of the account (other account excluded)');

// --- Date/exercise range: 2026 movement excluded, 2024 excluded from movements ---
foreach ($rep['movements'] as $m) {
    check($m['date'] >= '2025-01-01' && $m['date'] <= '2025-12-31', 'movement within the exercise: ' . $m['date']);
}

// --- Opening balance = signed sum before the range (1000 D - 200 A = 800) ---
check($rep['opening_balance'] === 800.00, 'opening balance from prior-exercise movements');

// --- Chronological order + running balance ---
$m = $rep['movements'];
check($m[0]['date'] === '2025-03-10' && $m[1]['date'] === '2025-03-10' && $m[2]['date'] === '2025-07-01', 'movements sorted chronologically');
check($m[0]['debit'] === 500.00 && $m[1]['credit'] === 150.00, 'same-day movements keep ledger sequence (id_tes order)');
// running: 800 +500 =1300 ; 1300 -150 =1150 ; 1150 +75.50 =1225.50
check($m[0]['debit'] === 500.00 && $m[0]['balance'] === 1300.00, 'running balance after first movement');
check($m[1]['credit'] === 150.00 && $m[1]['balance'] === 1150.00, 'running balance after credit movement');
check($m[2]['debit'] === 75.50 && $m[2]['balance'] === 1225.50, 'running balance after last movement');
check($rep['closing_balance'] === 1225.50, 'closing balance equals last running balance');
check($rep['total_debit'] === 575.50 && $rep['total_credit'] === 150.00, 'period debit/credit totals');

// --- Document reference ---
check($m[0]['document'] === '55 del 2025-03-09' && $m[0]['causale'] === 'INC', 'movement carries document reference + causale');

// --- Export ---
$csv = CtLedgerMaster::toCsv($rep);
check(strpos($csv, 'Data;Causale;Documento;Descrizione;Dare;Avere;Saldo') === 0, 'CSV export has a header row');
check(strpos($csv, 'Saldo iniziale;;;800,00') !== false, 'CSV shows opening balance');
check(strpos($csv, '55 del 2025-03-09') !== false && strpos($csv, '1225,50') !== false, 'CSV includes movements and running balance');
check(substr_count($csv, "\n") === count($m) + 3, 'CSV row count matches movements + header/opening/totals');

// --- Empty account: zeros, no crash ---
$empty = CtLedgerMaster::report(1, 9999, '2025-01-01', '2025-12-31', $source);
check($empty['opening_balance'] === 0.00 && $empty['movements'] === array() && $empty['closing_balance'] === 0.00, 'unknown account -> real zeros');

echo ($failures === 0 ? "LEDGER MASTER TEST PASS\n" : "LEDGER MASTER TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
