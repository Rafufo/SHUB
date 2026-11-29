<?php
/*
 * CulturaETS — ICCD schema import foundation test.
 * importer does not invent fields, source/version stored, repeat import safe.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtIccdImport.php');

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
mysqli_query($db, "DELETE FROM ct_catalog_schemas WHERE code LIKE 'TESTICCD_%'");

// Curated official definition fixture (as would ship as a local JSON file).
$fixture = array(
    'code' => 'TESTICCD_OA',
    'version' => 3,
    'title' => 'Scheda OA (opere d\'arte)',
    'source' => 'ICCD',
    'source_url' => 'https://www.iccd.beniculturali.it/it/schede-di-catalogo',
    'sections' => array(
        array('code' => 'CD', 'label' => 'Codici', 'fields' => array(
            array('code' => 'NCTN', 'label' => 'Numero catalogo', 'type' => 'TEXT', 'required' => true),
            array('code' => 'OGTD', 'label' => 'Definizione oggetto', 'type' => 'TEXT'),
        )),
        array('code' => 'AU', 'label' => 'Autore', 'fields' => array(
            array('code' => 'AUTN', 'label' => 'Nome autore', 'type' => 'TEXT', 'repeatable' => true),
        )),
    ),
);
$dir = sys_get_temp_dir();
$path = $dir . '/iccd_fixture_' . getmypid() . '.json';
file_put_contents($path, json_encode($fixture));

// --- Import ---
$r = CtIccdImport::importFile($path);
check($r['ok'] && $r['imported'] === true && $r['code'] === 'TESTICCD_OA' && $r['version'] === 3, 'schema imported from curated file');

// --- Source/version stored ---
$schema = CtCatalogSchema::schema('TESTICCD_OA', 3);
check($schema !== null && (int) $schema['version'] === 3, 'version stored');
check($schema['source'] === 'ICCD' && strpos($schema['source_url'], 'iccd.beniculturali') !== false, 'source + source_url stored');

// --- Importer does not invent fields: exactly the file's fields ---
$defs = CtCatalogSchema::fieldDefs($schema);
check(count($defs) === 3, 'exactly 3 fields imported (no invented fields)');
check(isset($defs['NCTN']) && isset($defs['OGTD']) && isset($defs['AUTN']), 'imported fields match the file');
check($defs['NCTN']['required'] === true && $defs['AUTN']['repeatable'] === true, 'field attributes preserved from the file');
check(!isset($defs['XXXX']), 'no extra field fabricated');

// --- Repeat import safe (idempotent) ---
$r2 = CtIccdImport::importFile($path);
check($r2['ok'] && $r2['imported'] === false && $r2['already'] === true, 're-import of same code+version is a safe no-op');
$countRow = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_catalog_schemas WHERE code='TESTICCD_OA' AND version=3"));
check((int) $countRow[0] === 1, 'no duplicate schema row after re-import');

// --- New version imports as a distinct version ---
$fixture['version'] = 4;
$path2 = $dir . '/iccd_fixture2_' . getmypid() . '.json';
file_put_contents($path2, json_encode($fixture));
$r3 = CtIccdImport::importFile($path2);
check($r3['ok'] && $r3['imported'] === true && $r3['version'] === 4, 'a new version imports as a separate schema version');

// --- Validation ---
check(CtIccdImport::importFile($dir . '/nope_' . getmypid() . '.json')['error'] === 'file_not_found', 'missing file rejected');
check(CtIccdImport::importDefinition(array('code' => 'X'))['error'] === 'missing_code_or_version', 'missing version rejected');
check(CtIccdImport::importDefinition(array('code' => 'X', 'version' => 1, 'sections' => array()))['error'] === 'missing_sections', 'missing sections rejected');

// cleanup
@unlink($path);
@unlink($path2);
mysqli_query($db, "DELETE FROM ct_catalog_schemas WHERE code LIKE 'TESTICCD_%'");

echo ($failures === 0 ? "SCHEMA IMPORT TEST PASS\n" : "SCHEMA IMPORT TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
