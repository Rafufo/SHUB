<?php
/*
 * CulturaETS — DAM originals/derivatives/metadata test.
 * original immutable, derivative relation, rights metadata, authorized access.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtDam.php');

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
$CID = 99996;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    mysqli_query($db, "DELETE FROM ct_dam_assets WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_organization_users WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Museo', $CID);
CtMembership::addOwner($A, 'owner@a');
CtMembership::add($A, 'ro@a', 'READ_ONLY');

// --- Original asset with rights ---
$orig = CtDam::addOriginal($A, array('filename' => 'foto_master.tif', 'sha256' => str_repeat('a', 64), 'mime' => 'image/tiff', 'byte_size' => 10485760,
    'rights' => array('license' => 'CC-BY-NC', 'holder' => 'Museo', 'usage' => 'non-commercial'), 'access_level' => 'RESTRICTED'));
check($orig['ok'], 'original asset created');
$oid = $orig['id'];
$row = CtDam::find($A, $oid);
check($row['kind'] === 'ORIGINAL' && $row['sha256'] === str_repeat('a', 64), 'original stored with content hash');
check(CtDam::rights($A, $oid)['license'] === 'CC-BY-NC', 'rights metadata stored');

// --- Original immutable: no content-update method (only rights/access mutable) ---
check(!method_exists('CtDam', 'updateContent') && !method_exists('CtDam', 'updateOriginal'), 'original content immutable (no content-update method)');
check(CtDam::setRights($A, $oid, array('license' => 'CC-BY'))['ok'] && CtDam::rights($A, $oid)['license'] === 'CC-BY', 'rights metadata updatable');
check(CtDam::find($A, $oid)['sha256'] === str_repeat('a', 64), 'content hash unchanged after rights edit');

// --- Derivative relation ---
$der = CtDam::addDerivative($A, $oid, array('filename' => 'foto_web.jpg', 'sha256' => str_repeat('b', 64), 'mime' => 'image/jpeg', 'access_level' => 'PUBLIC'));
check($der['ok'], 'derivative created');
check(CtDam::find($A, $der['id'])['parent_asset_id'] === (string) $oid || (int) CtDam::find($A, $der['id'])['parent_asset_id'] === $oid, 'derivative references its original');
check(count(CtDam::derivatives($A, $oid)) === 1, 'derivatives listed for the original');
check(CtDam::addDerivative($A, $der['id'], array('filename' => 'x', 'sha256' => str_repeat('c', 64)))['error'] === 'parent_not_original', 'derivative cannot attach to a derivative');
check(CtDam::addDerivative($A, 999999, array('filename' => 'x', 'sha256' => 'y'))['error'] === 'original_not_found', 'derivative requires an existing original');

// --- Authorized access by access level ---
// RESTRICTED original: owner (has *) can, read-only member cannot, non-member cannot
check(CtDam::canAccess($A, 'owner@a', $oid) === true, 'owner accesses RESTRICTED asset');
check(CtDam::canAccess($A, 'ro@a', $oid) === false, 'read-only member cannot access RESTRICTED asset');
check(CtDam::canAccess($A, 'stranger@a', $oid) === false, 'non-member cannot access RESTRICTED asset');
// PUBLIC derivative: anyone
check(CtDam::canAccess($A, 'stranger@a', $der['id']) === true, 'anyone accesses a PUBLIC asset');
// INTERNAL: member yes, non-member no
CtDam::setAccessLevel($A, $der['id'], 'INTERNAL');
check(CtDam::canAccess($A, 'ro@a', $der['id']) === true, 'member accesses INTERNAL asset');
check(CtDam::canAccess($A, 'stranger@a', $der['id']) === false, 'non-member cannot access INTERNAL asset');

// --- Validation ---
check(CtDam::addOriginal($A, array('filename' => '', 'sha256' => 'x'))['error'] === 'missing_filename', 'missing filename rejected');
check(CtDam::addOriginal($A, array('filename' => 'x', 'sha256' => ''))['error'] === 'missing_sha256', 'missing sha256 rejected');
check(CtDam::addOriginal($A, array('filename' => 'x', 'sha256' => 'y', 'access_level' => 'NOPE'))['error'] === 'invalid_access_level', 'invalid access level rejected');

// --- Tenant scoping ---
check(CtDam::find(999999, $oid) === null, 'asset tenant-scoped');

// cleanup
mysqli_query($db, "DELETE FROM ct_dam_assets WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_organization_users WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "DAM TEST PASS\n" : "DAM TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
