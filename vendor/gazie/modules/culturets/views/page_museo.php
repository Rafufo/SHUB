<?php
/* CulturaETS — Museo. Vars: $orgId. */
if (!CtMuseum::isEnabled($orgId)) {
    echo '<div class="page-head"><div><h1 class="page-title">Museo</h1></div></div><div class="card empty"><div class="ico">'.ic('building').'</div><h3>Modulo non attivo</h3><p>Il modulo Museo richiede l\'add-on MUSEO nel piano dell\'organizzazione.</p></div>';
    return;
}
$mode = isset($_GET['new']) ? $_GET['new'] : '';
$collId = isset($_GET['collection']) ? (int) $_GET['collection'] : 0;
$collections = CtMuseum::collections($orgId);

if ($mode === 'collection'): ?>
<div class="page-head"><div><h1 class="page-title">Nuova collezione</h1></div><a class="btn btn-ghost" href="app.php?r=museo">Annulla</a></div>
<div class="card card-pad" style="max-width:640px">
  <form method="post" action="app.php?r=museo"><?php echo ct_form_token(); ?><input type="hidden" name="_action" value="museum_collection_create">
    <div class="form-grid"><div class="field full"><label>Nome collezione *</label><input class="input" name="name" required placeholder="Es. Reperti archeologici"></div>
    <div class="field full"><label>Descrizione</label><textarea class="textarea" name="description"></textarea></div></div>
    <div class="form-actions"><a class="btn btn-ghost" href="app.php?r=museo">Annulla</a><button class="btn btn-primary"><?php echo ic('plus'); ?> Crea collezione</button></div>
  </form>
</div>
<?php return; endif;

if ($mode === 'record' && $collId): ?>
<div class="page-head"><div><h1 class="page-title">Nuova scheda</h1><div class="page-sub">Bozza catalografica (workflow: bozza → pubblicata).</div></div><a class="btn btn-ghost" href="app.php?r=museo&collection=<?php echo $collId; ?>">Annulla</a></div>
<div class="card card-pad" style="max-width:680px">
  <form method="post" action="app.php?r=museo"><?php echo ct_form_token(); ?><input type="hidden" name="_action" value="museum_record_create"><input type="hidden" name="collection_id" value="<?php echo $collId; ?>">
    <div class="form-grid">
      <div class="field"><label>N. inventario</label><input class="input" name="inventory_no" placeholder="INV-001"></div>
      <div class="field"><label>Tipo oggetto</label><input class="input" name="object_type" placeholder="Es. anfora"></div>
      <div class="field full"><label>Titolo</label><input class="input" name="title" placeholder="Denominazione dell'oggetto"></div>
      <div class="field full"><label>Descrizione</label><textarea class="textarea" name="description"></textarea></div>
    </div>
    <div class="form-actions"><a class="btn btn-ghost" href="app.php?r=museo&collection=<?php echo $collId; ?>">Annulla</a><button class="btn btn-primary"><?php echo ic('plus'); ?> Crea scheda</button></div>
  </form>
</div>
<?php return; endif;

if ($collId):
  $coll = null; foreach ($collections as $c) { if ((int) $c['id'] === $collId) { $coll = $c; } }
  $records = CtMuseum::records($orgId, $collId); ?>
<div class="page-head"><div><h1 class="page-title"><?php echo h($coll ? $coll['name'] : 'Collezione'); ?></h1><div class="page-sub"><?php echo count($records); ?> schede catalografiche</div></div>
  <div style="display:flex;gap:10px"><a class="btn btn-ghost" href="app.php?r=museo">← Collezioni</a><a class="btn btn-primary" href="app.php?r=museo&new=record&collection=<?php echo $collId; ?>"><?php echo ic('plus'); ?> Nuova scheda</a></div></div>
<div class="card table-card">
  <?php if (empty($records)): ?>
    <div class="empty"><div class="ico"><?php echo ic('file'); ?></div><h3>Nessuna scheda</h3><p>Cataloga il primo oggetto di questa collezione.</p></div>
  <?php else: ?>
    <table class="tbl"><thead><tr><th>Inventario</th><th>Titolo</th><th>Tipo</th><th>Stato</th></tr></thead><tbody>
    <?php foreach ($records as $r):
      $st = array('DRAFT' => array('Bozza', 'badge-warn'), 'PUBLISHED' => array('Pubblicata', 'badge-ok'), 'ARCHIVED' => array('Archiviata', 'badge-neutral'));
      $sc = isset($st[$r['status']]) ? $st[$r['status']] : array($r['status'], 'badge-neutral'); ?>
      <tr><td class="cell-strong"><?php echo h($r['inventory_no'] ?: '—'); ?></td><td><?php echo h($r['title'] ?: '—'); ?></td><td class="cell-muted"><?php echo h($r['object_type'] ?: '—'); ?></td><td><span class="badge <?php echo $sc[1]; ?>"><span class="d"></span><?php echo h($sc[0]); ?></span></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</div>
<?php return; endif; ?>

<div class="page-head"><div><h1 class="page-title">Museo</h1><div class="page-sub"><?php echo count($collections); ?> collezioni · catalogo, prestiti, conservazione</div></div><a class="btn btn-primary" href="app.php?r=museo&new=collection"><?php echo ic('plus'); ?> Nuova collezione</a></div>
<?php if (empty($collections)): ?>
  <div class="card empty"><div class="ico"><?php echo ic('building'); ?></div><h3>Nessuna collezione</h3><p>Crea una collezione per iniziare a catalogare.</p><div style="margin-top:14px"><a class="btn btn-primary" href="app.php?r=museo&new=collection"><?php echo ic('plus'); ?> Crea collezione</a></div></div>
<?php else: ?>
  <div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(280px,1fr))">
  <?php foreach ($collections as $c):
    $n = count(CtMuseum::records($orgId, (int) $c['id'])); ?>
    <a class="card card-pad" href="app.php?r=museo&collection=<?php echo (int) $c['id']; ?>" style="display:flex;align-items:center;gap:14px">
      <span class="ico" style="width:38px;height:38px;border-radius:10px;background:var(--panel-2);color:var(--brand);display:grid;place-items:center"><?php echo ic('building'); ?></span>
      <span style="flex:1"><span class="cell-strong" style="display:block"><?php echo h($c['name']); ?></span><span class="cell-muted" style="font-size:.84rem"><?php echo $n; ?> schede</span></span><?php echo ic('arrow'); ?>
    </a>
  <?php endforeach; ?>
  </div>
<?php endif; ?>
