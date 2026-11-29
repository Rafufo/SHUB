<?php
/*
 * CulturaETS — organization CRUD + tenant context test (framework-free).
 * Uses the dev DB via CtDb. Uses out-of-range test company ids and cleans up after itself.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtTenant.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

$C1 = 99901;
$C2 = 99902;

// Clean slate.
$db = CtDb::conn();
mysqli_query($db, "DELETE FROM ct_organizations WHERE gazie_company_id IN ($C1,$C2)");

// --- CRUD ---
$id1 = CtOrganization::create('Ente Alpha', $C1);
check($id1 > 0, "create org for company $C1 -> id $id1");

$row = CtOrganization::find($id1);
check($row && $row['name'] === 'Ente Alpha', 'find() returns the created org');
check($row && $row['status'] === CtOrganization::STATUS_ONBOARDING, 'new org status is onboarding');
check($row && (int) $row['gazie_company_id'] === $C1, 'company mapping stored');

$byc = CtOrganization::byCompanyId($C1);
check($byc && (int) $byc['id'] === $id1, 'byCompanyId resolves the same org');

// Unique mapping: a second org on the same company must fail.
$dup = CtOrganization::create('Ente Alpha Bis', $C1);
check($dup === 0, 'duplicate company mapping is rejected (unique 1:1)');

// Update.
check(CtOrganization::update($id1, 'Ente Alpha', CtOrganization::STATUS_ACTIVE), 'update status');
$row = CtOrganization::find($id1);
check($row && $row['status'] === CtOrganization::STATUS_ACTIVE, 'status is now active');

// --- Tenant context ---
$id2 = CtOrganization::create('Ente Beta', $C2);
check($id2 > 0, "create second org for company $C2");

$curr1 = CtTenant::currentOrganization($C1);
check($curr1 && (int) $curr1['id'] === $id1, 'currentOrganization(C1) resolves Alpha');
$curr2 = CtTenant::currentOrganization($C2);
check($curr2 && (int) $curr2['id'] === $id2, 'currentOrganization(C2) resolves Beta');
check((int) $curr1['id'] !== (int) $curr2['id'], 'tenants are isolated (no cross-tenant)');

$none = CtTenant::currentOrganization(99999);
check($none === null, 'unmapped company resolves to null');

// No session, no explicit id -> no tenant (fail closed).
$noSession = CtTenant::currentOrganization(null);
check($noSession === null, 'no session/company -> null (fail closed)');
try {
    CtTenant::requireOrganization(99999);
    check(false, 'requireOrganization throws on unresolved tenant');
} catch (RuntimeException $e) {
    check(true, 'requireOrganization throws on unresolved tenant');
}

// Cleanup.
mysqli_query($db, "DELETE FROM ct_organizations WHERE gazie_company_id IN ($C1,$C2)");

echo ($failures === 0 ? "ORGANIZATION TEST PASS\n" : "ORGANIZATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
