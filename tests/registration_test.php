<?php
/*
 * CulturaETS — registration feature test (framework-free).
 * Valid PIVAs (pass GAzie's checksum): 01234567897 / 12345678903.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtRegistration.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

$CF1 = '01234567897';
$CF2 = '12345678903';
$E1 = 'owner1@ctreg.test';
$E2 = 'owner2@ctreg.test';

$db = CtDb::conn();
// clean slate
$q = mysqli_query($db, "SELECT id FROM ct_organizations WHERE cf IN ('$CF1','$CF2')");
while ($q && ($r = mysqli_fetch_assoc($q))) {
    mysqli_query($db, "DELETE FROM ct_organization_users WHERE org_id = " . (int) $r['id']);
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE cf IN ('$CF1','$CF2')");
mysqli_query($db, "DELETE FROM ct_users WHERE email IN ('$E1','$E2')");

// --- Valid registration ---
$res = CtRegistration::register(array('email' => $E1, 'password' => 'secret12', 'full_name' => 'Mario Rossi', 'org_name' => 'Ente Cultura Viva', 'cf' => $CF1));
check($res['ok'] === true, 'valid registration ok');
check($res['user_id'] > 0 && $res['org_id'] > 0, 'user and org created');
check($res['status'] === CtOrganization::STATUS_ONBOARDING, 'onboarding status initialized');
check($res['company_id'] >= 1000, 'reserved company id allocated (' . $res['company_id'] . ')');
check(CtMembership::isOwner($res['org_id'], $E1), 'registrant is Owner');
check(CtUser::byEmail($E1) !== null, 'account persisted');
$org = CtOrganization::find($res['org_id']);
check($org && $org['cf'] === $CF1, 'organization CF stored');

// --- Duplicate email (transactional: no org for CF2 should remain) ---
$dupE = CtRegistration::register(array('email' => $E1, 'password' => 'secret12', 'org_name' => 'Altro Ente', 'cf' => $CF2));
check($dupE['ok'] === false && $dupE['error'] === 'email_taken', 'duplicate email rejected');
check(CtOrganization::byCf($CF2) === null, 'no partial org created on duplicate email (rollback)');

// --- Duplicate CF (transactional: no user E2 should remain) ---
$dupCf = CtRegistration::register(array('email' => $E2, 'password' => 'secret12', 'org_name' => 'Ente Due', 'cf' => $CF1));
check($dupCf['ok'] === false && $dupCf['error'] === 'cf_taken', 'duplicate CF rejected');
check(CtUser::byEmail($E2) === null, 'no partial account created on duplicate CF (rollback)');

// --- Validation ---
check(CtRegistration::register(array('email' => 'nope', 'password' => 'secret12', 'org_name' => 'X'))['error'] === 'invalid_email', 'invalid email');
check(CtRegistration::register(array('email' => 'a@b.test', 'password' => 'short', 'org_name' => 'X'))['error'] === 'weak_password', 'weak password');
check(CtRegistration::register(array('email' => 'a@b.test', 'password' => 'secret12', 'org_name' => ''))['error'] === 'missing_org_name', 'missing org name');
check(CtRegistration::register(array('email' => 'a@b.test', 'password' => 'secret12', 'org_name' => 'X', 'cf' => 'ABC'))['error'] === 'invalid_cf', 'invalid CF');

// cleanup
$q = mysqli_query($db, "SELECT id FROM ct_organizations WHERE cf IN ('$CF1','$CF2')");
while ($q && ($r = mysqli_fetch_assoc($q))) {
    mysqli_query($db, "DELETE FROM ct_organization_users WHERE org_id = " . (int) $r['id']);
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE cf IN ('$CF1','$CF2')");
mysqli_query($db, "DELETE FROM ct_users WHERE email IN ('$E1','$E2')");

echo ($failures === 0 ? "REGISTRATION TEST PASS\n" : "REGISTRATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
