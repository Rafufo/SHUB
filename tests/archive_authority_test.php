<?php
/*
 * CulturaETS — archival authorities/producers test.
 * producer records linked without duplicating organization/contact where reusable, relationship history.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtArchive.php');
require($M . '/CtArchiveAuthority.php');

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
$A = 990680;
$B = 990681;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_archival_producer_links WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_archival_authorities WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_archival_nodes WHERE org_id = $o");
}
$fonds = CtArchive::createNode($A, array('level' => 'FONDS', 'title' => 'Fondo'))['id'];

// --- Reusable: authority linked to an anagrafica (no duplicated name) ---
$auth1 = CtArchiveAuthority::createAuthority($A, array('entity_ref' => 4242, 'authority_type' => 'CORPORATE'));
check($auth1['ok'], 'authority created from anagrafica reference');
$a1 = CtArchiveAuthority::findAuthority($A, $auth1['id']);
check((int) $a1['entity_ref'] === 4242 && $a1['name'] === null, 'reusable authority stores no duplicate name (reuses contact)');

// --- Standalone historical producer (name required, no entity_ref) ---
$auth2 = CtArchiveAuthority::createAuthority($A, array('name' => 'Antica Confraternita (sec. XVII)', 'authority_type' => 'CORPORATE'));
check($auth2['ok'] && CtArchiveAuthority::findAuthority($A, $auth2['id'])['name'] === 'Antica Confraternita (sec. XVII)', 'standalone authority stores its own name');
check(CtArchiveAuthority::createAuthority($A, array())['error'] === 'need_entity_or_name', 'authority needs entity_ref or name');
check(CtArchiveAuthority::createAuthority($A, array('name' => 'X', 'authority_type' => 'ZZ'))['error'] === 'invalid_authority_type', 'invalid authority type rejected');

// --- Producer links (effective-dated) ---
$l1 = CtArchiveAuthority::linkProducer($A, $fonds, $auth2['id'], array('relation_type' => 'PRODUCER', 'effective_from' => '1600-01-01', 'effective_to' => '1750-12-31'));
check($l1['ok'], 'historical producer linked to fonds');
$l2 = CtArchiveAuthority::linkProducer($A, $fonds, $auth1['id'], array('relation_type' => 'CUSTODIAN', 'effective_from' => '1900-01-01'));
check($l2['ok'], 'later custodian linked');

// producers active on a date
$in1650 = CtArchiveAuthority::producersAt($A, $fonds, '1650-01-01');
check(count($in1650) === 1 && (int) $in1650[0]['authority_id'] === $auth2['id'], 'producer active in 1650 is the historical confraternita');
$in1950 = CtArchiveAuthority::producersAt($A, $fonds, '1950-01-01');
check(count($in1950) === 1 && $in1950[0]['relation_type'] === 'CUSTODIAN', 'in 1950 only the custodian is active');
check(CtArchiveAuthority::producersAt($A, $fonds, '1500-01-01') === array(), 'no producer before the earliest link');

// --- Relationship history ---
check(count(CtArchiveAuthority::history($A, $fonds)) === 2, 'producer relationship history retained');

// --- Validation / end ---
check(CtArchiveAuthority::linkProducer($A, 999999, $auth1['id'], array('effective_from' => '2000-01-01'))['error'] === 'node_not_found', 'link requires an existing node');
check(CtArchiveAuthority::linkProducer($A, $fonds, 999999, array('effective_from' => '2000-01-01'))['error'] === 'authority_not_found', 'link requires an existing authority');
check(CtArchiveAuthority::linkProducer($A, $fonds, $auth1['id'], array('relation_type' => 'X', 'effective_from' => '2000-01-01'))['error'] === 'invalid_relation_type', 'invalid relation type rejected');
check(CtArchiveAuthority::endLink($A, $l2['id'], '1899-01-01')['error'] === 'invalid_period', 'cannot end before start');
check(CtArchiveAuthority::endLink($A, $l2['id'], '2020-12-31')['ok'], 'custodian link ended');
check(CtArchiveAuthority::producersAt($A, $fonds, '2021-06-01') === array(), 'after end no active custodian');

// --- Tenant scoping ---
check(CtArchiveAuthority::findAuthority($B, $auth1['id']) === null, 'authority tenant-scoped');
check(CtArchiveAuthority::history($B, $fonds) === array(), 'producer history tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_archival_producer_links WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_archival_authorities WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_archival_nodes WHERE org_id = $o");
}

echo ($failures === 0 ? "ARCHIVE AUTHORITY TEST PASS\n" : "ARCHIVE AUTHORITY TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
