<?php
/*
 * CulturaETS — rights/licensing test.
 * rights holder/license/dates/restrictions/source doc, publication gate.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtRights.php');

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
$A = 990660;
$B = 990661;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_rights WHERE org_id = $o");
}

// --- Grant rights with holder/license/dates/restrictions/source doc ---
$g = CtRights::grant($A, array('subject_type' => 'ASSET', 'subject_id' => 100, 'rights_holder' => 'Museo', 'license' => 'CC-BY', 'valid_from' => '2025-01-01', 'valid_to' => '2025-12-31', 'restrictions' => array('commercial' => false, 'publication' => true), 'source_document_version_id' => 9301));
check($g['ok'], 'rights granted');
$r = CtRights::rightsFor($A, 'ASSET', 100)[0];
check($r['rights_holder'] === 'Museo' && $r['license'] === 'CC-BY', 'holder + license stored');
check($r['valid_from'] === '2025-01-01' && $r['valid_to'] === '2025-12-31' && (int) $r['source_document_version_id'] === 9301, 'dates + source document stored');

// --- Validation ---
check(CtRights::grant($A, array('subject_type' => 'X', 'subject_id' => 1, 'rights_holder' => 'H'))['error'] === 'invalid_subject_type', 'invalid subject type rejected');
check(CtRights::grant($A, array('subject_type' => 'ASSET', 'subject_id' => 0, 'rights_holder' => 'H'))['error'] === 'invalid_subject_id', 'invalid subject id rejected');
check(CtRights::grant($A, array('subject_type' => 'ASSET', 'subject_id' => 1, 'rights_holder' => ''))['error'] === 'missing_rights_holder', 'missing holder rejected');
check(CtRights::grant($A, array('subject_type' => 'ASSET', 'subject_id' => 1, 'rights_holder' => 'H', 'valid_from' => '2025-05-01', 'valid_to' => '2025-01-01'))['error'] === 'invalid_period', 'end-before-start rejected');

// --- Publication gate ---
// valid rights, publication allowed -> publishable in range
check(CtRights::canPublish($A, 'ASSET', 100, '2025-06-01')['allowed'] === true, 'publishable with valid rights and publication allowed');
// out of validity -> not publishable
$out = CtRights::canPublish($A, 'ASSET', 100, '2026-06-01');
check($out['allowed'] === false && $out['reason'] === 'no_valid_rights', 'not publishable outside validity window');
// no rights at all -> default closed
$none = CtRights::canPublish($A, 'ASSET', 999, '2025-06-01');
check($none['allowed'] === false && $none['reason'] === 'no_valid_rights', 'default-closed: no rights -> no publication');
// explicit publication restriction blocks
CtRights::grant($A, array('subject_type' => 'RECORD', 'subject_id' => 200, 'rights_holder' => 'Autore', 'valid_from' => '2025-01-01', 'restrictions' => array('publication' => false)));
$blocked = CtRights::canPublish($A, 'RECORD', 200, '2025-06-01');
check($blocked['allowed'] === false && $blocked['reason'] === 'publication_restricted', 'explicit publication restriction blocks the gate');
// rights with no restriction key -> publication allowed
CtRights::grant($A, array('subject_type' => 'RECORD', 'subject_id' => 300, 'rights_holder' => 'X', 'valid_from' => '2025-01-01'));
check(CtRights::canPublish($A, 'RECORD', 300, '2025-06-01')['allowed'] === true, 'rights without restriction key allow publication');

// --- Tenant scoping ---
check(CtRights::rightsFor($B, 'ASSET', 100) === array(), 'rights tenant-scoped');
check(CtRights::canPublish($B, 'ASSET', 100, '2025-06-01')['allowed'] === false, 'publication gate tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_rights WHERE org_id = $o");
}

echo ($failures === 0 ? "RIGHTS TEST PASS\n" : "RIGHTS TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
