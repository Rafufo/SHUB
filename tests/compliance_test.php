<?php
/*
 * CulturaETS — compliance obligations test.
 * generated from rule version, status/responsible/evidence, dashboard alerts.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtCompliance.php');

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
$A = 990530;
$B = 990531;
mysqli_query($db, "DELETE FROM ct_regulatory_rules WHERE code LIKE 'TEST_%'");
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_compliance_obligations WHERE org_id = $o");
}

// Rule version with threshold + obligation template (due month 6).
CtRegulatoryRule::register(array('code' => 'TEST_DEPOSITO', 'version' => 1, 'valid_from' => '2025-01-01',
    'conditions' => array(array('entrate', 'gte', 60000)),
    'obligation_template' => array('title' => 'Deposito bilancio ETS', 'due_month' => 6)));

// --- Not applicable: below threshold -> no obligation generated ---
$na = CtCompliance::generateFromRule($A, 'TEST_DEPOSITO', '2025-02-01', array('entrate' => 10000));
check($na['ok'] && $na['applicable'] === false && $na['id'] === 0, 'no obligation when rule not applicable');

// --- Applicable: obligation generated from the rule version ---
$g = CtCompliance::generateFromRule($A, 'TEST_DEPOSITO', '2025-02-01', array('entrate' => 90000), array('responsible' => 'tesoriere@a'));
check($g['ok'] && $g['applicable'] === true && $g['id'] > 0, 'obligation generated when rule applies');
$ob = CtCompliance::find($A, $g['id']);
check($ob['rule_code'] === 'TEST_DEPOSITO' && (int) $ob['rule_version'] === 1, 'obligation records the rule version it came from');
check($ob['title'] === 'Deposito bilancio ETS' && $ob['due_at'] === '2025-06-30', 'title + deadline derived from the rule template (last day of due_month)');
check($ob['responsible'] === 'tesoriere@a' && $ob['status'] === 'OPEN', 'responsible + initial status');

// --- Status / evidence workflow ---
check(CtCompliance::setStatus($A, $g['id'], 'IN_PROGRESS')['ok'], 'status -> IN_PROGRESS');
check(CtCompliance::setStatus($A, $g['id'], 'BOGUS')['error'] === 'invalid_status', 'invalid status rejected');
check(CtCompliance::complete($A, $g['id'], '2025-05-20', 909)['ok'], 'obligation completed with evidence');
$done = CtCompliance::find($A, $g['id']);
check($done['status'] === 'DONE' && $done['completion_at'] === '2025-05-20' && (int) $done['evidence_document_version_id'] === 909, 'completion date + evidence document recorded');

// --- Explicit due date override ---
$g2 = CtCompliance::generateFromRule($A, 'TEST_DEPOSITO', '2025-02-01', array('entrate' => 90000), array('due_at' => '2025-03-31'));
check(CtCompliance::find($A, $g2['id'])['due_at'] === '2025-03-31', 'explicit due date overrides template');

// --- Dashboard alerts (overdue / due soon) ---
// g2 due 2025-03-31 still OPEN. As of 2025-04-15 it is overdue.
$alerts = CtCompliance::alerts($A, '2025-04-15', 30);
$overdueIds = array_map(function ($o) { return (int) $o['id']; }, $alerts['overdue']);
check(in_array($g2['id'], $overdueIds, true), 'overdue obligation surfaced in alerts');
check(count(array_filter($alerts['overdue'], function ($o) { return (int) $o['id'] === 909; })) === 0, 'completed obligation not in alerts');
// due-soon: create one due 2025-04-20, as of 2025-04-01 within 30 days
$g3 = CtCompliance::generateFromRule($A, 'TEST_DEPOSITO', '2025-02-01', array('entrate' => 90000), array('due_at' => '2025-04-20'));
$alerts2 = CtCompliance::alerts($A, '2025-04-01', 30);
$soonIds = array_map(function ($o) { return (int) $o['id']; }, $alerts2['due_soon']);
check(in_array($g3['id'], $soonIds, true), 'due-soon obligation surfaced in alerts');

// --- Checklist ---
check(count(CtCompliance::checklist($A)) === 3, 'checklist lists all obligations for the org');

// --- Tenant scoping ---
check(CtCompliance::find($B, $g['id']) === null, 'cannot read another tenant obligation');
$alertsB = CtCompliance::alerts($B, '2025-04-15');
check($alertsB['overdue'] === array() && $alertsB['due_soon'] === array(), 'alerts are tenant-scoped');

// cleanup
mysqli_query($db, "DELETE FROM ct_regulatory_rules WHERE code LIKE 'TEST_%'");
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_compliance_obligations WHERE org_id = $o");
}

echo ($failures === 0 ? "COMPLIANCE TEST PASS\n" : "COMPLIANCE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
