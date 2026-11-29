<?php
/*
 * CulturaETS — invitation feature/security test (framework-free).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtSlots.php');
require($M . '/CtInvite.php');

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
$CA = 99951;
$CB = 99952;
foreach (array($CA, $CB) as $cid) {
    $o = CtOrganization::byCompanyId($cid);
    if ($o) {
        mysqli_query($db, "DELETE FROM ct_invites WHERE org_id = " . (int) $o['id']);
        mysqli_query($db, "DELETE FROM ct_organization_users WHERE org_id = " . (int) $o['id']);
        mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
    }
}
$orgA = CtOrganization::create('Org A', $CA);
$orgB = CtOrganization::create('Org B', $CB);
CtMembership::addOwner($orgA, 'ownerA@inv.test');
CtMembership::addOwner($orgB, 'ownerB@inv.test');

// --- Create invite: reserves a slot, secure hashed token ---
$inv = CtInvite::create($orgA, 'bob@inv.test', 'SEGRETERIA');
check($inv['ok'] && $inv['token'] !== null, 'invite created with token');
check(strlen($inv['token']) === 64 && ctype_xdigit($inv['token']), 'token is 64 hex chars (secure)');
check(CtInvite::reservedSlots($orgA) === 1, 'pending invite reserves a slot');
// token stored hashed, not plaintext
$rowHash = mysqli_fetch_row(mysqli_query($db, "SELECT token_hash FROM ct_invites WHERE id = " . (int) $inv['invite_id']))[0];
check($rowHash !== $inv['token'] && $rowHash === hash('sha256', $inv['token']), 'token stored hashed (sha256)');

// --- Accept joins the correct tenant, consumes reservation ---
$acc = CtInvite::accept($inv['token']);
check($acc['ok'] && $acc['org_id'] === $orgA && $acc['email'] === 'bob@inv.test', 'accept joins Org A as invited email');
check(CtMembership::find($orgA, 'bob@inv.test') !== null, 'bob is now a member of Org A');
check(CtMembership::find($orgB, 'bob@inv.test') === null, 'bob is NOT a member of Org B (correct tenant)');
check(CtInvite::reservedSlots($orgA) === 0, 'reservation consumed on accept');
check(CtSlots::usedSlots($orgA) === 2, 'used slots increased to 2');

// --- Token cannot be reused ---
check(CtInvite::accept($inv['token'])['error'] === 'invalid_or_expired', 'accepted token cannot be reused');

// --- No cross-org abuse: a token only ever joins its own org ---
$invB = CtInvite::create($orgB, 'carol@inv.test', 'READ_ONLY');
$accB = CtInvite::accept($invB['token']);
check($accB['org_id'] === $orgB, 'Org B token joins only Org B');
check(CtMembership::find($orgA, 'carol@inv.test') === null, 'carol did not leak into Org A');

// --- Expiring token ---
$inv2 = CtInvite::create($orgA, 'dan@inv.test', 'READ_ONLY');
mysqli_query($db, "UPDATE ct_invites SET expires_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = " . (int) $inv2['invite_id']);
check(CtInvite::accept($inv2['token'])['error'] === 'invalid_or_expired', 'expired token rejected');
check(CtInvite::reservedSlots($orgA) === 0, 'expired invite no longer reserves a slot');

// --- Revoke releases reservation ---
$inv3 = CtInvite::create($orgA, 'eve@inv.test', 'READ_ONLY');
check(CtInvite::reservedSlots($orgA) === 1, 'new pending invite reserves');
check(CtInvite::revoke($inv3['invite_id']), 'revoke invite');
check(CtInvite::reservedSlots($orgA) === 0, 'revoked invite releases reservation');
check(CtInvite::accept($inv3['token'])['error'] === 'invalid_or_expired', 'revoked token cannot be accepted');

// --- Slot rule: reserved + active cannot exceed capacity ---
// Org A currently active=2 (ownerA, bob), capacity 5 -> 3 slots. Create 3 invites -> reserved 3 -> full.
CtInvite::create($orgA, 'f1@inv.test', 'READ_ONLY');
CtInvite::create($orgA, 'f2@inv.test', 'READ_ONLY');
CtInvite::create($orgA, 'f3@inv.test', 'READ_ONLY');
check(CtInvite::create($orgA, 'f4@inv.test', 'READ_ONLY')['error'] === 'no_slot', 'cannot invite beyond capacity (reserved+active)');

// --- Deactivate releases a slot (frees capacity) ---
CtMembership::setActive($orgA, 'bob@inv.test', 0);
check(CtInvite::create($orgA, 'f4@inv.test', 'READ_ONLY')['ok'], 'deactivating a member frees a slot for a new invite');

// cleanup
foreach (array($orgA, $orgB) as $o) {
    mysqli_query($db, "DELETE FROM ct_invites WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_organization_users WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $o");
}

echo ($failures === 0 ? "INVITE TEST PASS\n" : "INVITE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
