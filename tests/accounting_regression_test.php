<?php
/*
 * CulturaETS — Gate 3 accounting/document regression suite (ACCEPTANCE_GATES.md, TEST_MATRIX.md).
 * Re-runs the accounting/document subset and asserts the "no duplicate posting" invariant:
 * every commercial-document / accounting adapter delegates posting to GAzie's single ledger and
 * keeps no parallel document/ledger store.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtCommercialDocs.php');
require($M . '/CtAccounting.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

// --- Gate 3 accounting/document subset must be green ---
$subset = array(
    'anagrafica_smoke_test.php',
    'product_service_smoke_test.php',
    'document_flow_test.php',
    'accounting_smoke_test.php',
    'ledger_master_test.php',
    'report_smoke_test.php',
);
$php = PHP_BINARY;
foreach ($subset as $t) {
    $path = __DIR__ . '/' . $t;
    $out = array();
    $code = 1;
    exec(escapeshellarg($php) . ' ' . escapeshellarg($path) . ' 2>&1', $out, $code);
    $tail = trim(implode("\n", array_slice($out, -1)));
    check($code === 0 && strpos($tail, 'PASS') !== false, "subset green: $t ($tail)");
}

// --- No duplicate posting introduced: adapters cannot post; single GAzie ledger ---
check(method_exists('CtCommercialDocs', 'post') === false, 'CtCommercialDocs exposes no posting writer');
check(CtCommercialDocs::hasLocalDocs() === false, 'no local commercial-document/posting tables');
check(method_exists('CtAccounting', 'post') === false, 'CtAccounting exposes no posting writer');
check(CtAccounting::hasSecondLedger() === false, 'no second accounting ledger');
check(CtAccounting::reusesGazieLedger() === true, 'posting/quadrature delegated to GAzie');

// fiscal documents are still classified as posting to the single GAzie ledger (not to a CulturaETS one)
check(CtCommercialDocs::postsToFiscal('fattura') === true && CtCommercialDocs::postsToFiscal('nota_credito') === true, 'fiscal docs post via GAzie only');
check(CtCommercialDocs::postsToFiscal('proforma') === false, 'proforma remains non-fiscal (no posting)');

echo ($failures === 0 ? "ACCOUNTING REGRESSION TEST PASS\n" : "ACCOUNTING REGRESSION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
