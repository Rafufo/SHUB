<?php
/*
 * CulturaETS — RUNTS organization snapshot + change timeline test.
 * snapshot retained by observation, changes detected, current default latest, timeline audited.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtRuntsSnapshot.php');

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
$ORG = 990260;
$CF = '01234567897';
foreach (array('ct_runts_snapshots', 'ct_timeline_events', 'ct_audit_log') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $ORG");
}
mysqli_query($db, "DELETE FROM ct_runts_registry");
mysqli_query($db, "DELETE FROM ct_runts_datasets");

$CHK = str_repeat('b', 64);
mysqli_query($db, "INSERT INTO ct_runts_datasets (source_url, publication_date, retrieved_at, checksum, stored_path, status, created_at) VALUES ('https://servizi.lavoro.gov.it/runts/ds.xlsx','2026-02-01',NOW(),'$CHK','/x','current',NOW())");

function reg($db, $cf, $denom, $sez, $chk)
{
    mysqli_query($db, "DELETE FROM ct_runts_registry");
    $stmt = mysqli_prepare($db, "INSERT INTO ct_runts_registry (codice_fiscale, denominazione, sezione, numero_repertorio, data_iscrizione, dataset_checksum, imported_at) VALUES (?,?,?,?,?,?,NOW())");
    $rep = 'REP-1';
    $di = '2023-01-01';
    mysqli_stmt_bind_param($stmt, 'ssssss', $cf, $denom, $sez, $rep, $di, $chk);
    mysqli_stmt_execute($stmt);
}

function tlCount($db, $org)
{
    $r = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_timeline_events WHERE org_id = $org"));
    return (int) $r[0];
}
function auditCount($db, $org)
{
    $r = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_audit_log WHERE org_id = $org AND action='runts.snapshot'"));
    return (int) $r[0];
}

// --- First observation: snapshot created, becomes current, timeline for present fields ---
reg($db, $CF, 'Ente Alfa', 'APS', $CHK);
$o1 = CtRuntsSnapshot::observe($ORG, $CF, 'system@runts');
check($o1['ok'] && $o1['snapshot_id'] > 0, 'first observation records a snapshot');
check(CtRuntsSnapshot::count($ORG) === 1, 'snapshot retained by observation');
$cur = CtRuntsSnapshot::current($ORG);
check($cur && $cur['denomination'] === 'Ente Alfa' && (int) $cur['id'] === $o1['snapshot_id'], 'current defaults to latest snapshot');
check($cur['source_publication_date'] === '2026-02-01', 'snapshot records source publication date');
check(in_array('denomination', $o1['changed'], true) && tlCount($db, $ORG) >= 1, 'first observation generates timeline events');
check(auditCount($db, $ORG) === 1, 'observation audited');

// --- Re-observe identical data: retained, but no change detected, no new timeline event ---
$tlBefore = tlCount($db, $ORG);
$o2 = CtRuntsSnapshot::observe($ORG, $CF, 'system@runts');
check($o2['ok'] && $o2['status'] === 'unchanged' && empty($o2['changed']), 'no change detected on identical re-observation');
check(CtRuntsSnapshot::count($ORG) === 2, 'observation still retained (history grows)');
check(tlCount($db, $ORG) === $tlBefore, 'no timeline event when nothing changed');
check(auditCount($db, $ORG) === 2, 'every observation audited');
check((int) CtRuntsSnapshot::current($ORG)['id'] === $o2['snapshot_id'], 'current is the latest observation');

// --- Registry changes (denomination + section) -> change detected + timeline ---
reg($db, $CF, 'Ente Alfa APS', 'RETI', $CHK);
$tlBefore = tlCount($db, $ORG);
$o3 = CtRuntsSnapshot::observe($ORG, $CF, 'system@runts');
check($o3['status'] === 'changed', 'change detected when registry data changes');
sort($o3['changed']);
check($o3['changed'] === array('denomination', 'section'), 'changed fields identified (denomination, section)');
check(tlCount($db, $ORG) === $tlBefore + 2, 'one timeline event per changed field');
$ev = mysqli_fetch_assoc(mysqli_query($db, "SELECT field, old_value, new_value FROM ct_timeline_events WHERE org_id = $ORG ORDER BY id DESC LIMIT 1"));
check($ev['new_value'] !== $ev['old_value'], 'timeline event carries old->new');

// --- not_found: no snapshot fabricated ---
$o4 = CtRuntsSnapshot::observe($ORG, '99999999999', 'system@runts');
check($o4['ok'] === false && $o4['status'] === 'not_found' && CtRuntsSnapshot::count($ORG) === 3, 'not_found does not fabricate a snapshot');

// cleanup
foreach (array('ct_runts_snapshots', 'ct_timeline_events', 'ct_audit_log') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $ORG");
}
mysqli_query($db, "DELETE FROM ct_runts_registry");
mysqli_query($db, "DELETE FROM ct_runts_datasets");

echo ($failures === 0 ? "RUNTS SNAPSHOT TEST PASS\n" : "RUNTS SNAPSHOT TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
