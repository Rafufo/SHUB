<?php
/*
 * CulturaETS — RUNTS lookup by CF (onboarding / organization profile).
 * normalized CF lookup, 0/1/multi result handled, data proposed not committed, source date visible.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtRuntsLookup.php');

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
mysqli_query($db, "DELETE FROM ct_runts_registry");
mysqli_query($db, "DELETE FROM ct_runts_datasets");

$CHK = str_repeat('a', 64);
mysqli_query($db, "INSERT INTO ct_runts_datasets (source_url, publication_date, retrieved_at, checksum, stored_path, status, created_at) VALUES ('https://servizi.lavoro.gov.it/runts/ds.xlsx','2026-02-01',NOW(),'$CHK','/x','current',NOW())");

function seed($db, $cf, $denom, $sez, $chk)
{
    $stmt = mysqli_prepare($db, "INSERT INTO ct_runts_registry (codice_fiscale, denominazione, sezione, numero_repertorio, data_iscrizione, dataset_checksum, imported_at) VALUES (?,?,?,?,?,?,NOW())");
    $rep = 'REP';
    $di = '2023-01-01';
    mysqli_stmt_bind_param($stmt, 'ssssss', $cf, $denom, $sez, $rep, $di, $chk);
    mysqli_stmt_execute($stmt);
}
seed($db, '01234567897', 'Ente Alfa APS', 'APS', $CHK);        // unique
seed($db, '93012340982', 'Ente Beta ODV', 'ODV', $CHK);        // ambiguous #1
seed($db, '93012340982', 'Ente Beta Onlus', 'RETI', $CHK);     // ambiguous #2

$countBefore = CtRuntsRegistry::count();

// --- Normalized CF lookup: separators/case ignored, unique match ---
$u = CtRuntsLookup::byCf(' 0123-4567.897 ');
check($u['status'] === 'unique' && $u['cf'] === '01234567897', 'normalized CF lookup finds unique match');
check($u['count'] === 1 && $u['proposal'] !== null, 'unique returns a single proposal');
check($u['proposal']['denominazione'] === 'Ente Alfa APS', 'proposal carries ente data');

// --- Source date visible ---
check($u['source'] !== null && $u['source']['publication_date'] === '2026-02-01' && $u['source']['retrieved_at'] !== null, 'source publication date visible');

// --- Proposed, not silently committed: only reads, registry unchanged ---
check(CtRuntsRegistry::count() === $countBefore, 'lookup does not mutate the registry (no silent commit)');

// --- Zero results ---
$z = CtRuntsLookup::byCf('99999999999');
check($z['status'] === 'not_found' && $z['count'] === 0 && $z['proposal'] === null, 'zero result handled (not_found, no proposal)');

// --- Multiple results -> ambiguous, requires review, no auto proposal ---
$a = CtRuntsLookup::byCf('93012340982');
check($a['status'] === 'ambiguous' && $a['count'] === 2 && $a['proposal'] === null, 'multi result handled (ambiguous, no auto proposal)');
check($a['source'] !== null && $a['source']['publication_date'] === '2026-02-01', 'source date visible for ambiguous result too');

// --- Invalid CF ---
$iv = CtRuntsLookup::byCf('   ');
check($iv['status'] === 'invalid_cf', 'empty CF rejected');

// cleanup
mysqli_query($db, "DELETE FROM ct_runts_registry");
mysqli_query($db, "DELETE FROM ct_runts_datasets");

echo ($failures === 0 ? "RUNTS LOOKUP TEST PASS\n" : "RUNTS LOOKUP TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
