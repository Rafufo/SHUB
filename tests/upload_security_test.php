<?php
/*
 * CulturaETS — upload/document security hardening suite (SECURITY_PRIVACY.md).
 * MIME/path/size/auth, non-executable + non-web-root storage, sensitive-data review.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtStorage.php');
require($M . '/CtDocument.php');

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
$CID = 99902;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_document_versions', 'ct_documents', 'ct_organization_users') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$A = CtOrganization::create('Org', $CID);
CtMembership::addOwner($A, 'owner@a');
CtMembership::add($A, 'seg@a', 'SEGRETERIA'); // has documents.manage
CtMembership::add($A, 'ro@a', 'READ_ONLY');

$tmp = sys_get_temp_dir();
$pdf = $tmp . '/ct_ok_' . getmypid() . '.pdf';
file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF");
$png = $tmp . '/ct_ok_' . getmypid() . '.png';
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$fakePdf = $tmp . '/ct_evil_' . getmypid() . '.pdf'; // .pdf extension but PHP content
file_put_contents($fakePdf, "<?php system(\$_GET['c']); ?>");
$big = $tmp . '/ct_big_' . getmypid() . '.pdf';
file_put_contents($big, "%PDF-1.4\n" . str_repeat('A', 200));

// --- Valid upload ---
$u = CtDocument::upload($A, 'statuto', $pdf, 'statuto 2024.pdf', 'seg@a', 'STATUTO');
check($u['ok'] && $u['version_id'] > 0, 'valid PDF uploaded');

// --- MIME enforcement: .pdf that is actually PHP is rejected by content sniff ---
check(CtDocument::upload($A, 'evil', $fakePdf, 'invoice.pdf', 'seg@a')['error'] === 'bad_type', 'content-sniffed MIME mismatch rejected (php disguised as pdf)');

// --- Extension allowlist: executable extension rejected ---
$phpFile = $tmp . '/ct_x_' . getmypid() . '.php';
file_put_contents($phpFile, "%PDF-1.4");
check(CtDocument::upload($A, 'x', $phpFile, 'shell.php', 'seg@a')['error'] === 'bad_extension', 'executable extension rejected');

// --- Size limit ---
putenv('CT_MAX_UPLOAD_BYTES=100');
check(CtDocument::upload($A, 'big', $big, 'big.pdf', 'seg@a')['error'] === 'too_large', 'oversized upload rejected');
putenv('CT_MAX_UPLOAD_BYTES');

// --- Empty file ---
$empty = $tmp . '/ct_empty_' . getmypid() . '.pdf';
file_put_contents($empty, '');
check(CtDocument::upload($A, 'e', $empty, 'e.pdf', 'seg@a')['error'] === 'empty_file', 'empty file rejected');

// --- Path traversal in filename is neutralized ---
check(CtStorage::safeName('../../../etc/passwd') === 'etc_passwd' || strpos(CtStorage::safeName('../../../etc/passwd'), '..') === false, 'safeName strips path traversal');
$trav = CtDocument::upload($A, 'trav', $png, '../../../evil.png', 'seg@a');
check($trav['ok'], 'traversal-named file accepted after sanitization');
$ver = mysqli_fetch_assoc(mysqli_query($db, "SELECT safe_filename, stored_path FROM ct_document_versions WHERE id=" . (int) $trav['version_id']));
check(strpos($ver['safe_filename'], '..') === false && strpos($ver['safe_filename'], '/') === false && strpos($ver['safe_filename'], '\\') === false, 'stored filename has no traversal/separators');

// --- Non-web-root storage: stored under the storage root, not under a public/module web dir ---
$root = CtStorage::root();
check(strpos($ver['stored_path'], $root) === 0, 'file stored under the non-web storage root');
check(strpos(str_replace('\\', '/', $ver['stored_path']), '/public/') === false, 'file not stored under a public web directory');

// --- Authorized download only ---
$dl = CtDocument::download($A, $u['version_id'], 'seg@a');
check($dl['ok'] && is_file($dl['path']), 'authorized user downloads the file');
check(CtDocument::download($A, $u['version_id'], 'ro@a')['error'] === 'forbidden', 'user without documents permission is forbidden');
check(CtDocument::download($A, $u['version_id'], 'stranger@a')['error'] === 'forbidden', 'non-member cannot download');

// --- Sensitive-data review: version row stores metadata, never file content or secrets ---
$rowJson = json_encode(mysqli_fetch_assoc(mysqli_query($db, "SELECT * FROM ct_document_versions WHERE id=" . (int) $u['version_id'])));
check(strpos($rowJson, '%PDF-1.4') === false, 'raw file content is not stored in the DB row');
check(strpos($rowJson, 'password') === false && strpos($rowJson, 'secret') === false, 'no secret fields on the document row');

// cleanup
@unlink($pdf); @unlink($png); @unlink($fakePdf); @unlink($big); @unlink($phpFile); @unlink($empty);
foreach (array('ct_document_versions', 'ct_documents', 'ct_organization_users') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
$storeDir = $root . '/organization/' . $A;
if (is_dir($storeDir)) {
    exec('rm -rf ' . escapeshellarg($storeDir));
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "UPLOAD SECURITY TEST PASS\n" : "UPLOAD SECURITY TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
