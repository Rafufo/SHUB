<?php
/*
 * CulturaETS — onboarding Ente + Rappresentante forms test.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrgProfile.php');
require($M . '/CtRepresentative.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

$db = CtDb::conn();
$A = 990081;
$B = 990082;
foreach (array($A, $B) as $o) {
    foreach (array('ct_org_profile', 'ct_representatives', 'ct_onboarding_states') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}

// --- Ente step: valid ---
$ok = CtOrgProfile::submitEnteStep($A, array(
    'denominazione' => 'Ente Cultura Viva', 'cf' => '01234567897', 'piva' => '01234567897',
    'tipologia' => 'APS', 'natura_giuridica' => 'associazione', 'sede' => 'Via Roma 1',
    'pec' => 'ente@pec.it', 'email' => 'info@ente.it', 'telefono' => '0801234567', 'sito' => 'https://ente.it',
));
check($ok['ok'] === true, 'valid Ente step saved');
$p = CtOrgProfile::get($A);
check($p && $p['denominazione'] === 'Ente Cultura Viva' && $p['cf'] === '01234567897', 'profile fields persisted');
check(CtOnboarding::get($A)['current_step'] === 'RAPPRESENTANTE', 'onboarding advanced past ENTE');

// --- tenant-scoped: org B does not see org A profile ---
check(CtOrgProfile::get($B) === null, 'profile is tenant-scoped');

// --- Server validation ---
check(CtOrgProfile::submitEnteStep($A, array('denominazione' => 'X', 'cf' => 'BADCF'))['error'] === 'invalid_cf', 'invalid CF rejected');
check(CtOrgProfile::submitEnteStep($A, array('denominazione' => 'X', 'cf' => '01234567897', 'piva' => '99999999999'))['error'] === 'invalid_piva', 'invalid PIVA rejected');
check(CtOrgProfile::submitEnteStep($A, array('denominazione' => 'X', 'cf' => '01234567897', 'email' => 'nope'))['error'] === 'invalid_email', 'invalid email rejected');
check(CtOrgProfile::submitEnteStep($A, array('denominazione' => '', 'cf' => '01234567897'))['error'] === 'missing_denominazione', 'missing denominazione rejected');

// --- Representative: valid, history-ready ---
$r1 = CtRepresentative::submitStep($A, array('full_name' => 'Mario Rossi', 'role' => 'Presidente', 'effective_date' => '2023-05-01'));
check($r1['ok'] === true, 'representative saved');
$cur = CtRepresentative::current($A);
check($cur && $cur['full_name'] === 'Mario Rossi', 'current representative is Mario Rossi');
check(CtOnboarding::get($A)['current_step'] === 'PROFILO', 'onboarding advanced past RAPPRESENTANTE');

// history-ready: add a later representative, previous remains
CtRepresentative::add($A, 'Lucia Bianchi', 'Presidente', '2025-06-01');
check(CtRepresentative::current($A)['full_name'] === 'Lucia Bianchi', 'current is the most recent (Lucia)');
check(count(CtRepresentative::history($A)) === 2, 'history keeps both appointments (append-only)');

// --- Representative validation ---
check(CtRepresentative::submitStep($A, array('full_name' => '', 'role' => 'X', 'effective_date' => '2024-01-01'))['error'] === 'missing_name', 'missing name rejected');
check(CtRepresentative::submitStep($A, array('full_name' => 'X', 'role' => 'Y', 'effective_date' => '2024-13-40'))['error'] === 'invalid_date', 'invalid date rejected');

// tenant-scoped representative
check(CtRepresentative::current($B) === null, 'representative is tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    foreach (array('ct_org_profile', 'ct_representatives', 'ct_onboarding_states') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}

echo ($failures === 0 ? "ONBOARDING FORMS TEST PASS\n" : "ONBOARDING FORMS TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
