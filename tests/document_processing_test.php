<?php
/*
 * CulturaETS — document processing job test: digital bypass, scanned OCR path, failure retry.
 * Uses a fake OCR provider (no PaddleOCR / no network).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtDocument.php');
require($M . '/CtDocumentProcessor.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}
function tmp($c)
{
    $p = tempnam(sys_get_temp_dir(), 'ctp') . '.pdf';
    file_put_contents($p, $c);
    return $p;
}

/** Fake OCR provider for tests. */
class FakeOcr implements CtOcrProviderInterface
{
    public $calls = 0;
    private $mode;
    private $failsLeft;
    public function __construct($mode = 'text', $failsLeft = 0)
    {
        $this->mode = $mode;
        $this->failsLeft = $failsLeft;
    }
    public function health()
    {
        return array('ok' => true, 'status' => 'ok', 'engine' => 'fake');
    }
    public function ocrImage($bytes)
    {
        $this->calls++;
        if ($this->mode === 'boom') {
            return array('ok' => false, 'error' => 'should_not_be_called', 'engine' => null, 'pages' => array());
        }
        if ($this->failsLeft > 0) {
            $this->failsLeft--;
            return array('ok' => false, 'error' => 'ocr_failed', 'engine' => null, 'pages' => array());
        }
        return array('ok' => true, 'error' => null, 'engine' => 'fake', 'pages' => array(
            array('page' => 1, 'text' => 'SCANNED TEXT statuto ente'),
        ));
    }
}

$textPdf = "%PDF-1.4\n3 0 obj<</Type/Page>>endobj\n4 0 obj<</Length 50>>\nstream\nBT /F1 12 Tf 72 700 Td (Statuto digitale con testo) Tj ET\nendstream\nendobj\n%%EOF\n";
$imgPdf = "%PDF-1.4\n3 0 obj<</Type/Page>>endobj\n4 0 obj<</Length 20>>\nstream\n\x89\x01 raw bytes only\nendstream\nendobj\n%%EOF\n";

$db = CtDb::conn();
$CID = 990120;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    foreach (array('ct_document_text', 'ct_document_versions', 'ct_documents') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = " . (int) $o['id']);
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Proc Org', $CID);

// --- Digital bypass: OCR must NOT be called ---
$d = CtDocument::upload($org, 'statuto', tmp($textPdf), 's.pdf', 'u');
$boom = new FakeOcr('boom');
$r = CtDocumentProcessor::process($org, $d['version_id'], $boom);
check($r['ok'] && $r['status'] === 'ready' && $r['ocr_used'] === false, 'digital PDF -> ready without OCR');
check($boom->calls === 0, 'OCR not invoked for digital PDF (bypass)');
$txt = mysqli_fetch_row(mysqli_query($db, "SELECT text FROM ct_document_text WHERE version_id = " . (int) $d['version_id'] . " ORDER BY page_no LIMIT 1"))[0];
check(strpos($txt, 'Statuto digitale') !== false, 'text-layer text stored (no OCR)');

// --- Scanned path: OCR invoked, result stored tenant/version scoped ---
$s = CtDocument::upload($org, 'scan', tmp($imgPdf), 'scan.pdf', 'u');
$ok = new FakeOcr('text');
$r2 = CtDocumentProcessor::process($org, $s['version_id'], $ok);
check($r2['ok'] && $r2['status'] === 'ready' && $r2['ocr_used'] === true, 'scanned PDF -> ready via OCR');
check($ok->calls === 1, 'OCR invoked once for scanned PDF');
$row = mysqli_fetch_assoc(mysqli_query($db, "SELECT org_id, text FROM ct_document_text WHERE version_id = " . (int) $s['version_id'] . " LIMIT 1"));
check($row && (int) $row['org_id'] === $org && strpos($row['text'], 'SCANNED TEXT') !== false, 'OCR result stored, tenant/version scoped');

// --- Failure + retry ---
$s2 = CtDocument::upload($org, 'scan2', tmp($imgPdf), 'scan2.pdf', 'u');
$fail = new FakeOcr('text', 5); // always fails here
$rf = CtDocumentProcessor::process($org, $s2['version_id'], $fail);
check($rf['ok'] === false && $rf['status'] === 'failed' && $rf['attempts'] === 1, 'OCR failure -> status failed, attempt 1');

$good = new FakeOcr('text'); // succeeds
$rr = CtDocumentProcessor::retry($org, $s2['version_id'], $good);
check($rr['ok'] === true && $rr['status'] === 'ready' && $rr['attempts'] === 2, 'retry succeeds -> ready, attempt 2');

// retry when not failed -> rejected
check(CtDocumentProcessor::retry($org, $s2['version_id'], $good)['error'] === 'not_failed', 'retry on non-failed rejected');

// max attempts guard
mysqli_query($db, "UPDATE ct_document_versions SET processing_status='failed', ocr_attempts=3 WHERE id = " . (int) $s2['version_id']);
check(CtDocumentProcessor::retry($org, $s2['version_id'], $good)['error'] === 'max_attempts', 'retry blocked at max attempts');

// cleanup
foreach (array('ct_document_text', 'ct_document_versions', 'ct_documents') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $org");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");
$sd = realpath(__DIR__ . '/../vendor/gazie/modules/culturets/classes/../../../../..') . '/storage/organization/' . $org;
if (is_dir($sd)) {
    exec('rm -rf ' . escapeshellarg($sd));
}

echo ($failures === 0 ? "DOCUMENT PROCESSING TEST PASS\n" : "DOCUMENT PROCESSING TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
