<?php
/*
 * CulturaETS — membership + cross-tenant denial test (framework-free).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtPermission.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

$C1 = 99911;
$C2 = 99912;
$db = CtDb::conn();
// clean slate
$olds = mysqli_query($db, "SELECT id FROM ct_organizations WHERE gazie_company_id IN ($C1,$C2)");
while ($olds && ($r = mysqli_fetch_assoc($olds))) {
    mysqli_query($db, "DELETE FROM ct_organization_users WHERE org_id = " . (int) $r['id']);
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE gazie_company_id IN ($C1,$C2)");

$orgA = CtOrganization::create('Org A', $C1);
$orgB = CtOrganization::create('Org B', $C2);
check($orgA > 0 && $orgB > 0, 'two organizations created');

// --- Membership: registrant is Owner ---
CtMembership::addOwner($orgA, 'alice');
check(CtMembership::isOwner($orgA, 'alice'), 'registrant alice is Owner of Org A');

// --- One org, multiple users ---
CtMembership::add($orgA, 'bob', 'SEGRETERIA');
check(count(CtMembership::members($orgA)) === 2, 'Org A has two members');

// --- Permission checks, tenant-scoped ---
check(CtPermission::can($orgA, 'alice', 'members.manage'), 'Owner can members.manage in own org (*)');
check(!CtPermission::can($orgA, 'bob', 'members.manage'), 'SEGRETERIA cannot members.manage');
check(CtPermission::can($orgA, 'bob', 'read'), 'SEGRETERIA can read');

// --- Default deny outside membership ---
check(!CtPermission::can($orgA, 'carol', 'read'), 'non-member carol is denied (default deny)');

// --- Cross-tenant denial: Owner does NOT bypass cross-tenant ---
CtMembership::addOwner($orgB, 'dave');
check(!CtPermission::can($orgB, 'alice', 'members.manage'), 'Owner of A cannot act in B (no cross-tenant bypass)');
check(!CtPermission::can($orgA, 'dave', 'read'), 'Owner of B cannot read in A');

// --- Current-context resolution (org derived from company, not browser) ---
check(CtPermission::canCurrent('alice', 'members.manage', $C1), 'canCurrent(alice, C1) true');
check(!CtPermission::canCurrent('alice', 'members.manage', $C2), 'canCurrent(alice, C2) false');

// --- Disabled member is denied ---
CtMembership::setActive($orgA, 'bob', 0);
check(!CtPermission::can($orgA, 'bob', 'read'), 'disabled member is denied');

// cleanup
mysqli_query($db, "DELETE FROM ct_organization_users WHERE org_id IN ($orgA,$orgB)");
mysqli_query($db, "DELETE FROM ct_organizations WHERE gazie_company_id IN ($C1,$C2)");

echo ($failures === 0 ? "MEMBERSHIP TEST PASS\n" : "MEMBERSHIP TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
