<?php
/*
 * CulturaETS — document storage / security / versioning test.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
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
function tmpfileWith($content)
{
    $p = tempnam(sys_get_temp_dir(), 'ctdoc');
    file_put_contents($p, $content);
    return $p;
}
$PDF1 = "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF\n";
$PDF2 = "%PDF-1.4\n2 0 obj different content here\n%%EOF\n";

$db = CtDb::conn();
$CID = 990100;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    foreach (array('ct_document_versions', 'ct_documents', 'ct_organization_users') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = " . (int) $o['id']);
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Doc Org', $CID);
CtMembership::addOwner($org, 'owner@doc.test');

// --- Valid upload ---
$f1 = tmpfileWith($PDF1);
$r1 = CtDocument::upload($org, 'statuto', $f1, 'Statuto Ente.pdf', 'owner@doc.test', 'STATUTO');
check($r1['ok'] && $r1['version_no'] === 1, 'first upload -> version 1');
check($r1['sha256'] === hash('sha256', $PDF1), 'SHA-256 computed correctly');

function self_docId($db, $org, $key)
{
    $r = mysqli_query($db, "SELECT id FROM ct_documents WHERE org_id=$org AND doc_key='$key'");
    $row = $r ? mysqli_fetch_row($r) : null;
    return $row ? (int) $row[0] : 0;
}
$docId = self_docId($db, $org, 'statuto');
check(is_file(CtDocument::currentVersion($org, $docId)['stored_path']), 'stored file exists on disk');

// --- Identical duplicate: no new version/binary ---
$f1b = tmpfileWith($PDF1);
$rDup = CtDocument::upload($org, 'statuto', $f1b, 'Statuto.pdf', 'owner@doc.test');
check($rDup['duplicate'] === true && $rDup['version_no'] === 1, 'identical duplicate reuses version (no new copy)');
check(count(CtDocument::versions($org, $docId)) === 1, 'still one version after duplicate');

// --- New content -> new version, previous retained ---
$f2 = tmpfileWith($PDF2);
$r2 = CtDocument::upload($org, 'statuto', $f2, 'Statuto v2.pdf', 'owner@doc.test');
check($r2['ok'] && $r2['version_no'] === 2, 'different content -> version 2');
$vers = CtDocument::versions($org, $docId);
check(count($vers) === 2 && is_file(CtDocument::currentVersion($org, $docId)['stored_path']), 'two versions; previous retained (version chain)');

// --- Security: extension allowlist ---
$fe = tmpfileWith($PDF1);
check(CtDocument::upload($org, 'x', $fe, 'evil.php', 'owner@doc.test')['error'] === 'bad_extension', 'disallowed extension rejected');

// --- Security: MIME allowlist (text disguised as pdf) ---
$ft = tmpfileWith('just some text, not a pdf');
check(CtDocument::upload($org, 'y', $ft, 'note.pdf', 'owner@doc.test')['error'] === 'bad_type', 'wrong MIME rejected');

// --- Security: path traversal filename sanitized ---
$ftr = tmpfileWith($PDF1);
$rt = CtDocument::upload($org, 'trav', $ftr, '../../../evil.pdf', 'owner@doc.test');
check($rt['ok'], 'traversal filename accepted after sanitization');
$travDoc = self_docId($db, $org, 'trav');
$sp = CtDocument::currentVersion($org, $travDoc)['stored_path'];
check(strpos($sp, '..') === false && strpos(str_replace('\\', '/', $sp), '/storage/organization/' . $org . '/') !== false, 'stored inside org storage, no traversal');

// --- Security: size limit ---
putenv('CT_MAX_UPLOAD_BYTES=10');
$fbig = tmpfileWith($PDF1); // >10 bytes
check(CtDocument::upload($org, 'big', $fbig, 'big.pdf', 'owner@doc.test')['error'] === 'too_large', 'oversize upload rejected');
putenv('CT_MAX_UPLOAD_BYTES');

// --- Authorized download ---
$v1 = CtDocument::versions($org, $docId)[0]['id'];
$dl = CtDocument::download($org, $v1, 'owner@doc.test');
check($dl['ok'] && is_file($dl['path']), 'owner can download');
check(CtDocument::download($org, $v1, 'stranger@doc.test')['error'] === 'forbidden', 'non-member download forbidden');

// cleanup (db + files)
foreach (array('ct_document_versions', 'ct_documents', 'ct_organization_users') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $org");
}
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");
$storeDir = realpath(__DIR__ . '/../vendor/gazie/modules/culturets/classes/../../../../..') . '/storage/organization/' . $org;
if (is_dir($storeDir)) {
    exec('rm -rf ' . escapeshellarg($storeDir));
}

echo ($failures === 0 ? "DOCUMENT TEST PASS\n" : "DOCUMENT TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
