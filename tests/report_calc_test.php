<?php
/*
 * CulturaETS — ETS report calculation/freeze/export test.
 * applicability from rules/config, review issues, freeze snapshot, no mutation ledger.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtEtsReport.php');
require_once($M . '/CtRegulatoryRule.php');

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
$A = 990550;
mysqli_query($db, "DELETE FROM ct_ets_report_schemas WHERE code LIKE 'TEST_%'");
mysqli_query($db, "DELETE FROM ct_regulatory_rules WHERE code LIKE 'TEST_%'");
mysqli_query($db, "DELETE FROM ct_ets_account_mappings WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_ets_report_snapshots WHERE org_id = $A");

CtEtsReporting::registerSchema(array('code' => 'TEST_RC', 'version' => 1, 'lines' => array(
    array('line_code' => 'PROV', 'label' => 'Proventi', 'section' => 'entrate'),
    array('line_code' => 'ONERI', 'label' => 'Oneri', 'section' => 'uscite'),
)));

// Ledger fixture (read-only). Account 5000 has activity but no mapping.
$ledger = array(
    array('codcon' => 4000, 'datreg' => '2025-03-01', 'darave' => 'A', 'import' => 1000), // provento (credit)
    array('codcon' => 4000, 'datreg' => '2025-06-01', 'darave' => 'A', 'import' => 500),
    array('codcon' => 6000, 'datreg' => '2025-04-01', 'darave' => 'D', 'import' => 300), // onere (debit)
    array('codcon' => 5000, 'datreg' => '2025-05-01', 'darave' => 'D', 'import' => 77),  // unmapped
    array('codcon' => 4000, 'datreg' => '2024-12-01', 'darave' => 'A', 'import' => 9999), // out of period
);
$ledgerCopy = $ledger;
$source = function ($orgId) use (&$ledger) {
    return $ledger;
};

// --- Applicability from config + rule ---
check(CtEtsReport::applicability(array('applicable' => true))['applicable'] === true, 'applicability from config flag');
CtRegulatoryRule::register(array('code' => 'TEST_APP', 'version' => 1, 'valid_from' => '2025-01-01', 'conditions' => array(array('entrate', 'gte', 60000))));
check(CtEtsReport::applicability(array('rule_code' => 'TEST_APP', 'on_date' => '2025-06-01', 'context' => array('entrate' => 90000)))['applicable'] === true, 'applicability from a regulatory rule');
check(CtEtsReport::applicability(array('rule_code' => 'TEST_APP', 'on_date' => '2025-06-01', 'context' => array('entrate' => 100)))['applicable'] === false, 'rule not applicable below threshold');

// --- Calculation before mapping -> review issue (unmapped accounts with activity) ---
$calc0 = CtEtsReport::calculate($A, 'TEST_RC', 1, '2025-01-01', '2025-12-31', $source);
check($calc0['ok'] && !empty($calc0['review_issues']), 'calculation surfaces review issues when accounts unmapped');
sort($calc0['unmapped_accounts']);
check($calc0['unmapped_accounts'] === array(4000, 5000, 6000), 'all active unmapped accounts flagged');

// --- Map accounts, recompute ---
CtEtsReporting::mapAccount($A, 'TEST_RC', 1, 4000, 'PROV');
CtEtsReporting::mapAccount($A, 'TEST_RC', 1, 6000, 'ONERI');
CtEtsReporting::mapAccount($A, 'TEST_RC', 1, 5000, 'ONERI'); // map the stray account too
$calc = CtEtsReport::calculate($A, 'TEST_RC', 1, '2025-01-01', '2025-12-31', $source);
$byLine = array();
foreach ($calc['lines'] as $l) {
    $byLine[$l['line_code']] = $l['amount'];
}
// PROV = credits -> -(1000+500) = -1500 ; ONERI = debits 300 + 77 = 377
check($byLine['PROV'] === -1500.0, 'PROV aggregates mapped account net (period only, out-of-period excluded)');
check($byLine['ONERI'] === 377.0, 'ONERI aggregates two mapped accounts');
check($calc['review_issues'] === array() && $calc['unmapped_accounts'] === array(), 'no review issues once fully mapped');

// --- Freeze blocked while review issues exist ---
check(CtEtsReport::freeze($A, 'TEST_RC', 1, '2025-01-01', '2025-12-31', $calc0)['error'] === 'unresolved_review_issues', 'freeze blocked with unresolved issues');

// --- Freeze snapshot (immutable) ---
$fr = CtEtsReport::freeze($A, 'TEST_RC', 1, '2025-01-01', '2025-12-31', $calc);
check($fr['ok'] && $fr['id'] > 0 && strlen($fr['checksum']) === 64, 'report frozen into a snapshot with checksum');
$exp = CtEtsReport::export($A, $fr['id']);
check($exp['checksum'] === $fr['checksum'] && $exp['computed']['lines'][0]['line_code'] === 'PROV', 'frozen snapshot exportable');
check(method_exists('CtEtsReport', 'update') === false && method_exists('CtEtsReport', 'updateSnapshot') === false, 'snapshots are immutable (no update method)');
check(count(CtEtsReport::snapshots($A, 'TEST_RC')) === 1, 'snapshot listed');

// --- No mutation of the ledger source ---
check($ledger === $ledgerCopy, 'ledger source is not mutated by calculation/freeze');

// --- Missing schema ---
check(CtEtsReport::calculate($A, 'NOPE', 1, '2025-01-01', '2025-12-31', $source)['error'] === 'schema_not_found', 'calculation requires an existing schema');

// cleanup
mysqli_query($db, "DELETE FROM ct_ets_report_schemas WHERE code LIKE 'TEST_%'");
mysqli_query($db, "DELETE FROM ct_regulatory_rules WHERE code LIKE 'TEST_%'");
mysqli_query($db, "DELETE FROM ct_ets_account_mappings WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_ets_report_snapshots WHERE org_id = $A");

echo ($failures === 0 ? "REPORT CALC TEST PASS\n" : "REPORT CALC TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
