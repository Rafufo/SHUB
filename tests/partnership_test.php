<?php
/*
 * CulturaETS — sponsorship/partnership agreements test.
 * CRM reuse, cash/in-kind, project, contract/doc, expiry/renewal.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtPartnership.php');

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
$A = 990630;
$B = 990631;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_partnership_agreements WHERE org_id = $o");
}

// --- CRM reuse (partner_ref) + cash/in-kind + project + contract ---
$a = CtPartnership::create($A, array('partner_ref' => 4242, 'title' => 'Sponsor Banca', 'type' => 'SPONSORSHIP', 'value_type' => 'MIXED',
    'cash_value' => 5000, 'inkind_value' => 2000, 'inkind_description' => 'spazi pubblicitari', 'project_id' => 77,
    'contract_document_version_id' => 9001, 'start_date' => '2025-01-01', 'end_date' => '2025-12-31'));
check($a['ok'], 'agreement created');
$id = $a['id'];
$row = CtPartnership::find($A, $id);
check((int) $row['partner_ref'] === 4242, 'partner referenced from CRM (no duplication)');
check((float) $row['cash_value'] === 5000.0 && (float) $row['inkind_value'] === 2000.0 && $row['inkind_description'] === 'spazi pubblicitari', 'cash + in-kind value tracked');
check((int) $row['project_id'] === 77 && (int) $row['contract_document_version_id'] === 9001, 'project + contract document linked');
check(CtPartnership::totalValue($A, $id) === 7000.0, 'total value = cash + in-kind');

// no person master columns
$cols = array();
$res = mysqli_query($db, "SHOW COLUMNS FROM ct_partnership_agreements");
while ($res && ($c = mysqli_fetch_assoc($res))) {
    $cols[] = strtolower($c['Field']);
}
check(!in_array('partner_name', $cols, true) && in_array('partner_ref', $cols, true), 'partner is a CRM reference, not duplicated master');

// --- Validation ---
check(CtPartnership::create($A, array('partner_ref' => 0, 'title' => 'X'))['error'] === 'invalid_partner_ref', 'invalid partner ref rejected');
check(CtPartnership::create($A, array('partner_ref' => 1, 'title' => 'X', 'value_type' => 'NOPE'))['error'] === 'invalid_value_type', 'invalid value type rejected');
check(CtPartnership::create($A, array('partner_ref' => 1, 'title' => 'X', 'cash_value' => -1))['error'] === 'invalid_amount', 'negative value rejected');
check(CtPartnership::create($A, array('partner_ref' => 1, 'title' => 'X', 'start_date' => '2025-12-01', 'end_date' => '2025-01-01'))['error'] === 'invalid_period', 'end-before-start rejected');

// --- Expiry alerts ---
CtPartnership::create($A, array('partner_ref' => 5555, 'title' => 'Fornitore', 'end_date' => '2025-03-31'));
$expiring = CtPartnership::expiringBy($A, '2025-06-30');
$titles = array_map(function ($e) { return $e['title']; }, $expiring);
check(in_array('Fornitore', $titles, true), 'agreement expiring by date flagged');
check(!in_array('Sponsor Banca', $titles, true), 'agreement not yet expiring excluded');

// --- Renewal ---
$ren = CtPartnership::renew($A, $id, array('start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'cash_value' => 6000));
check($ren['ok'] && $ren['id'] > 0 && $ren['id'] !== $id, 'renewal creates a successor agreement');
check(CtPartnership::find($A, $id)['status'] === 'RENEWED', 'original marked RENEWED');
$new = CtPartnership::find($A, $ren['id']);
check((int) $new['renewed_from_id'] === $id && (float) $new['cash_value'] === 6000.0 && $new['start_date'] === '2026-01-01', 'successor links back + carries updated terms');
check((int) $new['partner_ref'] === 4242, 'successor keeps the same partner (CRM reuse)');
check(CtPartnership::renew($A, $id, array())['error'] === 'already_renewed', 'cannot renew an already-renewed agreement');

// --- Tenant scoping ---
check(CtPartnership::find($B, $id) === null, 'agreement tenant-scoped');
check(CtPartnership::expiringBy($B, '2025-06-30') === array(), 'expiry query tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_partnership_agreements WHERE org_id = $o");
}

echo ($failures === 0 ? "PARTNERSHIP TEST PASS\n" : "PARTNERSHIP TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
