<?php
/*
 * CulturaETS — Z39.50/SBN adapter test (fixture transport).
 * search ISBN/title/author, timeout/error handling, raw result retained, no fake data.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtZ3950.php');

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
$A = 990700;
$B = 990701;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_z3950_searches WHERE org_id = $o");
}

// Fixture transports emulating an SBN Z39.50 endpoint.
$okTransport = function ($type, $value, $timeout) {
    return array('status' => 'ok', 'raw' => "<record>MARC for $type=$value</record>", 'records' => array(
        array('title' => 'Storia di Bari', 'isbn' => '9788842012345', 'author' => 'Rossi'),
        array('title' => 'Storia di Bari (rist.)', 'isbn' => '9788842099999', 'author' => 'Rossi'),
    ));
};
$emptyTransport = function ($type, $value, $timeout) {
    return array('status' => 'ok', 'raw' => '<records/>', 'records' => array());
};
$timeoutTransport = function ($type, $value, $timeout) {
    return array('status' => 'timeout', 'raw' => null);
};
$errorTransport = function ($type, $value, $timeout) {
    return array('status' => 'error', 'raw' => '<diagnostic>server error</diagnostic>');
};

// --- Search by ISBN/title/author ---
$r = CtZ3950::search($A, 'ISBN', '9788842012345', $okTransport, array('endpoint' => 'sbn.example:210'));
check($r['ok'] && count($r['records']) === 2, 'ISBN search returns records');
check($r['records'][0]['title'] === 'Storia di Bari', 'record fields returned as provided');
check(CtZ3950::search($A, 'TITLE', 'Storia di Bari', $okTransport)['ok'], 'title search works');
check(CtZ3950::search($A, 'AUTHOR', 'Rossi', $okTransport)['ok'], 'author search works');

// --- Raw result retained ---
$stored = CtZ3950::getSearch($A, $r['search_id']);
check($stored !== null && strpos($stored['raw_response'], 'MARC for ISBN=9788842012345') !== false, 'raw response retained for the search');
check((int) $stored['result_count'] === 2 && $stored['status'] === 'ok', 'result count + status stored');

// --- Empty result (no fake data) ---
$empty = CtZ3950::search($A, 'ISBN', '0000000000000', $emptyTransport);
check($empty['ok'] && $empty['records'] === array(), 'empty result set is empty (no fabricated records)');

// --- Timeout handling ---
$to = CtZ3950::search($A, 'TITLE', 'x', $timeoutTransport);
check($to['ok'] === false && $to['status'] === 'timeout' && $to['records'] === array(), 'timeout reported, no records fabricated');
check(CtZ3950::getSearch($A, $to['search_id'])['status'] === 'timeout', 'timeout attempt retained');

// --- Error handling (raw diagnostic retained) ---
$er = CtZ3950::search($A, 'TITLE', 'x', $errorTransport);
check($er['ok'] === false && $er['error'] === 'error' && $er['records'] === array(), 'error reported with no records');
check(strpos(CtZ3950::getSearch($A, $er['search_id'])['raw_response'], 'server error') !== false, 'error diagnostic raw retained');

// --- No transport configured: explicit failure, never fake ---
$nt = CtZ3950::search($A, 'ISBN', '9788842012345', null);
check($nt['ok'] === false && $nt['error'] === 'no_transport' && $nt['records'] === array(), 'no transport -> explicit failure, no fake data');

// --- Validation ---
check(CtZ3950::search($A, 'ZZ', 'x', $okTransport)['error'] === 'invalid_query_type', 'invalid query type rejected');
check(CtZ3950::search($A, 'ISBN', '', $okTransport)['error'] === 'empty_query', 'empty query rejected');

// --- Tenant scoping ---
check(CtZ3950::getSearch($B, $r['search_id']) === null, 'searches tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_z3950_searches WHERE org_id = $o");
}

echo ($failures === 0 ? "Z3950 TEST PASS\n" : "Z3950 TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
