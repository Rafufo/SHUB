<?php
/*
 * CulturaETS — onboarding state machine + redirect guard test.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOnboarding.php');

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
$ORG = 990070;
mysqli_query($db, "DELETE FROM ct_onboarding_states WHERE org_id = $ORG");

// --- Init ---
CtOnboarding::init($ORG);
check(CtOnboarding::resumeStep($ORG) === 'ENTE', 'starts at ENTE');
check(!CtOnboarding::isComplete($ORG), 'not complete initially');

// --- Dashboard protected; billing/logout allowed ---
check(CtOnboarding::guardRedirect($ORG, 'dashboard') === 'onboarding', 'dashboard redirects to onboarding');
check(CtOnboarding::guardRedirect($ORG, 'billing') === null, 'billing accessible during onboarding');
check(CtOnboarding::guardRedirect($ORG, 'logout') === null, 'logout accessible during onboarding');
check(CtOnboarding::guardRedirect($ORG, 'support') === null, 'support accessible during onboarding');

// --- Save a step: persisted, resumable at exact next step ---
CtOnboarding::saveStep($ORG, 'ENTE', array('denominazione' => 'Ente X', 'cf' => '01234567897'));
$st = CtOnboarding::get($ORG);
check(in_array('ENTE', $st['completed_steps'], true), 'ENTE marked completed');
check($st['data']['ENTE']['denominazione'] === 'Ente X', 'step data persisted');
check(CtOnboarding::resumeStep($ORG) === 'RAPPRESENTANTE', 'resumes at exact next step (RAPPRESENTANTE)');
check(!CtOnboarding::isComplete($ORG), 'still not complete (required steps missing)');

// --- Optional step can be skipped; still not complete without required ---
CtOnboarding::saveStep($ORG, 'RAPPRESENTANTE', array('nome' => 'Mario'));
CtOnboarding::saveStep($ORG, 'PROFILO', array('tipi' => array('APS')));
check(!CtOnboarding::isComplete($ORG), 'not complete until CONTABILITA done');
check(CtOnboarding::guardRedirect($ORG, 'dashboard') === 'onboarding', 'dashboard still protected');

// --- Complete the last required step -> dashboard unlocks ---
CtOnboarding::saveStep($ORG, 'CONTABILITA', array('esercizio' => 2026));
check(CtOnboarding::isComplete($ORG), 'complete once all required steps done');
check(CtOnboarding::guardRedirect($ORG, 'dashboard') === null, 'dashboard accessible after required steps');

// --- Persistence across reload ---
$reload = CtOnboarding::get($ORG);
check((int) $reload['completed'] === 1 && $reload['data']['CONTABILITA']['esercizio'] === 2026, 'state persisted across reload');

// cleanup
mysqli_query($db, "DELETE FROM ct_onboarding_states WHERE org_id = $ORG");

echo ($failures === 0 ? "ONBOARDING TEST PASS\n" : "ONBOARDING TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
