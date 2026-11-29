<?php
/*
 * CulturaETS — regulatory rule versioned model + evaluator test.
 * version/effective dates/source, conditions structured, no scattered hardcoded rules.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtRegulatoryRule.php');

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
mysqli_query($db, "DELETE FROM ct_regulatory_rules WHERE code LIKE 'TEST_%'");

// --- Register versioned rule with structured conditions + source ---
$v1 = CtRegulatoryRule::register(array(
    'code' => 'TEST_BILANCIO', 'version' => 1, 'title' => 'Deposito bilancio', 'source' => 'Codice Terzo Settore',
    'source_url' => 'https://example.gov/cts', 'valid_from' => '2022-01-01', 'valid_to' => '2024-12-31',
    'conditions' => array(array('entrate', 'gte', 220000)),
    'obligation_template' => array('title' => 'Deposito bilancio', 'due_month' => 6),
));
check($v1['ok'], 'rule v1 registered with source + conditions');
$v2 = CtRegulatoryRule::register(array(
    'code' => 'TEST_BILANCIO', 'version' => 2, 'source' => 'Riforma', 'valid_from' => '2025-01-01',
    'conditions' => array(array('entrate', 'gte', 60000)), // threshold changed by the new version
    'obligation_template' => array('title' => 'Deposito bilancio', 'due_month' => 4),
));
check($v2['ok'], 'rule v2 registered (new effective date + new threshold)');

// --- Version selection by effective date ---
check((int) CtRegulatoryRule::currentVersion('TEST_BILANCIO', '2023-06-01')['version'] === 1, 'date in 2023 -> version 1');
check((int) CtRegulatoryRule::currentVersion('TEST_BILANCIO', '2025-06-01')['version'] === 2, 'date in 2025 -> version 2');
check(CtRegulatoryRule::currentVersion('TEST_BILANCIO', '2019-01-01') === null, 'no rule in force before validity');

// --- Evaluation uses the version's stored threshold (no hardcoded rule) ---
// entrate 100000: under v1 threshold (220k) -> not applicable in 2023; over v2 threshold (60k) -> applicable in 2025
$e2023 = CtRegulatoryRule::evaluate('TEST_BILANCIO', '2023-06-01', array('entrate' => 100000));
$e2025 = CtRegulatoryRule::evaluate('TEST_BILANCIO', '2025-06-01', array('entrate' => 100000));
check($e2023['applies'] === false && $e2023['rule_version'] === 1, 'same input NOT applicable under v1 threshold');
check($e2025['applies'] === true && $e2025['rule_version'] === 2, 'same input applicable under v2 threshold (threshold from data, not code)');

// --- Structured operators ---
check(CtRegulatoryRule::conditionsMatch(array(array('tipo', 'in', array('APS', 'ODV'))), array('tipo' => 'APS')) === true, 'in operator');
check(CtRegulatoryRule::conditionsMatch(array(array('tipo', 'in', array('APS', 'ODV'))), array('tipo' => 'ENTE')) === false, 'in operator negative');
check(CtRegulatoryRule::conditionsMatch(array(array('dipendenti', 'gt', 0)), array('dipendenti' => 5)) === true, 'gt operator');
check(CtRegulatoryRule::conditionsMatch(array(array('rea', 'exists')), array('rea' => 'BA-1')) === true, 'exists operator');
check(CtRegulatoryRule::conditionsMatch(array(array('rea', 'not_exists')), array()) === true, 'not_exists operator');
// AND semantics + OR group
$cond = array(array('entrate', 'gte', 60000), array('any' => array(array('tipo', 'eq', 'APS'), array('tipo', 'eq', 'ODV'))));
check(CtRegulatoryRule::conditionsMatch($cond, array('entrate' => 70000, 'tipo' => 'ODV')) === true, 'AND + OR-group all satisfied');
check(CtRegulatoryRule::conditionsMatch($cond, array('entrate' => 70000, 'tipo' => 'ENTE')) === false, 'OR-group unsatisfied fails');
check(CtRegulatoryRule::conditionsMatch($cond, array('entrate' => 10000, 'tipo' => 'APS')) === false, 'AND clause unsatisfied fails');
// empty conditions always apply
check(CtRegulatoryRule::conditionsMatch(array(), array()) === true, 'empty conditions always match');

// --- Obligation template accessible from the rule (not hardcoded) ---
$rule2025 = CtRegulatoryRule::currentVersion('TEST_BILANCIO', '2025-06-01');
$tpl = CtRegulatoryRule::obligationTemplate($rule2025);
check($tpl['due_month'] === 4 && $tpl['title'] === 'Deposito bilancio', 'obligation template read from the rule version');

// --- Validation ---
check(CtRegulatoryRule::register(array('code' => '', 'valid_from' => '2025-01-01'))['error'] === 'missing_code', 'missing code rejected');
check(CtRegulatoryRule::register(array('code' => 'TEST_X', 'valid_from' => 'bad'))['error'] === 'invalid_valid_from', 'invalid date rejected');
check(CtRegulatoryRule::register(array('code' => 'TEST_X', 'valid_from' => '2025-01-01', 'conditions' => array(array('f', 'BOGUSOP', 1))))['error'] === 'invalid_conditions', 'invalid operator in conditions rejected');
check(CtRegulatoryRule::register(array('code' => 'TEST_BILANCIO', 'version' => 1, 'valid_from' => '2025-01-01'))['error'] === 'db_failed', 'duplicate code+version rejected');

// cleanup
mysqli_query($db, "DELETE FROM ct_regulatory_rules WHERE code LIKE 'TEST_%'");

echo ($failures === 0 ? "RULE EVALUATION TEST PASS\n" : "RULE EVALUATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
