<?php
/*
 * CulturaETS — cross-tenant security regression (SECURITY_PRIVACY.md, TEST_MATRIX.md).
 * For each critical resource: create it in org A, then assert org B cannot READ it (IDOR by id),
 * cannot see it in listings, and cannot WRITE to it. Verifies no cross-org read/write.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
foreach (array(
    'CtOrganization', 'CtEntitlement', 'CtProject', 'CtObjective', 'CtIndicator', 'CtMeasurement',
    'CtEvent', 'CtSocio', 'CtVolunteer', 'CtGovernance', 'CtMuseum', 'CtHolding', 'CtLibrary',
    'CtArchive', 'CtReputation', 'CtDam', 'CtCulturalPlace',
) as $cls) {
    require_once($M . '/' . $cls . '.php');
}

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
$CIDA = 99900;
$CIDB = 99901;
foreach (array($CIDA, $CIDB) as $cid) {
    $o = CtOrganization::byCompanyId($cid);
    if ($o) {
        $oid = (int) $o['id'];
        foreach (array(
            'ct_projects', 'ct_project_objectives', 'ct_indicators', 'ct_measurements', 'ct_events',
            'ct_soci', 'ct_volunteers', 'ct_gov_bodies', 'ct_gov_appointments', 'ct_collections',
            'ct_catalog_records', 'ct_holdings', 'ct_biblio_records', 'ct_archival_nodes',
            'ct_reputation_sources', 'ct_dam_assets', 'ct_cultural_places', 'ct_entitlements',
        ) as $t) {
            mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
        }
        mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
    }
}
$A = CtOrganization::create('Org A', $CIDA);
$B = CtOrganization::create('Org B', $CIDB);
foreach (array('ETS', 'MUSEO', 'BIBLIOTECA', 'REPUTATION_AI') as $ent) {
    CtEntitlement::grant($A, $ent);
    CtEntitlement::grant($B, $ent);
}

// ---- Seed critical resources in A ----
$proj = CtProject::create($A, array('title' => 'P'))['id'];
$obj = CtObjective::create($A, $proj, array('title' => 'O', 'level' => 'OUTPUT'))['id'];
$ind = CtIndicator::create($A, $proj, array('name' => 'I', 'type' => 'OUTPUT', 'direction' => 'HIGHER_IS_BETTER', 'target_value' => 10))['id'];
$meas = CtMeasurement::record($A, $ind, array('measured_at' => '2025-01-01', 'value' => 5))['id'];
$ev = CtEvent::create($A, array('title' => 'E', 'start_date' => '2025-01-01'))['id'];
$socio = CtSocio::request($A, 4242, array('category' => 'ordinario'))['id'];
$vol = CtVolunteer::create($A, 4242, array())['id'];
$body = CtGovernance::createBody($A, array('name' => 'CD', 'effective_from' => '2024-01-01'))['id'];
$appt = CtGovernance::appoint($A, array('body_id' => $body, 'office' => 'Presidente', 'person_name' => 'X', 'effective_from' => '2024-01-01'))['id'];
$coll = CtMuseum::createCollection($A, array('name' => 'C'))['id'];
$rec = CtMuseum::addRecord($A, $coll, array('inventory_no' => 'INV', 'title' => 'T'))['id'];
$bib = CtLibrary::createRecord($A, array('title' => 'Book'))['id'];
$hold = CtHolding::addCopy($A, $bib, array('inventory_no' => 'H1'))['id'];
$fonds = CtArchive::createNode($A, array('level' => 'FONDS', 'title' => 'F'))['id'];
$repSrc = CtReputation::createSource($A, array('source_type' => 'GOOGLE', 'name' => 'S'))['id'];
$asset = CtDam::addOriginal($A, array('filename' => 'a.jpg', 'sha256' => str_repeat('a', 64)))['id'];
$place = CtCulturalPlace::create($A, array('name' => 'Teatro'))['id'];

// ---- IDOR reads: org B must NOT read A's resources by id ----
check(CtProject::find($B, $proj) === null, 'project not readable cross-tenant');
check(CtObjective::find($B, $obj) === null, 'objective not readable cross-tenant');
check(CtIndicator::find($B, $ind) === null, 'indicator not readable cross-tenant');
check(CtEvent::find($B, $ev) === null, 'event not readable cross-tenant');
check(CtSocio::find($B, $socio) === null, 'membership not readable cross-tenant');
check(CtVolunteer::find($B, $vol) === null, 'volunteer not readable cross-tenant');
check(CtGovernance::appointment($B, $appt) === null, 'governance appointment not readable cross-tenant');
check(CtMuseum::findRecord($B, $rec) === null, 'catalog record not readable cross-tenant');
check(CtLibrary::findRecord($B, $bib) === null, 'bibliographic record not readable cross-tenant');
check(CtHolding::find($B, $hold) === null, 'holding not readable cross-tenant');
check(CtArchive::find($B, $fonds) === null, 'archival node not readable cross-tenant');
check(CtReputation::find($B, $repSrc) === null, 'reputation source not readable cross-tenant');
check(CtReputation::credential($B, $repSrc) === null, 'reputation credential not readable cross-tenant');
check(CtDam::find($B, $asset) === null, 'DAM asset not readable cross-tenant');
check(CtCulturalPlace::find($B, $place) === null, 'cultural place not readable cross-tenant');
check(CtMeasurement::listForIndicator($B, $ind) === array(), 'measurements not readable cross-tenant');

// ---- Listings: org B must not see A's rows ----
check(CtProject::listForOrg($B) === array(), 'project listing tenant-isolated');
check(CtEvent::listForOrg($B) === array(), 'event listing tenant-isolated');
check(CtMuseum::collections($B) === array(), 'collection listing tenant-isolated');
check(CtCulturalPlace::listForOrg($B) === array(), 'place listing tenant-isolated');
check(CtReputation::sources($B) === array(), 'reputation source listing tenant-isolated');

// ---- IDOR writes: org B must NOT modify/delete A's resources ----
check(CtProject::update($B, $proj, array('title' => 'hijack'))['error'] === 'not_found', 'cannot update another tenant project');
check(CtProject::delete($B, $proj) === false, 'cannot delete another tenant project');
check(CtEvent::update($B, $ev, array('title' => 'hijack'))['error'] === 'not_found', 'cannot update another tenant event');
check(CtEvent::delete($B, $ev) === false, 'cannot delete another tenant event');
check(CtMuseum::setStatus($B, $rec, 'PUBLISHED')['error'] === 'not_found', 'cannot change another tenant record status');
check(CtHolding::setStatus($B, $hold, 'LOST')['error'] === 'not_found', 'cannot change another tenant holding');
check(CtSocio::admit($B, $socio)['error'] === 'not_found', 'cannot admit another tenant membership');
check(CtArchive::moveNode($B, $fonds, 0)['error'] === 'not_found', 'cannot move another tenant archival node');
check(CtReputation::setSyncStatus($B, $repSrc, 'OK')['error'] === 'not_found', 'cannot change another tenant source sync status');
check(CtReputation::setCredential($B, $repSrc, 'x')['error'] === 'not_found', 'cannot set credential on another tenant source');
check(CtCulturalPlace::update($B, $place, array('name' => 'hijack'))['error'] === 'not_found', 'cannot update another tenant place');

// ---- Confirm A can still read/write its own (control) ----
check(CtProject::find($A, $proj) !== null && CtMuseum::findRecord($A, $rec) !== null, 'owner tenant retains access (control)');

// cleanup
foreach (array($A, $B) as $oid) {
    foreach (array(
        'ct_projects', 'ct_project_objectives', 'ct_indicators', 'ct_measurements', 'ct_events',
        'ct_soci', 'ct_volunteers', 'ct_gov_bodies', 'ct_gov_appointments', 'ct_collections',
        'ct_catalog_records', 'ct_holdings', 'ct_biblio_records', 'ct_archival_nodes',
        'ct_reputation_sources', 'ct_dam_assets', 'ct_cultural_places', 'ct_entitlements',
    ) as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}

echo ($failures === 0 ? "TENANT SECURITY TEST PASS\n" : "TENANT SECURITY TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
