<?php
/*
 * CulturaETS — user slot rules test (framework-free).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtSlots.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

$CID = 99940;
$db = CtDb::conn();
$old = CtOrganization::byCompanyId($CID);
if ($old) {
    mysqli_query($db, "DELETE FROM ct_organization_users WHERE org_id = " . (int) $old['id']);
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $old['id']);
}
$org = CtOrganization::create('Slot Org', $CID);

// base_slots = 5 including owner
CtMembership::addOwner($org, 'owner@slot.test');
check(CtSlots::capacity($org) === 5, 'base capacity is 5');
check(CtSlots::usedSlots($org) === 1, 'owner counts as a used slot');
check(CtSlots::availableSlots($org) === 4, '4 slots available with just the owner');
check(CtSlots::canAdmit($org), 'can admit more users');

// fill to capacity (owner + 4 = 5)
foreach (array('u2', 'u3', 'u4', 'u5') as $u) {
    CtMembership::add($org, $u . '@slot.test', 'READ_ONLY');
}
check(CtSlots::usedSlots($org) === 5, 'five active users');
check(!CtSlots::canAdmit($org), 'cannot admit beyond capacity');

// active + reserved cannot exceed capacity
CtMembership::setActive($org, 'u5@slot.test', 0); // now 4 active
check(CtSlots::usedSlots($org) === 4, 'disabled user frees a slot');
check(CtSlots::canAdmit($org, 0), 'room for one more (4 active)');
check(!CtSlots::canAdmit($org, 1), 'no room when 1 reserved (4+1+1 > 5)');
check(CtSlots::availableSlots($org, 1) === 0, 'available accounts for reserved');

// extra slot item increases capacity
check(CtSlots::setPurchasedSlots($org, 3), 'purchase 3 extra slots');
check(CtSlots::capacity($org) === 8, 'capacity is now 8');
check(CtSlots::canAdmit($org, 1), 'room again after extra slots');

// re-activate u5 and add more to reach used=6
CtMembership::setActive($org, 'u5@slot.test', 1);
CtMembership::add($org, 'u6@slot.test', 'READ_ONLY');
check(CtSlots::usedSlots($org) === 6, 'six active users (within capacity 8)');

// downgrade over capacity blocked
check(!CtSlots::canDowngradeSlotsTo($org, 0), 'downgrade to base(5) blocked (used 6 > 5)');
check(CtSlots::canDowngradeSlotsTo($org, 1), 'downgrade to 6 capacity allowed (used 6 <= 6)');

// cleanup
mysqli_query($db, "DELETE FROM ct_organization_users WHERE org_id = $org");
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");

echo ($failures === 0 ? "SLOTS TEST PASS\n" : "SLOTS TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
