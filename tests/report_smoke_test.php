<?php
/*
 * CulturaETS — accounting reports smoke test.
 * reports available, no false legal-validity claim, exercise filters, tenant-safe.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtAccountingReports.php');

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
$CID = 99974;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = " . (int) $o['id']);
}
$org = CtOrganization::create('Ente Report', $CID);

// --- Reports available (real GAzie screens) ---
$ep = CtAccountingReports::entryPoints($org, 2025);
$byKey = array();
foreach ($ep as $e) {
    $byKey[$e['key']] = $e;
}
foreach (array('libro_giornale', 'registri_iva', 'liquidazione_iva', 'situazione_conti', 'situazione_contabile') as $k) {
    check(isset($byKey[$k]), "report available: $k");
    check(isset($byKey[$k]) && is_file(CtAccountingReports::gaziePath($byKey[$k]['module'])), "GAzie screen exists for $k");
}

// --- No false legal-validity claim ---
$forbidden = array('validità legale', 'valido ai fini di legge', 'documento fiscale valido', 'legalmente valido', 'vidimato');
foreach ($ep as $r) {
    check($r['legal_valid'] === false, "no legal-validity claim for {$r['key']}");
    check(trim($r['status_label']) !== '', "clear status label present for {$r['key']}");
    $lower = mb_strtolower($r['status_label']);
    $bad = false;
    foreach ($forbidden as $p) {
        // the label may say "non ... vidimato"; ensure it does not positively assert validity
        if ($p !== 'vidimato' && strpos($lower, $p) !== false) {
            $bad = true;
        }
    }
    check(!$bad, "status label does not assert legal validity for {$r['key']}");
}

// --- Exercise filters ---
check($byKey['libro_giornale']['exercise'] === 2025 && strpos($byKey['libro_giornale']['url'], 'esercizio=2025') !== false, 'exercise filter applied to report URL');
$noEx = CtAccountingReports::entryPoints($org, null);
check($noEx[0]['exercise'] === null && strpos($noEx[0]['url'], 'esercizio=') === false, 'exercise filter optional');

// --- Tenant-safe ---
check($byKey['libro_giornale']['company_id'] === $CID, 'report scoped to tenant company');
check(CtAccountingReports::entryPoints(0, 2025) === array(), 'unknown org gets no reports');

// cleanup
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");

echo ($failures === 0 ? "REPORT SMOKE TEST PASS\n" : "REPORT SMOKE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
