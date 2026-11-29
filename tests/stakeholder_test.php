<?php
/*
 * CulturaETS — cultural stakeholder test.
 * no duplicate master, multi-role, relationship history.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtStakeholder.php');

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
$A = 990580;
$B = 990581;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_stakeholder_roles WHERE org_id = $o");
}
$ENTITY = 4242;

// --- No duplicate master: table references anagrafica only ---
$cols = array();
$res = mysqli_query($db, "SHOW COLUMNS FROM ct_stakeholder_roles");
while ($res && ($c = mysqli_fetch_assoc($res))) {
    $cols[] = strtolower($c['Field']);
}
check(in_array('entity_ref', $cols, true) && !in_array('name', $cols, true) && !in_array('cf', $cols, true), 'stakeholder references anagrafica (no master duplication)');

// --- Multi-role: same entity holds several roles ---
check(CtStakeholder::assignRole($A, $ENTITY, 'partner', array('effective_from' => '2024-01-01'))['ok'], 'partner role assigned');
check(CtStakeholder::assignRole($A, $ENTITY, 'sponsor', array('effective_from' => '2024-06-01'))['ok'], 'sponsor role assigned');
$roles = CtStakeholder::rolesAt($A, $ENTITY, '2024-07-01');
sort($roles);
check($roles === array('partner', 'sponsor'), 'entity holds multiple roles simultaneously');
check(CtStakeholder::rolesAt($A, $ENTITY, '2024-03-01') === array('partner'), 'only partner active before sponsor start');

// --- Relationship history (effective-dated) ---
$part = CtStakeholder::historyForEntity($A, $ENTITY);
$partnerRow = null;
foreach ($part as $p) {
    if ($p['role'] === 'partner') {
        $partnerRow = $p;
    }
}
check(CtStakeholder::endRole($A, $partnerRow['id'], '2024-12-31')['ok'], 'partner relationship ended');
check(CtStakeholder::rolesAt($A, $ENTITY, '2025-06-01') === array('sponsor'), 'after end date only sponsor remains');
check(count(CtStakeholder::historyForEntity($A, $ENTITY)) === 2, 'history retains all role relations');

// re-engage as partner later (new period)
CtStakeholder::assignRole($A, $ENTITY, 'partner', array('effective_from' => '2026-01-01'));
check(count(array_filter(CtStakeholder::historyForEntity($A, $ENTITY), function ($r) { return $r['role'] === 'partner'; })) === 2, 'two partner periods retained in history');

// --- Entities holding a role on a date ---
CtStakeholder::assignRole($A, 7777, 'sponsor', array('effective_from' => '2024-01-01'));
$sponsors = CtStakeholder::entitiesWithRole($A, 'sponsor', '2024-07-01');
sort($sponsors);
check($sponsors === array(4242, 7777), 'entities with a role on a date listed');

// --- Validation ---
check(CtStakeholder::assignRole($A, 0, 'x')['error'] === 'invalid_entity_ref', 'invalid entity ref rejected');
check(CtStakeholder::assignRole($A, $ENTITY, '')['error'] === 'missing_role', 'missing role rejected');
check(CtStakeholder::assignRole($A, $ENTITY, 'x', array('effective_from' => '2024-01-01', 'effective_to' => '2023-01-01'))['error'] === 'invalid_period', 'end-before-start rejected');
check(CtStakeholder::endRole($A, $partnerRow['id'], '2020-01-01')['error'] === 'invalid_period', 'cannot end before start');

// --- Tenant scoping ---
check(CtStakeholder::rolesAt($B, $ENTITY, '2024-07-01') === array(), 'roles tenant-scoped');
check(CtStakeholder::find($B, $partnerRow['id']) === null, 'cannot read another tenant relation');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_stakeholder_roles WHERE org_id = $o");
}

echo ($failures === 0 ? "STAKEHOLDER TEST PASS\n" : "STAKEHOLDER TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
