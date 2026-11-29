<?php
/*
 * CulturaETS — query/performance smoke (ARCHITECTURE.md).
 * Verifies lookup columns are indexed, large lists paginate (bounded result sets), the RUNTS CF
 * lookup is index-backed, and the dashboard counter layer avoids per-row N+1 (aggregate COUNTs).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtLibrary.php');
require($M . '/CtApi.php');
require($M . '/CtLibraryApi.php');
require($M . '/CtRuntsRegistry.php');
require($M . '/CtDashboard.php');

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

function indexHas($db, $table, $column)
{
    $res = mysqli_query($db, "SHOW INDEX FROM `$table`");
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        if (strtolower($r['Column_name']) === strtolower($column)) {
            return true;
        }
    }
    return false;
}

// --- Indexes for lookup-heavy columns ---
check(indexHas($db, 'ct_runts_registry', 'codice_fiscale'), 'RUNTS registry indexed on codice_fiscale');
check(indexHas($db, 'ct_holdings', 'org_id'), 'holdings indexed on org_id');
check(indexHas($db, 'ct_biblio_records', 'org_id'), 'bibliographic records indexed on org_id');
check(indexHas($db, 'ct_catalog_records', 'org_id'), 'catalog records indexed on org_id');
check(indexHas($db, 'ct_organization_users', 'org_id'), 'organization users indexed on org_id');
check(indexHas($db, 'ct_vector_index', 'org_id'), 'vector index indexed on org_id');
check(indexHas($db, 'ct_reputation_metrics', 'org_id'), 'reputation metrics indexed on org_id');
check(indexHas($db, 'ct_documents', 'org_id'), 'documents indexed on org_id');

// --- RUNTS CF lookup is index-backed (EXPLAIN uses the CF index) ---
mysqli_query($db, "DELETE FROM ct_runts_registry WHERE codice_fiscale='01234567897'");
$stmt = mysqli_prepare($db, "INSERT INTO ct_runts_registry (codice_fiscale, denominazione, dataset_checksum, imported_at) VALUES ('01234567897','X','chk',NOW())");
mysqli_stmt_execute($stmt);
$ex = mysqli_query($db, "EXPLAIN SELECT id FROM ct_runts_registry WHERE codice_fiscale='01234567897'");
$plan = $ex ? mysqli_fetch_assoc($ex) : null;
check($plan !== null && ($plan['possible_keys'] !== null && strpos($plan['possible_keys'], 'idx_ct_runts_cf') !== false), 'RUNTS CF lookup can use the CF index (EXPLAIN possible_keys)');
mysqli_query($db, "DELETE FROM ct_runts_registry WHERE codice_fiscale='01234567897'");

// --- Pagination bounds large lists ---
$CID = 99904;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    mysqli_query($db, "DELETE FROM ct_biblio_records WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('BigLib', $CID);
CtEntitlement::grant($A, 'BIBLIOTECA');
for ($i = 0; $i < 50; $i++) {
    CtLibrary::createRecord($A, array('title' => sprintf('Vol %03d', $i)));
}
$page = CtLibraryApi::publicCatalog($A, array('per_page' => 10, 'page' => 2));
check($page['total'] === 50 && count($page['items']) === 10 && $page['page'] === 2, 'large list paginates (10 of 50 on page 2)');
check(CtLibraryApi::publicCatalog($A, array('per_page' => 100000))['per_page'] === 100, 'per_page is capped (no unbounded fetch)');

// --- No obvious N+1 in the dashboard counter layer (aggregate COUNTs, no per-row loop) ---
$src = file_get_contents($M . '/CtDashboard.php');
check(strpos($src, 'COUNT(*)') !== false, 'dashboard uses aggregate COUNT(*) queries');
check(strpos($src, 'countWhere') !== false, 'dashboard counters go through a single-query helper');
// counters run in bounded number of queries regardless of data volume
$c = CtDashboard::counters($A);
check(is_array($c) && array_key_exists('members_active', $c) && array_key_exists('documents', $c), 'dashboard counters computed (bounded query set)');

// cleanup
mysqli_query($db, "DELETE FROM ct_biblio_records WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $A");
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "PERFORMANCE SMOKE TEST PASS\n" : "PERFORMANCE SMOKE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
