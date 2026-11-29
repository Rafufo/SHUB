<?php
/*
 * CulturaETS — transparency / social-reporting visibility test.
 * selectable publishable data, draft AI text only if used, privacy.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtTransparency.php');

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
$A = 990570;
$B = 990571;
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_transparency_items WHERE org_id = $o");
}

// --- Create items; select which are publishable ---
$pub = CtTransparency::upsertItem($A, 'bilancio', 'entrate_totali', array('label' => 'Entrate totali', 'value' => 120000, 'publishable' => true));
$priv = CtTransparency::upsertItem($A, 'attivita', 'note_interne', array('label' => 'Note interne', 'value' => 'riservato', 'publishable' => false));
check($pub['ok'] && $priv['ok'], 'items created');

// --- Selectable publishable data ---
$data = CtTransparency::publishableData($A);
check(count($data) === 1 && $data[0]['item_key'] === 'entrate_totali', 'only items marked publishable are exposed');

// toggle publishability
$id2 = $priv['id'];
check(CtTransparency::setPublishable($A, $id2, true)['ok'], 'item made publishable');
check(count(CtTransparency::publishableData($A)) === 2, 'newly published item now exposed');

// --- Privacy: PII item cannot be published ---
$piiUp = CtTransparency::upsertItem($A, 'soci', 'elenco_soci', array('label' => 'Elenco soci', 'value' => array('Mario', 'Lucia'), 'contains_pii' => true, 'publishable' => true));
check($piiUp['error'] === 'pii_not_publishable', 'cannot create a publishable item containing PII');
$pii = CtTransparency::upsertItem($A, 'soci', 'elenco_soci', array('label' => 'Elenco soci', 'contains_pii' => true, 'publishable' => false));
check($pii['ok'], 'PII item created as non-publishable');
check(CtTransparency::setPublishable($A, $pii['id'], true)['error'] === 'pii_not_publishable', 'cannot publish a PII item');
$keys = array_map(function ($d) { return $d['item_key']; }, CtTransparency::publishableData($A));
check(!in_array('elenco_soci', $keys, true), 'PII item never appears in publishable data');

// --- AI draft only if used ---
$firstPubId = $pub['id'];
$before = CtTransparency::publishableData($A);
$aiBefore = null;
foreach ($before as $d) {
    if ($d['item_key'] === 'entrate_totali') {
        $aiBefore = $d['ai_draft'];
    }
}
check($aiBefore === null, 'no AI draft present unless generated');
check(CtTransparency::setAiDraft($A, $firstPubId, 'Nel 2025 le entrate sono state pari a 120.000 euro.')['ok'], 'AI draft stored when used');
$after = CtTransparency::publishableData($A);
$aiAfter = null;
foreach ($after as $d) {
    if ($d['item_key'] === 'entrate_totali') {
        $aiAfter = $d['ai_draft'];
    }
}
check(is_string($aiAfter) && strpos($aiAfter, '120.000') !== false, 'AI draft exposed only after being generated');
check(CtTransparency::find($A, $firstPubId)['ai_generated'] == 1, 'ai_generated flag set');
// clear
CtTransparency::setAiDraft($A, $firstPubId, '', false);
check(CtTransparency::find($A, $firstPubId)['ai_draft'] === null && CtTransparency::find($A, $firstPubId)['ai_generated'] == 0, 'AI draft cleared when not used');

// --- Validation ---
check(CtTransparency::upsertItem($A, '', 'x', array())['error'] === 'missing_key', 'missing section/key rejected');

// --- Tenant scoping ---
check(CtTransparency::publishableData($B) === array(), 'publishable data tenant-scoped');
check(CtTransparency::find($B, $firstPubId) === null, 'cannot read another tenant item');

// cleanup
foreach (array($A, $B) as $o) {
    mysqli_query($db, "DELETE FROM ct_transparency_items WHERE org_id = $o");
}

echo ($failures === 0 ? "VISIBILITY TEST PASS\n" : "VISIBILITY TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
