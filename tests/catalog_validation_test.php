<?php
/*
 * CulturaETS — catalog record dynamic values + validation test.
 * typed values, repeatability, required checks, record tied to schema version.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtMuseum.php');
require($M . '/CtCatalogRecord.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}
function hasErr($result, $field, $error)
{
    foreach ($result['errors'] as $e) {
        if ($e['field'] === $field && $e['error'] === $error) {
            return true;
        }
    }
    return false;
}

$db = CtDb::conn();
$CID = 99992;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    foreach (array('ct_catalog_field_values', 'ct_catalog_records', 'ct_collections', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
mysqli_query($db, "DELETE FROM ct_catalog_schemas WHERE code LIKE 'TEST_%'");
$A = CtOrganization::create('Museo', $CID);
CtEntitlement::grant($A, 'MUSEO');

// Schema v1 (title NOT required) and v2 (title required) to prove version binding matters.
CtCatalogSchema::registerSchema(array('code' => 'TEST_M', 'version' => 1, 'sections' => array(
    array('code' => 's', 'label' => 'S', 'fields' => array(
        array('code' => 'inventory_no', 'type' => 'TEXT', 'required' => true),
        array('code' => 'title', 'type' => 'TEXT'),
        array('code' => 'authors', 'type' => 'TEXT', 'repeatable' => true),
        array('code' => 'year', 'type' => 'NUMBER'),
    )),
)));
CtCatalogSchema::registerSchema(array('code' => 'TEST_M', 'version' => 2, 'sections' => array(
    array('code' => 's', 'label' => 'S', 'fields' => array(
        array('code' => 'inventory_no', 'type' => 'TEXT', 'required' => true),
        array('code' => 'title', 'type' => 'TEXT', 'required' => true),
    )),
)));

$coll = CtMuseum::createCollection($A, array('name' => 'C'))['id'];
$rec = CtMuseum::addRecord($A, $coll, array())['id'];

// --- Record tied to a schema version ---
check(CtCatalogRecord::saveValues($A, $rec, array('inventory_no' => 'X'))['error'] === 'no_schema_bound', 'cannot save values before binding a schema');
check(CtCatalogRecord::attachSchema($A, $rec, 'TEST_M', 9)['error'] === 'schema_not_found', 'cannot bind a missing schema version');
check(CtCatalogRecord::attachSchema($A, $rec, 'TEST_M', 1)['ok'], 'record bound to schema v1');
$b = CtCatalogRecord::binding($A, $rec);
check($b['schema_code'] === 'TEST_M' && $b['schema_version'] === 1, 'binding recorded (code + version)');

// --- Typed values + repeatability + required (validated against bound v1) ---
$ok = CtCatalogRecord::saveValues($A, $rec, array('inventory_no' => 'INV-1', 'authors' => array('A', 'B'), 'year' => 1500));
check($ok['ok'], 'valid values saved against v1 (title not required in v1)');
$vals = CtCatalogRecord::values($A, $rec);
check(is_array($vals['authors']) && count($vals['authors']) === 2, 'repeatable values round-trip');
check($vals['year'] === '1500', 'typed value stored');

$badType = CtCatalogRecord::saveValues($A, $rec, array('inventory_no' => 'INV-1', 'year' => 'notnum'));
check(hasErr($badType, 'year', 'invalid_type'), 'NUMBER field rejects non-numeric');
$reqMiss = CtCatalogRecord::saveValues($A, $rec, array('authors' => array('A')));
check(hasErr($reqMiss, 'inventory_no', 'required'), 'required field enforced (v1: inventory_no)');
$notRep = CtCatalogRecord::saveValues($A, $rec, array('inventory_no' => 'INV-1', 'year' => array(1, 2)));
check(hasErr($notRep, 'year', 'not_repeatable'), 'non-repeatable field rejects an array');

// --- Version binding matters: title required only in v2 ---
$validateV1 = CtCatalogRecord::validateRecord($A, $rec);
check($validateV1['ok'] === true, 'stored values valid under bound v1 (title optional)');

$rec2 = CtMuseum::addRecord($A, $coll, array())['id'];
CtCatalogRecord::attachSchema($A, $rec2, 'TEST_M', 2);
$v2miss = CtCatalogRecord::saveValues($A, $rec2, array('inventory_no' => 'INV-2'));
check(hasErr($v2miss, 'title', 'required'), 'v2 binding enforces title required');
check(CtCatalogRecord::saveValues($A, $rec2, array('inventory_no' => 'INV-2', 'title' => 'T'))['ok'], 'v2 record valid with title');

// --- Tenant scoping ---
check(CtCatalogRecord::binding(999999, $rec) === null, 'binding tenant-scoped');

// cleanup
foreach (array('ct_catalog_field_values', 'ct_catalog_records', 'ct_collections', 'ct_entitlements') as $t) {
    mysqli_query($db, "DELETE FROM $t WHERE org_id = $A");
}
mysqli_query($db, "DELETE FROM ct_catalog_schemas WHERE code LIKE 'TEST_%'");
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $A");

echo ($failures === 0 ? "CATALOG VALIDATION TEST PASS\n" : "CATALOG VALIDATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
