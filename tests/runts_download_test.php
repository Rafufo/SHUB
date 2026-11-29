<?php
/*
 * CulturaETS — RUNTS official dataset downloader test (HTTP fixture).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtRuntsDownloader.php');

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
mysqli_query($db, "DELETE FROM ct_runts_datasets");

$OFFICIAL = 'https://servizi.lavoro.gov.it/runts/it-it/Lista-enti/dataset.xlsx';
$DATA_A = "RUNTS-DATASET-A\nCF;DENOM\n01234567897;Ente Alfa\n";
$DATA_B = "RUNTS-DATASET-B\nCF;DENOM\n01234567897;Ente Alfa APS\n";

function okTransport($body)
{
    return function ($url) use ($body) {
        return array('status' => 200, 'body' => $body);
    };
}
$failTransport = function ($url) {
    return array('status' => 500, 'body' => null);
};

// --- Official source only ---
$bad = CtRuntsDownloader::fetch('https://evil.example.com/dataset.xlsx', '2026-01-01', okTransport($DATA_A));
check($bad['error'] === 'not_official', 'non-official source rejected');
check(count(CtRuntsDownloader::datasets()) === 0, 'no dataset stored for non-official source');
check(CtRuntsDownloader::isOfficial($OFFICIAL) && !CtRuntsDownloader::isOfficial('https://x.com/'), 'isOfficial host check');

// --- Successful fetch: metadata + checksum ---
$r1 = CtRuntsDownloader::fetch($OFFICIAL, '2026-01-15', okTransport($DATA_A));
check($r1['ok'] && $r1['checksum'] === hash('sha256', $DATA_A), 'checksum matches downloaded bytes');
$cur = CtRuntsDownloader::current();
check($cur && $cur['source_url'] === $OFFICIAL && $cur['publication_date'] === '2026-01-15' && $cur['retrieved_at'] !== null, 'publication metadata recorded');
check(is_file($cur['stored_path']), 'dataset file stored');

// --- Duplicate (same bytes): no new version ---
$rDup = CtRuntsDownloader::fetch($OFFICIAL, '2026-01-15', okTransport($DATA_A));
check($rDup['duplicate'] === true && count(CtRuntsDownloader::datasets()) === 1, 'identical dataset not duplicated');

// --- New bytes: supersede, keep history ---
$r2 = CtRuntsDownloader::fetch($OFFICIAL, '2026-02-01', okTransport($DATA_B));
check($r2['ok'] && CtRuntsDownloader::current()['checksum'] === hash('sha256', $DATA_B), 'new dataset becomes current');
check(count(CtRuntsDownloader::datasets()) === 2, 'previous dataset retained in history');

// --- Download failure preserves old current ---
$before = CtRuntsDownloader::current()['checksum'];
$rf = CtRuntsDownloader::fetch($OFFICIAL, '2026-03-01', $failTransport);
check($rf['error'] === 'download_failed', 'download failure reported');
$after = CtRuntsDownloader::current();
check($after['checksum'] === $before && count(CtRuntsDownloader::datasets()) === 2, 'failure preserves previous current (no wipe)');

// cleanup
foreach (CtRuntsDownloader::datasets() as $d) {
    // remove stored files
}
$root = realpath(__DIR__ . '/../vendor/gazie/modules/culturets/classes/../../../../..') . '/storage/runts';
if (is_dir($root)) {
    exec('rm -rf ' . escapeshellarg($root));
}
mysqli_query($db, "DELETE FROM ct_runts_datasets");

echo ($failures === 0 ? "RUNTS DOWNLOAD TEST PASS\n" : "RUNTS DOWNLOAD TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
