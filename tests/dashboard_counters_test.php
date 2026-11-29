<?php
/*
 * CulturaETS — dashboard counter query layer test.
 * real tenant-scoped counts/totals, empty state zeros (not fake), cross-tenant isolation.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtSubscription.php');
require($M . '/CtDashboard.php');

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
$CIDA = 99963;
$CIDB = 99964;
foreach (array($CIDA, $CIDB) as $cid) {
    $o = CtOrganization::byCompanyId($cid);
    if ($o) {
        $oid = (int) $o['id'];
        foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_invites', 'ct_documents', 'ct_document_versions', 'ct_timeline_events', 'ct_runts_snapshots') as $t) {
            mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
        }
        mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
    }
}
$A = CtOrganization::create('Org A', $CIDA);
$B = CtOrganization::create('Org B', $CIDB);

// --- Empty organization: real zeros, subscription 'none' ---
$empty = CtDashboard::counters($B);
check($empty['members_active'] === 0 && $empty['documents'] === 0 && $empty['timeline_events'] === 0, 'empty org reports real zeros');
check($empty['subscription_status'] === 'none', 'no subscription -> "none" (not a fake value)');
check($empty['runts_matched'] === 0, 'no RUNTS snapshot -> 0');

// --- Populate Org A with real rows ---
CtMembership::addOwner($A, 'owner@a.test');
CtMembership::add($A, 'seg@a.test', 'SEGRETERIA');
CtMembership::add($A, 'inactive@a.test', 'READ_ONLY');
mysqli_query($db, "UPDATE ct_organization_users SET active = 0 WHERE org_id = $A AND gazie_user_name = 'inactive@a.test'");
CtSubscription::upsert($A, array('status' => 'active'));
mysqli_query($db, "INSERT INTO ct_invites (org_id, email, role, token_hash, status, expires_at, created_at) VALUES ($A,'x@a.test','READ_ONLY','" . str_repeat('a', 64) . "','pending',DATE_ADD(NOW(),INTERVAL 7 DAY),NOW())");
mysqli_query($db, "INSERT INTO ct_invites (org_id, email, role, token_hash, status, expires_at, created_at) VALUES ($A,'y@a.test','READ_ONLY','" . str_repeat('b', 64) . "','accepted',NOW(),NOW())");
mysqli_query($db, "INSERT INTO ct_documents (org_id, doc_key, doc_type, created_at) VALUES ($A,'statuto','STATUTO',NOW())");
mysqli_query($db, "INSERT INTO ct_document_versions (org_id, document_id, version_no, safe_filename, stored_path, sha256, processing_status, created_at) VALUES ($A,1,1,'a.pdf','x','s1','processing',NOW())");
mysqli_query($db, "INSERT INTO ct_document_versions (org_id, document_id, version_no, safe_filename, stored_path, sha256, processing_status, created_at) VALUES ($A,1,2,'b.pdf','y','s2','ready',NOW())");
mysqli_query($db, "INSERT INTO ct_timeline_events (org_id, event_type, field, old_value, new_value, source, occurred_at) VALUES ($A,'fact_changed','denominazione',NULL,'Org A','review',NOW())");
mysqli_query($db, "INSERT INTO ct_runts_snapshots (org_id, codice_fiscale, denomination, is_current, observed_at) VALUES ($A,'01234567897','Org A',1,NOW())");

$c = CtDashboard::counters($A);
check($c['members_active'] === 2, 'members_active counts only active memberships');
check($c['invites_pending'] === 1, 'invites_pending counts only pending invites');
check($c['documents'] === 1, 'documents counts org documents');
check($c['documents_processing'] === 1, 'documents_processing counts only unfinished versions');
check($c['timeline_events'] === 1, 'timeline_events counted');
check($c['subscription_status'] === 'active', 'subscription status reflects real row');
check($c['runts_matched'] === 1, 'runts_matched set when a current snapshot exists');

// --- Cross-tenant isolation: Org B still all zeros ---
$cb = CtDashboard::counters($B);
check($cb['members_active'] === 0 && $cb['invites_pending'] === 0 && $cb['documents'] === 0 && $cb['timeline_events'] === 0, 'counters are tenant-scoped (Org B unaffected by Org A rows)');
check($cb['runts_matched'] === 0 && $cb['subscription_status'] === 'none', 'Org B empty state intact');

// --- Individual accessors agree with the bundle ---
check(CtDashboard::membersActive($A) === 2 && CtDashboard::documentsProcessing($A) === 1, 'individual accessors match');

// cleanup
foreach (array($A, $B) as $oid) {
    foreach (array('ct_organization_users', 'ct_subscriptions', 'ct_invites', 'ct_documents', 'ct_document_versions', 'ct_timeline_events', 'ct_runts_snapshots') as $t) {
        mysqli_query($db, "DELETE FROM $t WHERE org_id = $oid");
    }
    mysqli_query($db, "DELETE FROM ct_organizations WHERE id = $oid");
}

echo ($failures === 0 ? "DASHBOARD COUNTERS TEST PASS\n" : "DASHBOARD COUNTERS TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
