<?php
/*
 * CulturaETS — campaign human approval workflow test.
 * draft/review/approved/scheduled/published/results, no autopublish without approval.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtCampaignWorkflow.php');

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
$A = 990750;
mysqli_query($db, "DELETE FROM ct_reputation_campaigns WHERE org_id = $A");

function newDraft($db, $org)
{
    mysqli_query($db, "INSERT INTO ct_reputation_campaigns (org_id, title, horizon_days, status, created_at) VALUES ($org, 'Campagna', 30, 'DRAFT', NOW())");
    return (int) mysqli_insert_id($db);
}

$id = newDraft($db, $A);

// --- No autopublish: cannot publish/schedule/approve straight from DRAFT ---
check(CtCampaignWorkflow::publish($A, $id)['error'] === 'not_scheduled', 'cannot publish a DRAFT (no autopublish)');
check(CtCampaignWorkflow::schedule($A, $id, '2025-07-01')['error'] === 'invalid_transition', 'cannot schedule a DRAFT (must be approved first)');

// --- Full happy path ---
check(CtCampaignWorkflow::submitForReview($A, $id, 'editor@a')['ok'] && CtCampaignWorkflow::find($A, $id)['status'] === 'IN_REVIEW', 'draft submitted for review');
check(CtCampaignWorkflow::approve($A, $id, '')['error'] === 'approver_required', 'approval requires an approver');
check(CtCampaignWorkflow::approve($A, $id, 'manager@a')['ok'] && CtCampaignWorkflow::find($A, $id)['approved_by'] === 'manager@a', 'approved by a human');
check(CtCampaignWorkflow::publish($A, $id)['error'] === 'not_scheduled', 'approved-but-not-scheduled cannot publish');
check(CtCampaignWorkflow::schedule($A, $id, '2025-07-01 09:00:00')['ok'] && CtCampaignWorkflow::find($A, $id)['scheduled_at'] === '2025-07-01 09:00:00', 'scheduled');
check(CtCampaignWorkflow::publish($A, $id, '2025-07-01 09:05:00')['ok'], 'published after scheduling+approval');
$pub = CtCampaignWorkflow::find($A, $id);
check($pub['status'] === 'PUBLISHED' && $pub['published_at'] === '2025-07-01 09:05:00', 'published_at recorded');

// --- Results only on published ---
check(CtCampaignWorkflow::recordResults($A, $id, array('new_reviews' => 12, 'avg_rating_delta' => 0.2))['ok'], 'results recorded on published campaign');
check(strpos(CtCampaignWorkflow::find($A, $id)['results'], 'new_reviews') !== false, 'results stored');
check(CtCampaignWorkflow::submitForReview($A, $id)['error'] === 'invalid_transition', 'published is terminal (no re-review)');

// --- Rejection path ---
$id2 = newDraft($db, $A);
CtCampaignWorkflow::submitForReview($A, $id2);
check(CtCampaignWorkflow::reject($A, $id2, 'manager@a')['ok'] && CtCampaignWorkflow::find($A, $id2)['status'] === 'REJECTED', 'campaign rejected in review');
check(CtCampaignWorkflow::publish($A, $id2)['error'] === 'not_scheduled', 'rejected campaign cannot be published');
check(CtCampaignWorkflow::submitForReview($A, $id2)['error'] === 'invalid_transition', 'rejected cannot be resubmitted directly (must go DRAFT)');
check(CtCampaignWorkflow::find($A, $id2)['status'] === 'REJECTED', 'still rejected');

// --- recordResults blocked before publish ---
$id3 = newDraft($db, $A);
check(CtCampaignWorkflow::recordResults($A, $id3, 'x')['error'] === 'not_published', 'cannot record results before publish');

// --- Guard: a manually-scheduled campaign without approver cannot publish ---
$id4 = newDraft($db, $A);
mysqli_query($db, "UPDATE ct_reputation_campaigns SET status='SCHEDULED', scheduled_at='2025-01-01 00:00:00' WHERE id=$id4"); // forced, no approved_by
check(CtCampaignWorkflow::publish($A, $id4)['error'] === 'not_approved', 'scheduled without an approver still cannot publish');

// --- Tenant scoping ---
check(CtCampaignWorkflow::find(999999, $id) === null, 'workflow tenant-scoped');

// cleanup
mysqli_query($db, "DELETE FROM ct_reputation_campaigns WHERE org_id = $A");

echo ($failures === 0 ? "CAMPAIGN WORKFLOW TEST PASS\n" : "CAMPAIGN WORKFLOW TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
