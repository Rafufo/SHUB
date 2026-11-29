<?php
/*
 * CulturaETS — cataloguing schema/field engine test.
 * schema version, sections/fields/repeatability/required/vocab refs, no hardcoded one-schema table.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtCatalogSchema.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}
function hasError($result, $field, $error)
{
    foreach ($result['errors'] as $e) {
        if ($e['field'] === $field && $e['error'] === $error) {
            return true;
        }
    }
    return false;
}

$db = CtDb::conn();
$A = 990650;
mysqli_query($db, "DELETE FROM ct_catalog_schemas WHERE code LIKE 'TEST_%'");
mysqli_query($db, "DELETE FROM ct_catalog_field_values WHERE org_id = $A");

// --- Register a versioned schema with sections/fields/required/repeatable/vocab ---
$def = array('code' => 'TEST_OA', 'version' => 1, 'title' => 'Scheda OA', 'sections' => array(
    array('code' => 'ident', 'label' => 'Identificazione', 'fields' => array(
        array('code' => 'inventory_no', 'label' => 'N. inventario', 'type' => 'TEXT', 'required' => true),
        array('code' => 'title', 'label' => 'Titolo', 'type' => 'TEXT', 'required' => true),
        array('code' => 'authors', 'label' => 'Autori', 'type' => 'TEXT', 'repeatable' => true),
    )),
    array('code' => 'class', 'label' => 'Classificazione', 'fields' => array(
        array('code' => 'material', 'label' => 'Materiale', 'type' => 'VOCAB', 'vocab_ref' => 'materiali'),
        array('code' => 'year', 'label' => 'Anno', 'type' => 'NUMBER'),
    )),
));
$s1 = CtCatalogSchema::registerSchema($def);
check($s1['ok'], 'schema v1 registered');
$def2 = $def;
$def2['version'] = 2;
$def2['sections'][1]['fields'][] = array('code' => 'technique', 'label' => 'Tecnica', 'type' => 'TEXT');
check(CtCatalogSchema::registerSchema($def2)['ok'], 'schema v2 registered');
check((int) CtCatalogSchema::latestSchema('TEST_OA')['version'] === 2, 'latest schema is v2');
check(count(CtCatalogSchema::fieldDefs(CtCatalogSchema::schema('TEST_OA', 1))) === 5, 'v1 has 5 fields');
check(count(CtCatalogSchema::fieldDefs(CtCatalogSchema::schema('TEST_OA', 2))) === 6, 'v2 has 6 fields');

// --- Schema definition validation ---
check(CtCatalogSchema::registerSchema(array('code' => 'X', 'sections' => array()))['error'] === 'missing_sections', 'schema needs sections');
check(CtCatalogSchema::registerSchema(array('code' => 'X', 'sections' => array(array('code' => 's', 'fields' => array(array('code' => 'f', 'type' => 'NOPE'))))))['error'] === 'invalid_field_type', 'invalid field type rejected');
check(CtCatalogSchema::registerSchema(array('code' => 'TEST_OA', 'version' => 1, 'sections' => array(array('code' => 's', 'fields' => array(array('code' => 'f', 'type' => 'TEXT'))))))['error'] === 'db_failed', 'duplicate schema version rejected');

$vocab = array('materiali' => array('ceramica', 'bronzo', 'legno'));

// --- Value validation: required / repeatable / type / vocab ---
$missReq = CtCatalogSchema::validateValues('TEST_OA', 1, array('inventory_no' => 'INV-1'), $vocab);
check($missReq['ok'] === false && $missReq['errors'][0]['field'] === 'title' && $missReq['errors'][0]['error'] === 'required', 'required field enforced');

$notRep = CtCatalogSchema::validateValues('TEST_OA', 1, array('inventory_no' => 'INV-1', 'title' => 'X', 'material' => array('ceramica', 'bronzo')), $vocab);
check(hasError($notRep, 'material', 'not_repeatable'), 'non-repeatable field rejects an array');

$repOk = CtCatalogSchema::validateValues('TEST_OA', 1, array('inventory_no' => 'INV-1', 'title' => 'X', 'authors' => array('Tizio', 'Caio')), $vocab);
check($repOk['ok'] === true, 'repeatable field accepts an array');

$badVocab = CtCatalogSchema::validateValues('TEST_OA', 1, array('inventory_no' => 'INV-1', 'title' => 'X', 'material' => 'marmo'), $vocab);
check(hasError($badVocab, 'material', 'not_in_vocab'), 'vocab-ref value must be in the vocabulary');

$badType = CtCatalogSchema::validateValues('TEST_OA', 1, array('inventory_no' => 'INV-1', 'title' => 'X', 'year' => 'abc'), $vocab);
check(hasError($badType, 'year', 'invalid_type'), 'NUMBER field rejects non-numeric');

$unknown = CtCatalogSchema::validateValues('TEST_OA', 1, array('inventory_no' => 'INV-1', 'title' => 'X', 'ghost' => 'y'), $vocab);
check(hasError($unknown, 'ghost', 'unknown_field'), 'unknown field rejected');

// --- Generic value storage (no hardcoded one-schema columns table) ---
$rec = 555001;
$set = CtCatalogSchema::setValues($A, $rec, 'TEST_OA', 1, array('inventory_no' => 'INV-9', 'title' => 'Anfora', 'authors' => array('Ignoto', 'Bottega X'), 'material' => 'ceramica', 'year' => 1500), $vocab);
check($set['ok'], 'valid values stored');
$got = CtCatalogSchema::getValues($A, $rec);
check($got['inventory_no'] === 'INV-9' && $got['material'] === 'ceramica', 'scalar values round-trip');
check(is_array($got['authors']) && count($got['authors']) === 2, 'repeatable values round-trip as array');
check(CtCatalogSchema::setValues($A, $rec, 'TEST_OA', 1, array('inventory_no' => 'INV-9'), $vocab)['error'] === 'validation_failed', 'storage rejects invalid values');

// generic EAV proves no fixed per-field schema table
$cols = array();
$res = mysqli_query($db, "SHOW COLUMNS FROM ct_catalog_field_values");
while ($res && ($c = mysqli_fetch_assoc($res))) {
    $cols[] = strtolower($c['Field']);
}
check(in_array('field_code', $cols, true) && in_array('value', $cols, true) && !in_array('inventory_no', $cols, true), 'values stored generically (no hardcoded one-schema table)');

// cleanup
mysqli_query($db, "DELETE FROM ct_catalog_schemas WHERE code LIKE 'TEST_%'");
mysqli_query($db, "DELETE FROM ct_catalog_field_values WHERE org_id = $A");

echo ($failures === 0 ? "SCHEMA ENGINE TEST PASS\n" : "SCHEMA ENGINE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);

