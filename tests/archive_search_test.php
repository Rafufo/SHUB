<?php
/*
 * CulturaETS — archive search/filter + public visibility projection test.
 * hierarchical search, date/producer/level filters, public excludes restricted records.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtArchive.php');
require($M . '/CtArchiveAuthority.php');
require($M . '/CtArchiveSearch.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}
function ids($rows)
{
    return array_map(function ($r) { return (int) $r['id']; }, $rows);
}

$db = CtDb::conn();
$A = 990690;
$B = 990691;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_archival_producer_links WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_archival_authorities WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_archival_nodes WHERE org_id = $o");
}

$fonds = CtArchive::createNode($A, array('level' => 'FONDS', 'title' => 'Fondo Comunale', 'code' => 'FC', 'visibility' => 'PUBLIC', 'date_start' => '1800-01-01', 'date_end' => '1950-12-31'))['id'];
$serCorr = CtArchive::createNode($A, array('level' => 'SERIES', 'title' => 'Corrispondenza', 'parent_id' => $fonds, 'visibility' => 'PUBLIC', 'date_start' => '1800-01-01', 'date_end' => '1900-12-31'))['id'];
$serPers = CtArchive::createNode($A, array('level' => 'SERIES', 'title' => 'Fascicoli personale', 'parent_id' => $fonds, 'visibility' => 'RESTRICTED', 'date_start' => '1900-01-01', 'date_end' => '1950-12-31'))['id'];
$fileA = CtArchive::createNode($A, array('level' => 'FILE', 'title' => 'Lettere 1850', 'parent_id' => $serCorr, 'visibility' => 'PUBLIC', 'date_start' => '1850-01-01', 'date_end' => '1850-12-31'))['id'];
// second fonds (separate tree)
$fonds2 = CtArchive::createNode($A, array('level' => 'FONDS', 'title' => 'Fondo Privato', 'visibility' => 'INTERNAL'))['id'];

// producer
$auth = CtArchiveAuthority::createAuthority($A, array('name' => 'Comune', 'authority_type' => 'CORPORATE'))['id'];
CtArchiveAuthority::linkProducer($A, $fonds, $auth, array('effective_from' => '1800-01-01'));

// --- Level filter ---
check(ids(CtArchiveSearch::search($A, array('level' => 'SERIES'))) === array($serCorr, $serPers), 'level filter returns series');

// --- Text filter ---
check(ids(CtArchiveSearch::search($A, array('q' => 'personale'))) === array($serPers), 'text search matches title');
check(ids(CtArchiveSearch::search($A, array('q' => 'FC'))) === array($fonds), 'text search matches code');

// --- Hierarchical: descendants of the fonds ---
$desc = ids(CtArchiveSearch::search($A, array('ancestor_id' => $fonds)));
sort($desc);
$expected = array($serCorr, $serPers, $fileA);
sort($expected);
check($desc === $expected, 'hierarchical search returns all descendants of the fonds (excludes other tree)');
check(!in_array($fonds2, $desc, true), 'other tree excluded from descendant search');

// --- Date filter (overlap) ---
$in1850s = ids(CtArchiveSearch::search($A, array('date_from' => '1850-01-01', 'date_to' => '1855-12-31')));
check(in_array($fonds, $in1850s, true) && in_array($serCorr, $in1850s, true) && in_array($fileA, $in1850s, true), 'date range overlaps fonds/corrispondenza/lettere');
check(!in_array($serPers, $in1850s, true), 'date range excludes 1900-1950 series');

// --- Producer filter ---
check(ids(CtArchiveSearch::search($A, array('producer_authority_id' => $auth))) === array($fonds), 'producer filter returns nodes with that producer');

// --- Public projection excludes restricted/internal ---
$pub = ids(CtArchiveSearch::publicSearch($A));
check(in_array($fonds, $pub, true) && in_array($serCorr, $pub, true) && in_array($fileA, $pub, true), 'public projection includes PUBLIC nodes');
check(!in_array($serPers, $pub, true), 'public projection excludes RESTRICTED node');
check(!in_array($fonds2, $pub, true), 'public projection excludes INTERNAL node');
// public + text still restricted
check(CtArchiveSearch::publicSearch($A, array('q' => 'personale')) === array(), 'restricted node never surfaces in public search');

// --- Tenant scoping ---
check(CtArchiveSearch::search($B, array('level' => 'FONDS')) === array(), 'search tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_archival_producer_links WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_archival_authorities WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_archival_nodes WHERE org_id = $o");
}

echo ($failures === 0 ? "ARCHIVE SEARCH TEST PASS\n" : "ARCHIVE SEARCH TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
