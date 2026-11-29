<?php
/*
 * CulturaETS — cultural places test.
 * place CRUD, organization relationship, documents, accessibility basic.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtCulturalPlace.php');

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
$A = 990590;
$B = 990591;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_place_documents WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_cultural_places WHERE org_id = $o");
}

// --- CRUD + organization relationship + accessibility ---
$p = CtCulturalPlace::create($A, array('name' => 'Teatro Comunale', 'place_type' => 'teatro', 'relationship' => 'MANAGED', 'city' => 'Bari',
    'accessibility' => array('wheelchair' => true, 'tactile_path' => false, 'accessible_restroom' => true)));
check($p['ok'], 'place created');
$pid = $p['id'];
$row = CtCulturalPlace::find($A, $pid);
check($row['name'] === 'Teatro Comunale' && $row['relationship'] === 'MANAGED' && (int) $row['org_id'] === $A, 'place linked to organization with relationship type');
$acc = CtCulturalPlace::accessibility($A, $pid);
check($acc['wheelchair'] === true && $acc['tactile_path'] === false, 'accessibility flags stored/decoded');

// update
check(CtCulturalPlace::update($A, $pid, array('city' => 'Bari (BA)', 'accessibility' => array('wheelchair' => true, 'audio_guide' => true)))['ok'], 'place updated');
check(CtCulturalPlace::find($A, $pid)['city'] === 'Bari (BA)' && CtCulturalPlace::accessibility($A, $pid)['audio_guide'] === true, 'update persisted incl accessibility');

// --- Validation ---
check(CtCulturalPlace::create($A, array('name' => ''))['error'] === 'missing_name', 'missing name rejected');
check(CtCulturalPlace::create($A, array('name' => 'X', 'relationship' => 'NOPE'))['error'] === 'invalid_relationship', 'invalid relationship rejected');
check(CtCulturalPlace::create($A, array('name' => 'X', 'accessibility' => 'notarray'))['error'] === 'invalid_accessibility', 'invalid accessibility rejected');

// --- Documents ---
check(CtCulturalPlace::attachDocument($A, $pid, 9001, 'agibilita')['ok'], 'document attached to place');
check(CtCulturalPlace::attachDocument($A, $pid, 9002, 'planimetria')['ok'], 'second document attached');
check(count(CtCulturalPlace::documents($A, $pid)) === 2, 'place documents listed');
check(CtCulturalPlace::attachDocument($A, 999999, 9003)['error'] === 'place_not_found', 'cannot attach to a missing place');

// --- List ---
CtCulturalPlace::create($A, array('name' => 'Biblioteca'));
check(count(CtCulturalPlace::listForOrg($A)) === 2, 'places listed for org');

// --- Tenant scoping ---
check(CtCulturalPlace::find($B, $pid) === null, 'cannot read another tenant place');
check(CtCulturalPlace::documents($B, $pid) === array(), 'documents tenant-scoped');

// --- Delete (also removes its documents) ---
check(CtCulturalPlace::delete($A, $pid) === true && CtCulturalPlace::find($A, $pid) === null, 'place deleted');
check(CtCulturalPlace::documents($A, $pid) === array(), 'place documents removed with the place');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_place_documents WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_cultural_places WHERE org_id = $o");
}

echo ($failures === 0 ? "PLACE TEST PASS\n" : "PLACE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
