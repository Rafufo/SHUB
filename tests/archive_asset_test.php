<?php
/*
 * CulturaETS — archival digital representations (DAM reuse) test.
 * DAM reused, no duplicate binary store, access restrictions enforced.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtArchiveAsset.php');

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
$CID = 99997;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_archival_representations', 'ct_archival_nodes', 'ct_dam_assets', 'ct_organization_users') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Archivio', $CID);
CtMembership::addOwner($A, 'owner@a');
CtMembership::add($A, 'ro@a', 'READ_ONLY');

$node = CtArchive::createNode($A, array('level' => 'FONDS', 'title' => 'Fondo', 'visibility' => 'PUBLIC'))['id'];
$asset = CtDam::addOriginal($A, array('filename' => 'scan_master.tif', 'sha256' => str_repeat('a', 64), 'access_level' => 'RESTRICTED'))['id'];
$pubAsset = CtDam::addOriginal($A, array('filename' => 'scan_web.jpg', 'sha256' => str_repeat('b', 64), 'access_level' => 'PUBLIC'))['id'];

// --- Attach DAM asset as a representation (DAM reused) ---
$rep = CtArchiveAsset::attach($A, $node, $asset, 'MASTER');
check($rep['ok'], 'DAM asset attached as archival representation');
CtArchiveAsset::attach($A, $node, $pubAsset, 'ACCESS');
check(count(CtArchiveAsset::representations($A, $node)) === 2, 'representations listed with DAM metadata');
$reps = CtArchiveAsset::representations($A, $node);
check($reps[0]['filename'] === 'scan_master.tif', 'representation carries the DAM binary metadata (reused)');

// --- No duplicate binary store: representation table has no binary columns ---
$cols = array();
$res = mysqli_query($db, "SHOW COLUMNS FROM ct_archival_representations");
while ($res && ($c = mysqli_fetch_assoc($res))) {
    $cols[] = strtolower($c['Field']);
}
check(in_array('asset_id', $cols, true) && !in_array('sha256', $cols, true) && !in_array('filename', $cols, true), 'representations store only a DAM link (no duplicate binary store)');

// --- Validation ---
check(CtArchiveAsset::attach($A, 999999, $asset)['error'] === 'node_not_found', 'attach requires an existing node');
check(CtArchiveAsset::attach($A, $node, 999999)['error'] === 'asset_not_found', 'attach requires an existing DAM asset');
check(CtArchiveAsset::attach($A, $node, $asset, 'ZZ')['error'] === 'invalid_role', 'invalid role rejected');

// --- Access restrictions enforced (DAM level AND node visibility) ---
// PUBLIC node + RESTRICTED asset: owner (dam.restricted via *) can; read-only member cannot (DAM level)
check(CtArchiveAsset::canAccessRepresentation($A, 'owner@a', $node, $asset) === true, 'owner accesses RESTRICTED representation');
check(CtArchiveAsset::canAccessRepresentation($A, 'ro@a', $node, $asset) === false, 'read-only blocked by DAM access level');
// PUBLIC node + PUBLIC asset: anyone
check(CtArchiveAsset::canAccessRepresentation($A, 'stranger@a', $node, $pubAsset) === true, 'public representation accessible to anyone');

// Now make the node RESTRICTED: even the PUBLIC asset requires node visibility permission
CtArchive::createNode($A, array('level' => 'FONDS', 'title' => 'Riservato', 'visibility' => 'RESTRICTED'));
$rnode = CtArchive::children($A, null);
$restrictedNodeId = null;
foreach ($rnode as $n) {
    if ($n['title'] === 'Riservato') {
        $restrictedNodeId = (int) $n['id'];
    }
}
CtArchiveAsset::attach($A, $restrictedNodeId, $pubAsset, 'ACCESS');
check(CtArchiveAsset::canAccessRepresentation($A, 'stranger@a', $restrictedNodeId, $pubAsset) === false, 'restricted node blocks a public asset for non-members (node visibility enforced)');
check(CtArchiveAsset::canAccessRepresentation($A, 'owner@a', $restrictedNodeId, $pubAsset) === true, 'owner passes restricted node visibility');

// not a representation of the node
check(CtArchiveAsset::canAccessRepresentation($A, 'owner@a', $node, 999999) === false, 'non-linked asset is not accessible via the node');

// cleanup
foreach (array('ct_archival_representations', 'ct_archival_nodes', 'ct_dam_assets', 'ct_organization_users') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "ARCHIVE ASSET TEST PASS\n" : "ARCHIVE ASSET TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
