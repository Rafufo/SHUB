<?php
/* CulturaETS — Volontari. Vars: $orgId. */
$new = !empty($_GET['new']);
$today = date('Y-m-d');
if ($new): ?>
<div class="page-head"><div><h1 class="page-title">Nuovo volontario</h1><div class="page-sub">Il profilo persona è riusato dall'anagrafica.</div></div><a class="btn btn-ghost" href="app.php?r=volontari">Annulla</a></div>
<div class="card card-pad" style="max-width:680px">
  <form method="post" action="app.php?r=volontari"><?php echo ct_form_token(); ?><input type="hidden" name="_action" value="volunteer_create">
    <div class="form-grid">
      <div class="field"><label>Rif. anagrafica (ID) *</label><input class="input" type="number" min="1" name="person_ref" required placeholder="Es. 4242"></div>
      <div class="field"><label>Inizio attività</label><input class="input" type="date" name="start_date" value="<?php echo $today; ?>"></div>
      <div class="field full"><label>Competenze</label><input class="input" name="skills" placeholder="Es. accoglienza, primo soccorso"></div>
      <div class="field full" style="flex-direction:row;align-items:center;gap:10px"><input type="checkbox" id="occ" name="occasional" value="1" style="width:18px;height:18px"><label for="occ" style="margin:0">Volontario occasionale</label></div>
    </div>
    <div class="form-actions"><a class="btn btn-ghost" href="app.php?r=volontari">Annulla</a><button class="btn btn-primary"><?php echo ic('plus'); ?> Registra volontario</button></div>
  </form>
</div>
<?php return; endif;

$vols = CtVolunteer::listForOrg($orgId);
?>
<div class="page-head"><div><h1 class="page-title">Volontari</h1><div class="page-sub"><?php echo count($vols); ?> volontari · assicurazioni, ore e rimborsi</div></div><a class="btn btn-primary" href="app.php?r=volontari&new=1"><?php echo ic('plus'); ?> Nuovo volontario</a></div>
<div class="card table-card">
  <?php if (empty($vols)): ?>
    <div class="empty"><div class="ico"><?php echo ic('heart'); ?></div><h3>Nessun volontario</h3><p>Registra i volontari: assicurazione, competenze, ore e rimborsi.</p><div style="margin-top:14px"><a class="btn btn-primary" href="app.php?r=volontari&new=1"><?php echo ic('plus'); ?> Registra il primo</a></div></div>
  <?php else: ?>
    <table class="tbl"><thead><tr><th>Volontario (rif.)</th><th>Tipo</th><th>Dal</th><th>Ore totali</th><th>Assicurato oggi</th><th>Competenze</th></tr></thead><tbody>
    <?php foreach ($vols as $v):
      $hours = CtVolunteer::totalHours($orgId, (int) $v['id']);
      $ins = CtVolunteer::isCoveredOn($orgId, (int) $v['id'], $today); ?>
      <tr>
        <td class="cell-strong">#<?php echo h($v['person_ref']); ?></td>
        <td><?php echo ((int) $v['occasional'] === 1) ? '<span class="badge badge-neutral"><span class="d"></span>Occasionale</span>' : '<span class="badge badge-brand"><span class="d"></span>Continuativo</span>'; ?></td>
        <td class="cell-muted"><?php echo h($v['start_date'] ?: '—'); ?></td>
        <td class="cell-strong"><?php echo rtrim(rtrim(number_format($hours, 2, ',', '.'), '0'), ','); ?></td>
        <td><?php echo $ins ? '<span class="badge badge-ok"><span class="d"></span>Sì</span>' : '<span class="badge badge-warn"><span class="d"></span>No</span>'; ?></td>
        <td class="cell-muted"><?php echo h($v['skills'] ?: '—'); ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</div>
