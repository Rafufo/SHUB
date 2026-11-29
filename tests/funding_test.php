<?php
/*
 * CulturaETS — funding opportunities/applications test.
 * funder/deadline/requirements/amount/cofinance/status, documents/partners/project.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtFunding.php');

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
$A = 990620;
$B = 990621;
foreach (array($A, $B) as $o) {
    foreach (array('ct_funding_app_documents', 'ct_funding_app_partners', 'ct_funding_applications', 'ct_funding_opportunities') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}

// --- Opportunity with funder/deadline/requirements/amount/cofinance ---
$opp = CtFunding::createOpportunity($A, array('title' => 'Bando Cultura 2025', 'funder' => 'Regione', 'deadline' => '2025-09-30', 'requirements' => 'ETS iscritto RUNTS', 'amount_available' => 50000, 'cofinance_pct' => 20, 'source_url' => 'https://example/bando'));
check($opp['ok'], 'opportunity created');
$oid = $opp['id'];
$o = CtFunding::findOpportunity($A, $oid);
check($o['funder'] === 'Regione' && $o['deadline'] === '2025-09-30' && (float) $o['amount_available'] === 50000.0 && (float) $o['cofinance_pct'] === 20.0, 'funder/deadline/amount/cofinance stored');
check($o['requirements'] === 'ETS iscritto RUNTS' && $o['status'] === 'OPEN', 'requirements + initial status');

// validation
check(CtFunding::createOpportunity($A, array('title' => ''))['error'] === 'missing_title', 'missing title rejected');
check(CtFunding::createOpportunity($A, array('title' => 'X', 'cofinance_pct' => 150))['error'] === 'invalid_cofinance', 'cofinance > 100% rejected');
check(CtFunding::createOpportunity($A, array('title' => 'X', 'amount_available' => -5))['error'] === 'invalid_amount', 'negative amount rejected');

// --- Application linked to a project ---
$app = CtFunding::apply($A, $oid, array('project_id' => 77, 'requested_amount' => 30000, 'cofinance_amount' => 6000));
check($app['ok'], 'application created');
$aid = $app['id'];
$a = CtFunding::findApplication($A, $aid);
check((int) $a['project_id'] === 77 && (float) $a['requested_amount'] === 30000.0 && $a['status'] === 'DRAFT', 'application links project + amounts, starts DRAFT');
check(CtFunding::apply($A, 999999, array('requested_amount' => 1))['error'] === 'opportunity_not_found', 'application requires an existing opportunity');

// --- Status workflow ---
check(CtFunding::setApplicationStatus($A, $aid, 'GRANTED')['error'] === 'invalid_transition', 'cannot jump DRAFT -> GRANTED');
check(CtFunding::setApplicationStatus($A, $aid, 'SUBMITTED', '2025-08-01')['ok'], 'submitted');
check(CtFunding::findApplication($A, $aid)['submitted_at'] === '2025-08-01', 'submitted_at recorded');
check(CtFunding::setApplicationStatus($A, $aid, 'GRANTED', '2025-10-15')['ok'], 'granted');
check(CtFunding::findApplication($A, $aid)['status'] === 'GRANTED' && CtFunding::findApplication($A, $aid)['decision_at'] === '2025-10-15', 'decision recorded');
check(CtFunding::setApplicationStatus($A, $aid, 'REJECTED')['error'] === 'invalid_transition', 'granted is terminal');

// --- Documents + partners ---
check(CtFunding::attachDocument($A, $aid, 9001, 'domanda')['ok'], 'document attached');
check(CtFunding::attachDocument($A, $aid, 9002, 'budget')['ok'], 'second document attached');
check(count(CtFunding::documents($A, $aid)) === 2, 'application documents listed');
check(CtFunding::addPartner($A, $aid, 4242, 'capofila')['ok'], 'partner added (anagrafica ref)');
check(CtFunding::addPartner($A, $aid, 5555, 'partner')['ok'], 'second partner added');
check(count(CtFunding::partners($A, $aid)) === 2, 'application partners listed');
check(CtFunding::attachDocument($A, 999999, 1)['error'] === 'application_not_found', 'cannot attach to missing application');
check(CtFunding::addPartner($A, $aid, 0)['error'] === 'invalid_partner_ref', 'invalid partner ref rejected');

// --- Opportunity status ---
check(CtFunding::setOpportunityStatus($A, $oid, 'CLOSED') && CtFunding::findOpportunity($A, $oid)['status'] === 'CLOSED', 'opportunity closed');

// --- Tenant scoping ---
check(CtFunding::findOpportunity($B, $oid) === null, 'opportunity tenant-scoped');
check(CtFunding::findApplication($B, $aid) === null, 'application tenant-scoped');
check(CtFunding::documents($B, $aid) === array(), 'documents tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    foreach (array('ct_funding_app_documents', 'ct_funding_app_partners', 'ct_funding_applications', 'ct_funding_opportunities') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $o");
    }
}

echo ($failures === 0 ? "FUNDING TEST PASS\n" : "FUNDING TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
