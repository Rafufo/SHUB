<?php
/*
 * CulturaETS — reputation connector model test.
 * authorized source definitions, sync status, credentials secure.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtReputation.php');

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
$CID = 99978;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    mysqli_query($db, "DELETE FROM ct_reputation_sources WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Ente', $CID);

// --- Entitlement gate ---
check(CtReputation::isEnabled($A) === false, 'reputation disabled without entitlement');
check(CtReputation::createSource($A, array('source_type' => 'GOOGLE', 'name' => 'X'))['error'] === 'not_entitled', 'cannot define source without REPUTATION_AI entitlement');
CtEntitlement::grant($A, 'REPUTATION_AI');
check(CtReputation::isEnabled($A) === true, 'reputation enabled once entitled');

// --- Authorized source definition ---
$s = CtReputation::createSource($A, array('source_type' => 'google', 'name' => 'Google Business', 'config' => array('place_id' => 'ABC123')));
check($s['ok'], 'source defined');
$sid = $s['id'];
$src = CtReputation::find($A, $sid);
check($src['source_type'] === 'GOOGLE' && $src['name'] === 'Google Business' && $src['sync_status'] === 'IDLE', 'source fields + initial sync status');
check(CtReputation::createSource($A, array('source_type' => 'ZZ', 'name' => 'X'))['error'] === 'invalid_source_type', 'invalid source type rejected');
check(CtReputation::createSource($A, array('source_type' => 'RSS', 'name' => ''))['error'] === 'missing_name', 'missing name rejected');

// --- Credentials secure ---
check(CtReputation::hasCredential($A, $sid) === false, 'no credential initially');
check(CtReputation::setCredential($A, $sid, 'super-secret-api-key')['ok'], 'credential stored');
check(CtReputation::hasCredential($A, $sid) === true, 'credential now configured');
// stored ciphertext is NOT the plaintext
$rawStore = mysqli_fetch_row(mysqli_query($db, "SELECT credential_enc FROM ct_reputation_sources WHERE id=$sid"))[0];
check($rawStore !== 'super-secret-api-key' && strpos($rawStore, 'super-secret-api-key') === false, 'credential stored encrypted (not plaintext)');
// find()/sources() never expose the credential
check(!array_key_exists('credential_enc', CtReputation::find($A, $sid)) && strpos(json_encode(CtReputation::find($A, $sid)), 'super-secret') === false, 'find() never exposes the credential');
check(strpos(json_encode(CtReputation::sources($A)), 'credential') === false, 'sources() never exposes credentials');
// internal decrypt round-trips for the sync engine
check(CtReputation::credential($A, $sid) === 'super-secret-api-key', 'internal credential decrypt round-trips');
check(CtReputation::setCredential($A, $sid, '')['error'] === 'empty_secret', 'empty secret rejected');

// --- Sync status transitions ---
check(CtReputation::setSyncStatus($A, $sid, 'SYNCING')['ok'] && CtReputation::find($A, $sid)['sync_status'] === 'SYNCING', 'status -> SYNCING');
check(CtReputation::setSyncStatus($A, $sid, 'OK', null, '2025-06-01 10:00:00')['ok'], 'status -> OK with timestamp');
$ok = CtReputation::find($A, $sid);
check($ok['sync_status'] === 'OK' && $ok['last_sync_at'] === '2025-06-01 10:00:00', 'last_sync_at recorded on OK');
check(CtReputation::setSyncStatus($A, $sid, 'ERROR', 'quota exceeded')['ok'] && CtReputation::find($A, $sid)['last_error'] === 'quota exceeded', 'error status records last_error');
check(CtReputation::setSyncStatus($A, $sid, 'BOGUS')['error'] === 'invalid_status', 'invalid sync status rejected');

// --- Tenant scoping ---
check(CtReputation::find(999999, $sid) === null, 'source tenant-scoped');
check(CtReputation::credential(999999, $sid) === null, 'credential not readable cross-tenant');

// cleanup
mysqli_query($db, "DELETE FROM ct_reputation_sources WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "CONNECTOR MODEL TEST PASS\n" : "CONNECTOR MODEL TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
