<?php
/*
 * CulturaETS — RUNTS staging parser + atomic current registry test.
 * Builds a minimal .xlsx fixture (inline strings) and a .csv fixture, imports them,
 * checks column validation / bad-schema rejection / atomic promotion / CF index lookup.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtRuntsRegistry.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

/** Build a minimal xlsx from a matrix of string cells (inline strings). */
function make_xlsx($path, array $matrix)
{
    $rowsXml = '';
    foreach ($matrix as $ri => $row) {
        $r = $ri + 1;
        $cellsXml = '';
        foreach ($row as $ci => $val) {
            $ref = col_letter($ci) . $r;
            $esc = htmlspecialchars((string) $val, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $cellsXml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . $esc . '</t></is></c>';
        }
        $rowsXml .= '<row r="' . $r . '">' . $cellsXml . '</row>';
    }
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        . $rowsXml . '</sheetData></worksheet>';
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '</Types>';
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';
    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Lista enti" sheetId="1" r:id="rId1"/></sheets></workbook>';
    $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '</Relationships>';

    @unlink($path);
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE) !== true) {
        return false;
    }
    $zip->addFromString('[Content_Types].xml', $ct);
    $zip->addFromString('_rels/.rels', $rels);
    $zip->addFromString('xl/workbook.xml', $wb);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    return $zip->close();
}

function col_letter($i)
{
    $s = '';
    $i++;
    while ($i > 0) {
        $m = ($i - 1) % 26;
        $s = chr(65 + $m) . $s;
        $i = intdiv($i - 1, 26);
    }
    return $s;
}

$db = CtDb::conn();
mysqli_query($db, "DELETE FROM ct_runts_registry");
mysqli_query($db, "DELETE FROM ct_runts_staging");

$tmp = sys_get_temp_dir();
$good = $tmp . '/runts_good_' . getmypid() . '.xlsx';
$bad = $tmp . '/runts_bad_' . getmypid() . '.xlsx';
$csv = $tmp . '/runts_' . getmypid() . '.csv';

// --- Good xlsx: valid columns, two rows ---
make_xlsx($good, array(
    array('Codice Fiscale', 'Denominazione', 'Sezione', 'Numero Repertorio', 'Data Iscrizione'),
    array('01234567897', 'Ente Alfa APS', 'APS', 'REP-1', '2023-01-10'),
    array('93012340982', 'Ente Beta ODV', 'ODV', 'REP-2', '2022-05-04'),
));
$r = CtRuntsRegistry::import($good, 'deadbeef');
check($r['ok'] && $r['rows'] === 2, 'xlsx fixture parsed and staged (2 rows)');
check(CtRuntsRegistry::count() === 2, 'atomic promotion populated current registry');

// --- CF index lookup ---
$hit = CtRuntsRegistry::lookup('0123456789 7'); // normalization strips separators
check(count($hit) === 1 && $hit[0]['denominazione'] === 'Ente Alfa APS', 'CF index lookup returns the matching ente');
check(count(CtRuntsRegistry::lookup('99999999999')) === 0, 'unknown CF returns no match');

// --- Bad schema: missing required Codice Fiscale column -> rejected, current preserved ---
make_xlsx($bad, array(
    array('Denominazione', 'Sezione'),
    array('Ente Gamma', 'APS'),
));
$rb = CtRuntsRegistry::import($bad, 'cafe');
check($rb['ok'] === false && $rb['error'] === 'bad_schema', 'bad schema rejected (missing required column)');
check(CtRuntsRegistry::count() === 2, 'previous current registry preserved after bad schema');
check(CtRuntsRegistry::lookup('01234567897')[0]['denominazione'] === 'Ente Alfa APS', 'previous data still queryable after failed import');

// --- CSV dataset (official downloader stores raw bytes) also supported ---
file_put_contents($csv, "Codice Fiscale;Denominazione;Sezione\n01234567897;Ente Alfa APS 2;APS\n93012340982;Ente Beta;ODV\n82001230983;Ente Gamma;RETI\n");
$rc = CtRuntsRegistry::import($csv);
check($rc['ok'] && $rc['rows'] === 3, 'csv dataset parsed and staged (3 rows)');
check(CtRuntsRegistry::count() === 3, 'promotion replaced registry with new dataset');
check(CtRuntsRegistry::lookup('01234567897')[0]['denominazione'] === 'Ente Alfa APS 2', 'registry reflects newest promoted dataset');

// --- Staging is emptied after a successful promotion (atomic swap, no leftovers) ---
$stg = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_runts_staging"));
check((int) $stg[0] === 0, 'staging cleared after promotion');

// cleanup
@unlink($good);
@unlink($bad);
@unlink($csv);
mysqli_query($db, "DELETE FROM ct_runts_registry");
mysqli_query($db, "DELETE FROM ct_runts_staging");

echo ($failures === 0 ? "RUNTS REGISTRY TEST PASS\n" : "RUNTS REGISTRY TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
