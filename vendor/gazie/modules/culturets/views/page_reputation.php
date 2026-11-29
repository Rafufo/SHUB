<?php
/* CulturaETS — Reputazione & AI. Vars: $orgId. */
if (!CtReputation::isEnabled($orgId)) {
    echo '<div class="page-head"><div><h1 class="page-title">Reputazione &amp; AI</h1></div></div><div class="card empty"><div class="ico">'.ic('grid').'</div><h3>Modulo non attivo</h3><p>Il modulo richiede l\'add-on REPUTATION_AI nel piano dell\'organizzazione.</p></div>';
    return;
}
$new = !empty($_GET['new']);
if ($new): ?>
<div class="page-head"><div><h1 class="page-title">Nuova fonte</h1><div class="page-sub">Le credenziali si aggiungono dopo, cifrate a riposo.</div></div><a class="btn btn-ghost" href="app.php?r=reputation">Annulla</a></div>
<div class="card card-pad" style="max-width:620px">
  <form method="post" action="app.php?r=reputation"><?php echo ct_form_token(); ?><input type="hidden" name="_action" value="reputation_source_create">
    <div class="form-grid">
      <div class="field"><label>Tipo fonte *</label><select class="select" name="source_type"><option value="GOOGLE">Google</option><option value="FACEBOOK">Facebook</option><option value="TRIPADVISOR">TripAdvisor</option><option value="INSTAGRAM">Instagram</option><option value="RSS">RSS</option><option value="MANUAL">Manuale</option></select></div>
      <div class="field"><label>Nome *</label><input class="input" name="name" required placeholder="Es. Recensioni Google"></div>
    </div>
    <div class="form-actions"><a class="btn btn-ghost" href="app.php?r=reputation">Annulla</a><button class="btn btn-primary"><?php echo ic('plus'); ?> Aggiungi fonte</button></div>
  </form>
</div>
<?php return; endif;

$sources = CtReputation::sources($orgId);
$drafts = array();
if (method_exists('CtReputationCampaign', 'drafts')) { $drafts = CtReputationCampaign::drafts($orgId); }
?>
<div class="page-head"><div><h1 class="page-title">Reputazione &amp; AI</h1><div class="page-sub"><?php echo count($sources); ?> fonti · analisi locale (nessun dato verso cloud)</div></div><a class="btn btn-primary" href="app.php?r=reputation&new=1"><?php echo ic('plus'); ?> Nuova fonte</a></div>

<div class="card table-card">
  <div class="table-head"><h3>Fonti monitorate</h3></div>
  <?php if (empty($sources)): ?>
    <div class="empty"><div class="ico"><?php echo ic('grid'); ?></div><h3>Nessuna fonte</h3><p>Aggiungi fonti (Google, Facebook, RSS…) per raccogliere e analizzare menzioni e recensioni.</p><div style="margin-top:14px"><a class="btn btn-primary" href="app.php?r=reputation&new=1"><?php echo ic('plus'); ?> Aggiungi fonte</a></div></div>
  <?php else: ?>
    <table class="tbl"><thead><tr><th>Nome</th><th>Tipo</th><th>Sync</th><th>Ultimo sync</th><th>Stato</th></tr></thead><tbody>
    <?php foreach ($sources as $s):
      $syncL = array('IDLE' => 'badge-neutral', 'RUNNING' => 'badge-warn', 'OK' => 'badge-ok', 'ERROR' => 'badge-danger');
      $sc = isset($syncL[$s['sync_status']]) ? $syncL[$s['sync_status']] : 'badge-neutral'; ?>
      <tr><td class="cell-strong"><?php echo h($s['name']); ?></td><td class="cell-muted"><?php echo h($s['source_type']); ?></td><td><span class="badge <?php echo $sc; ?>"><span class="d"></span><?php echo h($s['sync_status']); ?></span></td><td class="cell-muted"><?php echo h($s['last_sync_at'] ?: '—'); ?></td><td><?php echo ((int) $s['active'] === 1) ? '<span class="badge badge-ok"><span class="d"></span>Attiva</span>' : '<span class="badge badge-neutral"><span class="d"></span>Sospesa</span>'; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</div>

<div class="card table-card" style="margin-top:18px">
  <div class="table-head"><h3>Campagne (bozze AI)</h3></div>
  <?php if (empty($drafts)): ?>
    <div class="empty" style="padding:30px"><p>Nessuna bozza di campagna. Le bozze sono generate localmente e richiedono approvazione umana prima della pubblicazione.</p></div>
  <?php else: ?>
    <table class="tbl"><thead><tr><th>Titolo</th><th>Stato</th></tr></thead><tbody>
    <?php foreach ($drafts as $d): ?><tr><td class="cell-strong"><?php echo h(isset($d['title']) ? $d['title'] : ('#' . $d['id'])); ?></td><td><span class="badge badge-brand"><span class="d"></span><?php echo h(isset($d['status']) ? $d['status'] : 'DRAFT'); ?></span></td></tr><?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</div>
<div class="note" style="margin-top:18px"><h3>AI locale e non vincolante</h3><p>Sentiment e bozze campagne sono elaborati in locale (Ollama). Le uscite AI sono bozze soggette ad approvazione: nessuna pubblicazione automatica, nessun dato inviato a servizi cloud.</p></div>
