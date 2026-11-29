<?php
/*
 * CulturaETS — ETS reporting schema + account mapping test.
 * ledger remains source, mapping validated, unmapped accounts flagged, schema versioned.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtEtsReporting.php');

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
$A = 990540;
$B = 990541;
mysqli_query($db, "DELETE FROM ct_ets_report_schemas WHERE code LIKE 'TEST_%'");
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_ets_account_mappings WHERE org_id = $o");
}

// --- Versioned schema ---
$s1 = CtEtsReporting::registerSchema(array('code' => 'TEST_RENDICONTO', 'version' => 1, 'title' => 'Rendiconto', 'lines' => array(
    array('line_code' => 'A1', 'label' => 'Proventi attività', 'section' => 'entrate'),
    array('line_code' => 'B1', 'label' => 'Oneri attività', 'section' => 'uscite'),
)));
check($s1['ok'], 'schema v1 registered');
$s2 = CtEtsReporting::registerSchema(array('code' => 'TEST_RENDICONTO', 'version' => 2, 'lines' => array(
    array('line_code' => 'A1', 'label' => 'Proventi', 'section' => 'entrate'),
    array('line_code' => 'C1', 'label' => 'Nuova voce', 'section' => 'entrate'),
)));
check($s2['ok'], 'schema v2 registered');
check((int) CtEtsReporting::latestSchema('TEST_RENDICONTO')['version'] === 2, 'latest schema is v2');
check(count(CtEtsReporting::schema('TEST_RENDICONTO', 1)['lines']) === 2, 'schema v1 lines retained');

// --- Schema validation ---
check(CtEtsReporting::registerSchema(array('code' => 'TEST_X', 'lines' => array()))['error'] === 'missing_lines', 'schema requires lines');
check(CtEtsReporting::registerSchema(array('code' => 'TEST_X', 'lines' => array(array('line_code' => 'A'), array('line_code' => 'A'))))['error'] === 'duplicate_line_code', 'duplicate line codes rejected');
check(CtEtsReporting::registerSchema(array('code' => 'TEST_RENDICONTO', 'version' => 1, 'lines' => array(array('line_code' => 'A1'))))['error'] === 'db_failed', 'duplicate schema version rejected');

// --- Mapping validated against the schema ---
check(CtEtsReporting::mapAccount($A, 'TEST_RENDICONTO', 1, 1010, 'A1')['ok'], 'account mapped to a valid line');
check(CtEtsReporting::mapAccount($A, 'TEST_RENDICONTO', 1, 2010, 'ZZZ')['error'] === 'unknown_line', 'mapping to an unknown line rejected');
check(CtEtsReporting::mapAccount($A, 'TEST_RENDICONTO', 9, 1010, 'A1')['error'] === 'schema_not_found', 'mapping against a missing schema version rejected');
check(CtEtsReporting::lineFor($A, 'TEST_RENDICONTO', 1, 1010) === 'A1', 'mapping resolves account -> line');

// remap (upsert)
CtEtsReporting::mapAccount($A, 'TEST_RENDICONTO', 1, 1010, 'B1');
check(CtEtsReporting::lineFor($A, 'TEST_RENDICONTO', 1, 1010) === 'B1', 'account remapped (upsert)');

// --- Unmapped accounts flagged ---
CtEtsReporting::mapAccount($A, 'TEST_RENDICONTO', 1, 2010, 'B1');
$ledgerAccounts = array(1010, 2010, 3030, 4040); // 3030,4040 have no mapping
$unmapped = CtEtsReporting::unmappedAccounts($A, 'TEST_RENDICONTO', 1, $ledgerAccounts);
sort($unmapped);
check($unmapped === array(3030, 4040), 'ledger accounts without a mapping are flagged');
$val = CtEtsReporting::validateMapping($A, 'TEST_RENDICONTO', 1, $ledgerAccounts);
check($val['ok'] === false && $val['unmapped'] === array(3030, 4040), 'validation reports unmapped accounts');
// map the rest -> valid
CtEtsReporting::mapAccount($A, 'TEST_RENDICONTO', 1, 3030, 'A1');
CtEtsReporting::mapAccount($A, 'TEST_RENDICONTO', 1, 4040, 'A1');
$val2 = CtEtsReporting::validateMapping($A, 'TEST_RENDICONTO', 1, $ledgerAccounts);
check($val2['ok'] === true && $val2['unmapped'] === array(), 'mapping valid once all accounts are mapped');

// --- Ledger remains source: mapping stores NO amounts ---
$cols = array();
$res = mysqli_query($db, "SHOW COLUMNS FROM ct_ets_account_mappings");
while ($res && ($c = mysqli_fetch_assoc($res))) {
    $cols[] = strtolower($c['Field']);
}
check(!in_array('amount', $cols, true) && !in_array('balance', $cols, true) && !in_array('value', $cols, true), 'mapping table stores no amounts (ledger stays the source)');

// --- Tenant scoping ---
check(CtEtsReporting::lineFor($B, 'TEST_RENDICONTO', 1, 1010) === null, 'mapping is tenant-scoped');
check(CtEtsReporting::unmappedAccounts($B, 'TEST_RENDICONTO', 1, array(1010)) === array(1010), 'other tenant sees its own accounts as unmapped');

// cleanup
mysqli_query($db, "DELETE FROM ct_ets_report_schemas WHERE code LIKE 'TEST_%'");
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_ets_account_mappings WHERE org_id = $o");
}

echo ($failures === 0 ? "MAPPING TEST PASS\n" : "MAPPING TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
