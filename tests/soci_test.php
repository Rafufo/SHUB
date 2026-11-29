<?php
/*
 * CulturaETS — soci / membership test.
 * no duplicate person, membership history, categories/fees/voting eligibility.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtSocio.php');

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
$A = 990510;
$B = 990511;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_soci WHERE org_id = $o");
}
$PERSON = 4242; // existing anagrafica id (reused, not duplicated)

// --- Request membership with category/fee/voting ---
$r = CtSocio::request($A, $PERSON, array('category' => 'ordinario', 'fee_plan' => 'standard', 'voting_eligible' => true, 'requested_at' => '2024-01-10'));
check($r['ok'], 'membership requested');
$id = $r['id'];
$m = CtSocio::find($A, $id);
check($m['status'] === 'REQUESTED' && $m['category'] === 'ordinario' && $m['fee_plan'] === 'standard', 'category/fee persisted, status REQUESTED');
check((int) $m['voting_eligible'] === 1 && (int) $m['person_ref'] === $PERSON, 'voting eligibility + person reference stored');

// --- No duplicate person: soci table stores only a reference, no person master fields ---
$cols = array();
$res = mysqli_query($db, "SHOW COLUMNS FROM ct_soci");
while ($res && ($c = mysqli_fetch_assoc($res))) {
    $cols[] = $c['Field'];
}
check(!in_array('name', $cols, true) && !in_array('cf', $cols, true) && !in_array('email', $cols, true), 'soci table holds no person master fields (person not duplicated)');
check(in_array('person_ref', $cols, true), 'membership references the existing anagrafica (person_ref)');

// --- Lifecycle: admit -> suspend -> end (history) ---
check(CtSocio::admit($A, $id, '2024-02-01')['ok'], 'membership admitted');
check(CtSocio::find($A, $id)['status'] === 'ADMITTED' && CtSocio::find($A, $id)['admitted_at'] === '2024-02-01', 'admitted_at recorded');
check(CtSocio::suspend($A, $id)['ok'] && CtSocio::find($A, $id)['status'] === 'SUSPENDED', 'membership suspended');
check(CtSocio::admit($A, $id)['ok'], 'suspended membership can be re-admitted');
check(CtSocio::end($A, $id)['ok'] && CtSocio::find($A, $id)['status'] === 'ENDED', 'membership ended');
check(CtSocio::end($A, $id)['error'] === 'already_ended', 'cannot end an already-ended membership');

// --- Membership history: same person rejoins -> new period, both retained ---
$r2 = CtSocio::request($A, $PERSON, array('category' => 'sostenitore', 'requested_at' => '2025-01-05'));
check($r2['ok'], 'person rejoins with a new membership period');
$hist = CtSocio::historyForPerson($A, $PERSON);
check(count($hist) === 2, 'membership history keeps both periods');
check($hist[0]['category'] === 'sostenitore' && $hist[1]['category'] === 'ordinario', 'history ordered newest first');

// --- Validation + transitions ---
check(CtSocio::request($A, 0, array('category' => 'x'))['error'] === 'invalid_person_ref', 'invalid person ref rejected');
check(CtSocio::request($A, $PERSON, array('category' => ''))['error'] === 'missing_category', 'missing category rejected');
check(CtSocio::admit($A, $r2['id'], 'bad-date')['error'] === 'invalid_date', 'invalid admit date rejected');
CtSocio::admit($A, $r2['id'], '2025-02-01');
check(CtSocio::end($A, $r2['id'], '2025-01-01')['error'] === 'invalid_period', 'cannot end before admission');
check(CtSocio::suspend($A, $r2['id'])['ok'], 'admitted can be suspended');
$fresh = CtSocio::request($A, 7777, array('category' => 'onorario'));
check(CtSocio::suspend($A, $fresh['id'])['error'] === 'invalid_transition', 'cannot suspend a non-admitted membership');

// --- Voting eligibility toggle + active/voting queries ---
CtSocio::admit($A, $fresh['id']);
CtSocio::setVotingEligibility($A, $fresh['id'], false);
$active = CtSocio::activeMembers($A);
$voting = CtSocio::activeMembers($A, true);
check(count($active) >= 1 && count($voting) <= count($active), 'active members and voting-eligible subset queryable');

// --- Tenant scoping ---
check(CtSocio::find($B, $id) === null, 'cannot read another tenant membership');
check(CtSocio::historyForPerson($B, $PERSON) === array(), 'membership history is tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_soci WHERE org_id = $o");
}

echo ($failures === 0 ? "SOCI TEST PASS\n" : "SOCI TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
