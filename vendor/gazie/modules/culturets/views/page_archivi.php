<?php
/* CulturaETS — Archivi. Vars: $orgId. */
$new = !empty($_GET['new']);
$nodeId = isset($_GET['node']) ? (int) $_GET['node'] : 0;
$parentId = isset($_GET['parent']) ? (int) $_GET['parent'] : 0;
$visLbl = array('PUBLIC' => array('Pubblico', 'badge-ok'), 'INTERNAL' => array('Interno', 'badge-brand'), 'RESTRICTED' => array('Riservato', 'badge-warn'));

if ($new):
  $isRoot = ($parentId === 0);
  $levels = $isRoot ? array('FONDS' => 'Fondo') : array('SERIES' => 'Serie', 'SUBSERIES' => 'Sottoserie', 'FILE' => 'Fascicolo', 'ITEM' => 'Unità'); ?>
<div class="page-head"><div><h1 class="page-title"><?php echo $isRoot ? 'Nuovo fondo' : 'Nuovo nodo'; ?></h1><div class="page-sub">Gerarchia ISAD: fondo → serie → sottoserie → fascicolo → unità.</div></div><a class="btn btn-ghost" href="app.php?r=archivi<?php echo $parentId ? '&node=' . $parentId : ''; ?>">Annulla</a></div>
<div class="card card-pad" style="max-width:680px">
  <form method="post" action="app.php?r=archivi"><?php echo ct_form_token(); ?><input type="hidden" name="_action" value="archive_node_create"><?php if ($parentId): ?><input type="hidden" name="parent_id" value="<?php echo $parentId; ?>"><?php endif; ?>
    <div class="form-grid">
      <div class="field"><label>Livello *</label><select class="select" name="level" required><?php foreach ($levels as $k => $v): ?><option value="<?php echo $k; ?>"><?php echo h($v); ?></option><?php endforeach; ?></select></div>
      <div class="field"><label>Segnatura</label><input class="input" name="code" placeholder="Es. FS.1"></div>
      <div class="field full"><label>Titolo *</label><input class="input" name="title" required></div>
      <div class="field"><label>Estremi: da</label><input class="input" type="date" name="date_start"></div>
      <div class="field"><label>a</label><input class="input" type="date" name="date_end"></div>
      <div class="field"><label>Visibilità</label><select class="select" name="visibility"><option value="INTERNAL">Interno</option><option value="PUBLIC">Pubblico</option><option value="RESTRICTED">Riservato</option></select></div>
    </div>
    <div class="form-actions"><a class="btn btn-ghost" href="app.php?r=archivi<?php echo $parentId ? '&node=' . $parentId : ''; ?>">Annulla</a><button class="btn btn-primary"><?php echo ic('plus'); ?> Crea nodo</button></div>
  </form>
</div>
<?php return; endif;

if ($nodeId):
  $node = CtArchive::find($orgId, $nodeId);
  $path = CtArchive::path($orgId, $nodeId);
  $children = CtArchive::children($orgId, $nodeId);
  $crumbs = array(); foreach ($path as $pn) { $crumbs[] = '<a href="app.php?r=archivi&node=' . (int) $pn['id'] . '" style="color:var(--brand)">' . h($pn['title']) . '</a>'; } ?>
<div class="page-head"><div><h1 class="page-title"><?php echo h($node ? $node['title'] : 'Nodo'); ?></h1><div class="page-sub"><a href="app.php?r=archivi" style="color:var(--muted)">Archivi</a> / <?php echo implode(' / ', $crumbs); ?></div></div>
  <a class="btn btn-primary" href="app.php?r=archivi&new=1&parent=<?php echo $nodeId; ?>"><?php echo ic('plus'); ?> Nodo figlio</a></div>
<div class="card table-card">
  <?php if (empty($children)): ?>
    <div class="empty"><div class="ico"><?php echo ic('inbox'); ?></div><h3>Nessun nodo figlio</h3><p>Aggiungi serie, fascicoli o unità sotto questo nodo.</p></div>
  <?php else: ?>
    <table class="tbl"><thead><tr><th>Titolo</th><th>Livello</th><th>Segnatura</th><th>Estremi</th><th>Visibilità</th></tr></thead><tbody>
    <?php foreach ($children as $c):
      $vc = isset($visLbl[$c['visibility']]) ? $visLbl[$c['visibility']] : array($c['visibility'], 'badge-neutral'); ?>
      <tr><td class="cell-strong"><a href="app.php?r=archivi&node=<?php echo (int) $c['id']; ?>"><?php echo h($c['title']); ?></a></td><td class="cell-muted"><?php echo h($c['level']); ?></td><td class="cell-muted"><?php echo h($c['code'] ?: '—'); ?></td><td class="cell-muted">—</td><td><span class="badge <?php echo $vc[1]; ?>"><span class="d"></span><?php echo h($vc[0]); ?></span></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</div>
<?php return; endif;

$fonds = CtArchive::children($orgId, null);
?>
<div class="page-head"><div><h1 class="page-title">Archivi</h1><div class="page-sub"><?php echo count($fonds); ?> fondi · gerarchia e ricerca</div></div><a class="btn btn-primary" href="app.php?r=archivi&new=1"><?php echo ic('plus'); ?> Nuovo fondo</a></div>
<div class="card table-card">
  <?php if (empty($fonds)): ?>
    <div class="empty"><div class="ico"><?php echo ic('inbox'); ?></div><h3>Nessun fondo</h3><p>Crea il primo fondo archivistico; poi serie, fascicoli e unità.</p><div style="margin-top:14px"><a class="btn btn-primary" href="app.php?r=archivi&new=1"><?php echo ic('plus'); ?> Crea fondo</a></div></div>
  <?php else: ?>
    <table class="tbl"><thead><tr><th>Fondo</th><th>Segnatura</th><th>Visibilità</th></tr></thead><tbody>
    <?php foreach ($fonds as $f):
      $vc = isset($visLbl[$f['visibility']]) ? $visLbl[$f['visibility']] : array($f['visibility'], 'badge-neutral'); ?>
      <tr><td class="cell-strong"><a href="app.php?r=archivi&node=<?php echo (int) $f['id']; ?>"><?php echo h($f['title']); ?></a></td><td class="cell-muted"><?php echo h($f['code'] ?: '—'); ?></td><td><span class="badge <?php echo $vc[1]; ?>"><span class="d"></span><?php echo h($vc[0]); ?></span></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</div>
