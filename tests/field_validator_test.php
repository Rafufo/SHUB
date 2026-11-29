<?php
/*
 * CulturaETS — field normalization/validation unit test (deterministic).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtFieldValidator.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

// --- CF ---
check(CtFieldValidator::isValid('cf', '01234567897'), 'valid CF (PIVA-form)');
check(CtFieldValidator::normalize('cf', ' 0123.4567 897 ') === '01234567897', 'CF normalized (strip spaces/dots)');
check(CtFieldValidator::isValid('cf', ' 0123.4567 897 '), 'valid CF after normalization');
check(!CtFieldValidator::isValid('cf', '01234567890'), 'invalid CF checksum flagged');

// --- PIVA ---
check(CtFieldValidator::isValid('piva', '01234567897'), 'valid PIVA');
check(CtFieldValidator::normalize('piva', 'IT 0123456 7897') === '01234567897', 'PIVA normalized (digits only)');
check(!CtFieldValidator::isValid('piva', '123'), 'invalid PIVA flagged');

// --- PEC / email ---
check(CtFieldValidator::isValid('pec', 'Ente@PEC.it'), 'valid PEC (case-insensitive)');
check(CtFieldValidator::normalize('pec', 'Ente@PEC.it') === 'ente@pec.it', 'PEC lowercased');
check(!CtFieldValidator::isValid('pec', 'notanemail'), 'invalid PEC flagged');

// --- Dates ---
check(CtFieldValidator::normalize('date', '10/01/2023') === '2023-01-10', 'dd/mm/yyyy -> ISO');
check(CtFieldValidator::normalize('date', '10.01.2023') === '2023-01-10', 'dd.mm.yyyy -> ISO');
check(CtFieldValidator::normalize('date', '2023-01-10') === '2023-01-10', 'ISO preserved');
check(!CtFieldValidator::isValid('date', '31/02/2023'), 'impossible date flagged');
check(!CtFieldValidator::isValid('date', 'garbage'), 'garbage date flagged');

// --- Batch validate: flags invalid, preserves raw ---
$raw = array(
    'codice_fiscale' => ' 0123.4567 897',
    'partita_iva' => '01234567898', // 11 digits, wrong checksum (valid is ...897)
    'pec' => 'ente@pec.it',
    'data' => '31/13/2023', // invalid
    'note' => null,           // missing
);
$res = CtFieldValidator::validate($raw, array(
    'codice_fiscale' => 'cf', 'partita_iva' => 'piva', 'pec' => 'pec', 'data' => 'date', 'note' => 'cf',
));
check($res['normalized']['codice_fiscale'] === '01234567897', 'CF normalized in batch');
check($res['normalized']['pec'] === 'ente@pec.it', 'PEC normalized in batch');
check(in_array('partita_iva', $res['invalid'], true) && $res['normalized']['partita_iva'] === null, 'invalid PIVA flagged, value nulled');
check(in_array('data', $res['invalid'], true), 'invalid date flagged');
check(!in_array('note', $res['invalid'], true) && $res['normalized']['note'] === null, 'missing field not flagged');
check($res['raw'] === $raw, 'raw extraction preserved unchanged');

// --- Deterministic ---
$res2 = CtFieldValidator::validate($raw, array('codice_fiscale' => 'cf'));
check($res2['normalized']['codice_fiscale'] === '01234567897', 'deterministic result');

echo ($failures === 0 ? "FIELD VALIDATOR TEST PASS\n" : "FIELD VALIDATOR TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
