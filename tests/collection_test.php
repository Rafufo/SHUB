<?php
/*
 * CulturaETS — museum collection core test.
 * collections and catalog records tenant-scoped, draft workflow.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtMuseum.php');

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
$CIDA = 99990;
$CIDB = 99991;
foreach (array($CIDA, $CIDB) as $cid) {
    $o = CtOrganization::byCompanyId($cid);
    if ($o) {
        $oid = (int) $o['id'];
        foreach (array('ct_catalog_records', 'ct_collections', 'ct_entitlements') as $t) {
            mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
        }
        mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
    }
}
$A = CtOrganization::create('Museo A', $CIDA);
$B = CtOrganization::create('Museo B', $CIDB);

// --- Entitlement gate ---
check(CtMuseum::isEnabled($A) === false, 'museum disabled without entitlement');
check(CtMuseum::createCollection($A, array('name' => 'X'))['error'] === 'not_entitled', 'cannot create collection without MUSEO entitlement');
CtEntitlement::grant($A, 'MUSEO');
CtEntitlement::grant($B, 'MUSEO');
check(CtMuseum::isEnabled($A) === true, 'museum enabled once entitled');

// --- Collection + catalog record ---
$coll = CtMuseum::createCollection($A, array('name' => 'Reperti archeologici'));
check($coll['ok'], 'collection created');
$cid = $coll['id'];
$rec = CtMuseum::addRecord($A, $cid, array('object_type' => 'anfora'));
check($rec['ok'] && CtMuseum::findRecord($A, $rec['id'])['status'] === 'DRAFT', 'record added as DRAFT');
check(CtMuseum::addRecord($A, 999999, array())['error'] === 'collection_not_found', 'record requires an existing collection');

// --- Draft workflow: cannot publish an incomplete record ---
check(CtMuseum::publish($A, $rec['id'])['error'] === 'incomplete_record', 'cannot publish without inventory + title');
check(CtMuseum::updateRecord($A, $rec['id'], array('inventory_no' => 'INV-001', 'title' => 'Anfora romana'))['ok'], 'record completed');
check(CtMuseum::publish($A, $rec['id'])['ok'] && CtMuseum::findRecord($A, $rec['id'])['status'] === 'PUBLISHED', 'complete record published');

// transitions
check(CtMuseum::archive($A, $rec['id'])['ok'] && CtMuseum::findRecord($A, $rec['id'])['status'] === 'ARCHIVED', 'record archived');
check(CtMuseum::setStatus($A, $rec['id'], 'DRAFT')['ok'], 'archived -> draft (reopen)');
check(CtMuseum::setStatus($A, $rec['id'], 'BOGUS')['error'] === 'invalid_status', 'invalid status rejected');

// --- Records listing / filter ---
$r2 = CtMuseum::addRecord($A, $cid, array('inventory_no' => 'INV-002', 'title' => 'Vaso'));
CtMuseum::publish($A, $r2['id']);
check(count(CtMuseum::records($A, $cid)) === 2, 'all records listed');
check(count(CtMuseum::records($A, $cid, 'PUBLISHED')) === 1, 'records filterable by status');

// --- Tenant scoping ---
check(CtMuseum::findRecord($B, $rec['id']) === null, 'cannot read another tenant record');
check(CtMuseum::collections($B) === array(), 'collections tenant-scoped');

// cleanup
foreach (array($A, $B) as $oid) {
    foreach (array('ct_catalog_records', 'ct_collections', 'ct_entitlements') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}

echo ($failures === 0 ? "COLLECTION TEST PASS\n" : "COLLECTION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
