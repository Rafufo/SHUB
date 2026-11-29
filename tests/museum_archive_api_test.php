<?php
/*
 * CulturaETS — museum & archive API/public projection test.
 * rights/visibility respected, published records/assets only, pagination.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtMuseum.php');
require($M . '/CtDam.php');
require($M . '/CtRights.php');
require($M . '/CtArchive.php');
require($M . '/CtApi.php');
require($M . '/CtMuseumArchiveApi.php');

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
$CID = 99982;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_api_tokens', 'ct_rights', 'ct_dam_assets', 'ct_catalog_records', 'ct_collections', 'ct_archival_nodes', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Museo', $CID);
$Aid = $A;
CtEntitlement::grant($A, 'MUSEO');
$coll = CtMuseum::createCollection($A, array('name' => 'C'))['id'];
$pubRec = CtMuseum::addRecord($A, $coll, array('inventory_no' => 'INV-1', 'title' => 'Anfora'))['id'];
CtMuseum::publish($A, $pubRec);
$draftRec = CtMuseum::addRecord($A, $coll, array('inventory_no' => 'INV-2', 'title' => 'Bozza'))['id'];

// --- Museum public records: only PUBLISHED ---
$mr = CtMuseumArchiveApi::museumPublicRecords($A);
check($mr['ok'] && $mr['total'] === 1 && (int) $mr['items'][0]['id'] === $pubRec, 'public museum records returns only PUBLISHED');
check(strpos(json_encode($mr), 'Bozza') === false, 'draft record not exposed publicly');

// tenant sees all with scope
$tok = CtApi::issueToken($A, 'reader', array('museum.read'), 1000)['token'];
check(CtMuseumArchiveApi::museumRecords($tok)['total'] === 2, 'tenant museum records returns all statuses');
check(CtMuseumArchiveApi::museumRecords('bad')['error']['status'] === 401, 'tenant museum read requires a valid token');

// --- Assets: PUBLIC + rights permit ---
$assetPublicCleared = CtDam::addOriginal($A, array('filename' => 'ok.jpg', 'sha256' => str_repeat('a', 64), 'access_level' => 'PUBLIC'))['id'];
CtRights::grant($A, array('subject_type' => 'ASSET', 'subject_id' => $assetPublicCleared, 'rights_holder' => 'Museo', 'valid_from' => '2020-01-01', 'restrictions' => array('publication' => true)));
$assetPublicNoRights = CtDam::addOriginal($A, array('filename' => 'norights.jpg', 'sha256' => str_repeat('b', 64), 'access_level' => 'PUBLIC'))['id'];
// (no rights record -> publication gate closed)
$assetPublicRestricted = CtDam::addOriginal($A, array('filename' => 'restr.jpg', 'sha256' => str_repeat('c', 64), 'access_level' => 'PUBLIC'))['id'];
CtRights::grant($A, array('subject_type' => 'ASSET', 'subject_id' => $assetPublicRestricted, 'rights_holder' => 'X', 'valid_from' => '2020-01-01', 'restrictions' => array('publication' => false)));
$assetRestrictedAccess = CtDam::addOriginal($A, array('filename' => 'internal.jpg', 'sha256' => str_repeat('d', 64), 'access_level' => 'RESTRICTED'))['id'];
CtRights::grant($A, array('subject_type' => 'ASSET', 'subject_id' => $assetRestrictedAccess, 'rights_holder' => 'X', 'valid_from' => '2020-01-01', 'restrictions' => array('publication' => true)));

$assets = CtMuseumArchiveApi::museumPublicAssets($A);
$assetIds = array_map(function ($a) { return (int) $a['id']; }, $assets['items']);
check(in_array($assetPublicCleared, $assetIds, true), 'public+rights-cleared asset exposed');
check(!in_array($assetPublicNoRights, $assetIds, true), 'public asset without rights NOT exposed (rights respected)');
check(!in_array($assetPublicRestricted, $assetIds, true), 'public asset with publication-restricted rights NOT exposed');
check(!in_array($assetRestrictedAccess, $assetIds, true), 'RESTRICTED-access asset NOT exposed even if rights allow (visibility respected)');
check($assets['total'] === 1, 'only one asset passes both gates');

// --- Archive public nodes: visibility PUBLIC only ---
$fonds = CtArchive::createNode($A, array('level' => 'FONDS', 'title' => 'Fondo Pubblico', 'visibility' => 'PUBLIC'))['id'];
CtArchive::createNode($A, array('level' => 'SERIES', 'title' => 'Serie riservata', 'parent_id' => $fonds, 'visibility' => 'RESTRICTED'));
$an = CtMuseumArchiveApi::archivePublicNodes($A);
check($an['total'] === 1 && $an['items'][0]['title'] === 'Fondo Pubblico', 'archive public nodes returns only PUBLIC');
check(strpos(json_encode($an), 'riservata') === false, 'restricted archive node not exposed');

// --- Pagination ---
for ($i = 0; $i < 15; $i++) {
    $rid = CtMuseum::addRecord($A, $coll, array('inventory_no' => 'P-' . $i, 'title' => 'Pub ' . $i))['id'];
    CtMuseum::publish($A, $rid);
}
$page = CtMuseumArchiveApi::museumPublicRecords($A, array('per_page' => 10, 'page' => 1));
check($page['total'] === 16 && count($page['items']) === 10, 'museum public records paginated');

// cleanup
foreach (array('ct_api_tokens', 'ct_rights', 'ct_dam_assets', 'ct_catalog_records', 'ct_collections', 'ct_archival_nodes', 'ct_entitlements') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $Aid");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $Aid");

echo ($failures === 0 ? "MUSEUM/ARCHIVE API TEST PASS\n" : "MUSEUM/ARCHIVE API TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
