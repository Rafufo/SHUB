<?php
/*
 * CulturaETS — PDF text-layer extraction + deterministic OCR decision test.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtDocument.php');
require($M . '/CtTextExtraction.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}
function tmp($content)
{
    $p = tempnam(sys_get_temp_dir(), 'ctpdf') . '.pdf';
    file_put_contents($p, $content);
    return $p;
}

$textPdf = "%PDF-1.4\n"
    . "1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n"
    . "2 0 obj<</Type/Pages/Kids[3 0 R 5 0 R]/Count 2>>endobj\n"
    . "3 0 obj<</Type/Page/Parent 2 0 R/Contents 4 0 R>>endobj\n"
    . "4 0 obj<</Length 60>>\nstream\nBT /F1 12 Tf 72 700 Td (Statuto ente cultura viva pagina uno) Tj ET\nendstream\nendobj\n"
    . "5 0 obj<</Type/Page/Parent 2 0 R/Contents 6 0 R>>endobj\n"
    . "6 0 obj<</Length 50>>\nstream\nBT /F1 12 Tf 72 700 Td (Seconda pagina testo runts) Tj ET\nendstream\nendobj\n"
    . "%%EOF\n";

$imgPdf = "%PDF-1.4\n"
    . "1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n"
    . "2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
    . "3 0 obj<</Type/Page/Parent 2 0 R/Contents 4 0 R>>endobj\n"
    . "4 0 obj<</Length 24>>\nstream\n\x89\x01\x02 raw image bytes only\nendstream\nendobj\n"
    . "%%EOF\n";

$db = CtDb::conn();
$CID = 990110;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    foreach (array('ct_document_text', 'ct_document_versions', 'ct_documents') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = " . (int) $o['id']);
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Extract Org', $CID);

// --- Deterministic quality rule (pure) ---
check(CtTextExtraction::needsOcr(0) === true, 'needsOcr(0) true');
check(CtTextExtraction::needsOcr(15) === true, 'needsOcr(15) true (< MIN 16)');
check(CtTextExtraction::needsOcr(16) === false, 'needsOcr(16) false');
check(CtTextExtraction::needsOcr(500) === false, 'needsOcr(500) false');

// --- Digital text PDF: extracts text, no OCR ---
$up = CtDocument::upload($org, 'statuto', tmp($textPdf), 'statuto.pdf', 'u', 'STATUTO');
check($up['ok'], 'text PDF uploaded');
$r = CtTextExtraction::process($org, $up['version_id']);
check($r['ok'] && $r['needs_ocr'] === false, 'digital PDF: no OCR needed');
check($r['pages'] === 2 && $r['total_chars'] > 0, 'two pages of text extracted');
// per-page text stored/linked
$rows = mysqli_query($db, "SELECT page_no, text FROM ct_document_text WHERE version_id = " . (int) $up['version_id'] . " ORDER BY page_no");
$p = array();
while ($rows && ($x = mysqli_fetch_assoc($rows))) {
    $p[(int) $x['page_no']] = $x['text'];
}
check(isset($p[1]) && strpos($p[1], 'Statuto ente cultura viva') !== false, 'page 1 text stored');
check(isset($p[2]) && strpos($p[2], 'Seconda pagina testo runts') !== false, 'page 2 text stored');
// version flags
$vr = mysqli_fetch_assoc(mysqli_query($db, "SELECT needs_ocr, text_chars, processing_status FROM ct_document_versions WHERE id = " . (int) $up['version_id']));
check((int) $vr['needs_ocr'] === 0 && (int) $vr['text_chars'] > 0 && $vr['processing_status'] === 'text_extracted', 'version marked text_extracted');

// --- Deterministic: re-run yields identical decision, no duplicate rows ---
$r2 = CtTextExtraction::process($org, $up['version_id']);
$cnt = (int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_document_text WHERE version_id = " . (int) $up['version_id']))[0];
check($r2['pages'] === 2 && $cnt === 2 && $r2['needs_ocr'] === false, 'idempotent + deterministic re-run');

// --- Image-only PDF: OCR needed ---
$up2 = CtDocument::upload($org, 'scan', tmp($imgPdf), 'scan.pdf', 'u');
$ri = CtTextExtraction::process($org, $up2['version_id']);
check($ri['ok'] && $ri['needs_ocr'] === true && $ri['total_chars'] < CtTextExtraction::MIN_CHARS, 'image-only PDF: OCR needed');

// --- Pure extractor on the fixtures ---
check(CtTextExtraction::extractPdf(tmp($imgPdf))['needs_ocr'] === true, 'extractPdf() flags image PDF');

// cleanup
foreach (array('ct_document_text', 'ct_document_versions', 'ct_documents') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $org");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");
$storeDir = realpath(__DIR__ . '/../vendor/gazie/modules/culturets/classes/../../../../..') . '/storage/organization/' . $org;
if (is_dir($storeDir)) {
    exec('rm -rf ' . escapeshellarg($storeDir));
}

echo ($failures === 0 ? "TEXT EXTRACTION TEST PASS\n" : "TEXT EXTRACTION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
