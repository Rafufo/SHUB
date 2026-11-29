<?php
/*
 * CulturaETS — archival hierarchy test.
 * hierarchy tenant-scoped, parent levels supported, cycle prevention, visibility field.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtArchive.php');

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
$A = 990670;
$B = 990671;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_archival_nodes WHERE org_id = $o");
}

// --- Hierarchy: fonds -> series -> file -> item + visibility ---
$fonds = CtArchive::createNode($A, array('level' => 'FONDS', 'title' => 'Fondo Storico', 'code' => 'FS', 'visibility' => 'PUBLIC'));
check($fonds['ok'], 'fonds created');
$fid = $fonds['id'];
check(CtArchive::find($A, $fid)['visibility'] === 'PUBLIC', 'visibility stored');
$series = CtArchive::createNode($A, array('level' => 'SERIES', 'title' => 'Corrispondenza', 'parent_id' => $fid));
check($series['ok'], 'series created under fonds');
$sid = $series['id'];
$sub = CtArchive::createNode($A, array('level' => 'SUBSERIES', 'title' => 'Lettere 1900', 'parent_id' => $sid));
$file = CtArchive::createNode($A, array('level' => 'FILE', 'title' => 'Fascicolo A', 'parent_id' => $sub['id']));
$item = CtArchive::createNode($A, array('level' => 'ITEM', 'title' => 'Lettera 1', 'parent_id' => $file['id'], 'visibility' => 'RESTRICTED'));
check($sub['ok'] && $file['ok'] && $item['ok'], 'subseries/file/item created down the hierarchy');

// --- Parent-level rules ---
check(CtArchive::createNode($A, array('level' => 'FONDS', 'title' => 'X', 'parent_id' => $fid))['error'] === 'fonds_must_be_root', 'fonds cannot have a parent');
check(CtArchive::createNode($A, array('level' => 'SERIES', 'title' => 'X'))['error'] === 'parent_required', 'non-fonds requires a parent');
check(CtArchive::createNode($A, array('level' => 'SERIES', 'title' => 'X', 'parent_id' => $item['id']))['error'] === 'invalid_parent_level', 'parent must be a higher level (series under item rejected)');
check(CtArchive::createNode($A, array('level' => 'FILE', 'title' => 'X', 'parent_id' => 999999))['error'] === 'parent_not_found', 'missing parent rejected');
check(CtArchive::createNode($A, array('level' => 'ZZ', 'title' => 'X'))['error'] === 'invalid_level', 'invalid level rejected');

// --- Path / children ---
$path = CtArchive::path($A, $item['id']);
$levels = array_map(function ($n) { return $n['level']; }, $path);
check($levels === array('FONDS', 'SERIES', 'SUBSERIES', 'FILE', 'ITEM'), 'ancestor path root-first spans the hierarchy');
check(count(CtArchive::children($A, $fid)) === 1, 'children listed');

// --- Move + cycle prevention ---
// move the file under the series directly (valid: SERIES rank < FILE rank)
check(CtArchive::moveNode($A, $file['id'], $sid)['ok'], 'file re-parented under series');
// cannot move series under its own descendant (file): blocked (level rule catches this cycle)
check(in_array(CtArchive::moveNode($A, $sid, $file['id'])['error'], array('cycle', 'invalid_parent_level'), true), 'cycle prevented (ancestor cannot become child of its descendant)');
// cannot move node under itself
check(CtArchive::moveNode($A, $sid, $sid)['error'] === 'cycle', 'node cannot be its own parent');
// cannot move fonds
check(CtArchive::moveNode($A, $fid, $sid)['error'] === 'fonds_must_be_root', 'fonds stays a root');

// --- Tenant scoping ---
check(CtArchive::find($B, $fid) === null, 'nodes tenant-scoped');
check(CtArchive::children($B, $fid) === array(), 'children tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_archival_nodes WHERE org_id = $o");
}

echo ($failures === 0 ? "ARCHIVE HIERARCHY TEST PASS\n" : "ARCHIVE HIERARCHY TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
