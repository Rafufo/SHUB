<?php
/* CulturaETS — Biblioteca. Vars: $orgId. */
if (!CtLibrary::isEnabled($orgId)) {
    echo '<div class="page-head"><div><h1 class="page-title">Biblioteca</h1></div></div><div class="card empty"><div class="ico">'.ic('book').'</div><h3>Modulo non attivo</h3><p>Il modulo Biblioteca richiede l\'add-on BIBLIOTECA nel piano dell\'organizzazione.</p></div>';
    return;
}
$new = !empty($_GET['new']);
if ($new): ?>
<div class="page-head"><div><h1 class="page-title">Nuovo record bibliografico</h1></div><a class="btn btn-ghost" href="app.php?r=biblioteca">Annulla</a></div>
<div class="card card-pad" style="max-width:720px">
  <form method="post" action="app.php?r=biblioteca"><?php echo ct_form_token(); ?><input type="hidden" name="_action" value="library_record_create">
    <div class="form-grid">
      <div class="field full"><label>Titolo *</label><input class="input" name="title" required placeholder="Titolo dell'opera"></div>
      <div class="field"><label>Tipo</label><select class="select" name="record_type"><option value="BOOK">Libro</option><option value="PERIODICAL">Periodico</option><option value="MANUSCRIPT">Manoscritto</option><option value="AUDIOVISUAL">Audiovisivo</option><option value="MAP">Mappa</option><option value="OTHER">Altro</option></select></div>
      <div class="field"><label>Lingua</label><input class="input" name="language" placeholder="it"></div>
      <div class="field"><label>Editore</label><input class="input" name="publisher"></div>
      <div class="field"><label>Anno</label><input class="input" type="number" name="pub_year" placeholder="2026"></div>
      <div class="field"><label>ISBN</label><input class="input" name="isbn" placeholder="978-…"></div>
      <div class="field"><label>ISSN</label><input class="input" name="issn" placeholder="NNNN-NNNN"></div>
    </div>
    <div class="form-actions"><a class="btn btn-ghost" href="app.php?r=biblioteca">Annulla</a><button class="btn btn-primary"><?php echo ic('plus'); ?> Crea record</button></div>
  </form>
</div>
<?php return; endif;

$records = CtLibrary::listForOrg($orgId);
$typeLbl = array('BOOK' => 'Libro', 'PERIODICAL' => 'Periodico', 'MANUSCRIPT' => 'Manoscritto', 'AUDIOVISUAL' => 'Audiovisivo', 'MAP' => 'Mappa', 'OTHER' => 'Altro');
?>
<div class="page-head"><div><h1 class="page-title">Biblioteca</h1><div class="page-sub"><?php echo count($records); ?> record bibliografici</div></div><a class="btn btn-primary" href="app.php?r=biblioteca&new=1"><?php echo ic('plus'); ?> Nuovo record</a></div>
<div class="card table-card">
  <?php if (empty($records)): ?>
    <div class="empty"><div class="ico"><?php echo ic('book'); ?></div><h3>Catalogo vuoto</h3><p>Aggiungi il primo record bibliografico (poi le copie in inventario).</p><div style="margin-top:14px"><a class="btn btn-primary" href="app.php?r=biblioteca&new=1"><?php echo ic('plus'); ?> Nuovo record</a></div></div>
  <?php else: ?>
    <table class="tbl"><thead><tr><th>Titolo</th><th>Tipo</th><th>Editore</th><th>Anno</th><th>ISBN</th></tr></thead><tbody>
    <?php foreach ($records as $r): ?>
      <tr><td class="cell-strong"><?php echo h($r['title']); ?></td><td><span class="badge badge-neutral"><span class="d"></span><?php echo h(isset($typeLbl[$r['record_type']]) ? $typeLbl[$r['record_type']] : $r['record_type']); ?></span></td><td class="cell-muted"><?php echo h($r['publisher'] ?: '—'); ?></td><td class="cell-muted"><?php echo h($r['pub_year'] ?: '—'); ?></td><td class="cell-muted"><?php echo h($r['isbn'] ?: '—'); ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</div>
