<?php
/*
 * CulturaETS — fundraising test.
 * campaign/goal/cost/donations, CRM/anagrafiche reused, metrics.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtFundraising.php');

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
$A = 990560;
$B = 990561;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_donations WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_fundraising_campaigns WHERE org_id = $o");
}

// --- Campaign with goal + cost ---
$c = CtFundraising::createCampaign($A, array('title' => 'Raccolta Natale', 'goal_amount' => 10000, 'cost' => 1000, 'start_date' => '2025-11-01', 'end_date' => '2025-12-31'));
check($c['ok'], 'campaign created');
$cid = $c['id'];
$cf = CtFundraising::find($A, $cid);
check((float) $cf['goal_amount'] === 10000.0 && (float) $cf['cost'] === 1000.0, 'goal + cost persisted');

// --- Donations, reusing anagrafica donor refs (CRM reuse); anonymous allowed ---
check(CtFundraising::recordDonation($A, $cid, array('amount' => 500, 'donor_ref' => 4242, 'donated_at' => '2025-11-05', 'method' => 'bonifico'))['ok'], 'donation from donor 4242');
check(CtFundraising::recordDonation($A, $cid, array('amount' => 300, 'donor_ref' => 4242, 'donated_at' => '2025-11-10'))['ok'], 'second donation same donor');
check(CtFundraising::recordDonation($A, $cid, array('amount' => 1200, 'donor_ref' => 5555, 'donated_at' => '2025-11-15'))['ok'], 'donation from donor 5555');
check(CtFundraising::recordDonation($A, $cid, array('amount' => 100, 'donated_at' => '2025-11-20'))['ok'], 'anonymous donation (no donor_ref)');

// donations table stores no donor master fields
$cols = array();
$res = mysqli_query($db, "SHOW COLUMNS FROM ct_donations");
while ($res && ($col = mysqli_fetch_assoc($res))) {
    $cols[] = strtolower($col['Field']);
}
check(!in_array('donor_name', $cols, true) && !in_array('email', $cols, true) && in_array('donor_ref', $cols, true), 'donations reference anagrafica (no donor master duplication)');

// --- Metrics ---
$m = CtFundraising::campaignMetrics($A, $cid);
check($m['raised'] === 2100.0 && $m['donations'] === 4, 'raised = 2100 over 4 donations');
check($m['distinct_donors'] === 2 && $m['anonymous_donations'] === 1, 'distinct donors = 2 (+ 1 anonymous)');
check($m['net'] === 1100.0, 'net = raised - cost');
check($m['goal_progress'] === 0.21, 'goal progress = 2100/10000');
check($m['average_donation'] === 525.0, 'average donation = 2100/4');
check($m['roi'] === 2.1, 'ROI = raised/cost = 2100/1000');

// --- Validation ---
check(CtFundraising::createCampaign($A, array('title' => ''))['error'] === 'missing_title', 'missing title rejected');
check(CtFundraising::createCampaign($A, array('title' => 'X', 'goal_amount' => -1))['error'] === 'invalid_amount', 'negative goal rejected');
check(CtFundraising::recordDonation($A, $cid, array('amount' => 0))['error'] === 'invalid_amount', 'non-positive donation rejected');
check(CtFundraising::recordDonation($A, 999999, array('amount' => 10))['error'] === 'campaign_not_found', 'donation requires an existing campaign');

// --- Zero-goal campaign: goal progress null (no divide by zero) ---
$c2 = CtFundraising::createCampaign($A, array('title' => 'Senza obiettivo'))['id'];
CtFundraising::recordDonation($A, $c2, array('amount' => 50));
$m2 = CtFundraising::campaignMetrics($A, $c2);
check($m2['goal_progress'] === null && $m2['roi'] === null, 'no goal/cost -> null progress/ROI (no fake values)');
check($m2['average_donation'] === 50.0, 'average still computed');

// --- Tenant scoping ---
check(CtFundraising::find($B, $cid) === null, 'cannot read another tenant campaign');
check(CtFundraising::campaignMetrics($B, $cid) === null, 'metrics tenant-scoped');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_donations WHERE org_id = $o");
    mysqli_query($db, "DELETE FROM ct_fundraising_campaigns WHERE org_id = $o");
}

echo ($failures === 0 ? "FUNDRAISING TEST PASS\n" : "FUNDRAISING TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
