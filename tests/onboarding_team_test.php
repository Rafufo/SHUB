<?php
/*
 * CulturaETS — onboarding Team step test (slot-aware).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtOnboardingTeam.php');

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
$CID = 990090;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    foreach (array('ct_invites', 'ct_organization_users', 'ct_onboarding_states') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = " . (int) $o['id']);
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Team Org', $CID);
CtMembership::addOwner($org, 'owner@team.test');

// --- Clear slot usage ---
$u = CtOnboardingTeam::slotUsage($org);
check($u['capacity'] === 5 && $u['used'] === 1 && $u['reserved'] === 0 && $u['available'] === 4, 'clear slot usage (cap5/used1/avail4)');

// --- Invite up to capacity (owner + 4 invited = 5) ---
check(CtOnboardingTeam::invite($org, 'm1@team.test', 'SEGRETERIA')['ok'], 'invite 1 ok');
check(CtOnboardingTeam::invite($org, 'm2@team.test')['ok'], 'invite 2 ok');
check(CtOnboardingTeam::invite($org, 'm3@team.test')['ok'], 'invite 3 ok');
check(CtOnboardingTeam::invite($org, 'm4@team.test')['ok'], 'invite 4 ok (capacity reached)');
$u = CtOnboardingTeam::slotUsage($org);
check($u['reserved'] === 4 && $u['available'] === 0, 'reserved 4, available 0');

// --- Cannot exceed capacity ---
check(CtOnboardingTeam::invite($org, 'm5@team.test')['error'] === 'no_slot', 'cannot exceed capacity');

// --- Extra slots allow more ---
CtSlots::setPurchasedSlots($org, 2);
check(CtOnboardingTeam::invite($org, 'm5@team.test')['ok'], 'invite allowed after buying slots');

// --- TEAM step recorded ---
check(in_array('TEAM', CtOnboarding::get($org)['completed_steps'], true), 'TEAM step recorded after inviting');

// --- Can skip invites on a fresh org ---
$CID2 = 990091;
$o2 = CtOrganization::byCompanyId($CID2);
if ($o2) {
    mysqli_query($db, "DELETE FROM ct_onboarding_states WHERE org_id = " . (int) $o2['id']);
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o2['id']);
}
$org2 = CtOrganization::create('Team Org 2', $CID2);
CtMembership::addOwner($org2, 'owner2@team.test');
check(CtOnboardingTeam::skip($org2), 'can skip invites');
check(in_array('TEAM', CtOnboarding::get($org2)['completed_steps'], true), 'TEAM step completed via skip');
check(CtOnboardingTeam::slotUsage($org2)['reserved'] === 0, 'skip leaves no reservations');

// cleanup
foreach (array($org, $org2) as $x) {
    foreach (array('ct_invites', 'ct_organization_users', 'ct_onboarding_states') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $x");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $x");
}

echo ($failures === 0 ? "ONBOARDING TEAM TEST PASS\n" : "ONBOARDING TEAM TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
