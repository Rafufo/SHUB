<?php
/*
 * CulturaETS — ETS module shell + profile-via-facts test.
 * only entitled org, ETS facts historical, no duplicate organization master.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtEntitlement.php');
require($M . '/CtEtsModule.php');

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
$CID = 99980;
$o = CtOrganization::byCompanyId($CID);
if ($o) {
    $oid = (int) $o['id'];
    mysqli_query($db, "DELETE FROM ct_facts WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $oid");
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}
$org = CtOrganization::create('Ente ETS', $CID);
mysqli_query($db, "DELETE FROM ct_facts WHERE org_id = $org");

// --- Only entitled org: no ETS access without the entitlement ---
check(CtEtsModule::isEnabled($org) === false, 'ETS module disabled without entitlement');
check(CtEtsModule::setProfileField($org, 'ets_sezione_runts', 'APS')['error'] === 'not_entitled', 'cannot set ETS profile without entitlement');
check(CtEtsModule::profile($org) === array(), 'no ETS profile when not entitled');

// --- Grant ETS entitlement ---
CtEntitlement::grant($org, 'ETS');
check(CtEtsModule::isEnabled($org) === true, 'ETS module enabled once entitled');

// --- Profile fields via facts ---
$r1 = CtEtsModule::setProfileField($org, 'ets_sezione_runts', 'APS', 'owner@t');
check($r1['ok'], 'ETS field set as a fact');
check(CtEtsModule::profile($org)['ets_sezione_runts'] === 'APS', 'current profile reflects the fact');
check(CtEtsModule::setProfileField($org, 'ets_numero_iscrizione', '12345', 'owner@t')['ok'], 'second ETS field set');

// --- Facts historical (supersede, keep history) ---
CtEtsModule::setProfileField($org, 'ets_sezione_runts', 'ODV', 'owner@t');
check(CtEtsModule::profile($org)['ets_sezione_runts'] === 'ODV', 'current value updated to latest');
$hist = CtEtsModule::fieldHistory($org, 'ets_sezione_runts');
check(count($hist) === 2, 'history keeps both versions (append-only)');
$current = array_filter($hist, function ($h) { return (int) $h['is_current'] === 1; });
check(count($current) === 1, 'exactly one current fact for the field');
check($hist[0]['normalized_value'] === 'ODV' && (int) $hist[0]['is_current'] === 1, 'latest is current (ODV)');
check($hist[0]['supersedes_fact_id'] !== null, 'latest supersedes the previous fact');

// --- Validation ---
check(CtEtsModule::setProfileField($org, 'not_a_field', 'x', 'owner@t')['error'] === 'invalid_field', 'invalid ETS field rejected');
check(CtEtsModule::setProfileField($org, 'ets_sezione_runts', '', 'owner@t')['error'] === 'empty_value', 'empty value rejected');

// --- No duplicate organization master: profile lives in facts, no dedicated ETS table ---
$res = mysqli_query($db, "SHOW TABLES LIKE 'ct_ets_profile'");
check(!$res || mysqli_num_rows($res) === 0, 'no dedicated ETS profile table (fields via facts)');
$res2 = mysqli_query($db, "SHOW TABLES LIKE 'ct_organization_ets'");
check(!$res2 || mysqli_num_rows($res2) === 0, 'no duplicate organization-master table for ETS');

// cleanup
mysqli_query($db, "DELETE FROM ct_facts WHERE org_id = $org");
mysqli_query($db, "DELETE FROM ct_entitlements WHERE org_id = $org");
mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $org");

echo ($failures === 0 ? "ETS MODULE TEST PASS\n" : "ETS MODULE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
