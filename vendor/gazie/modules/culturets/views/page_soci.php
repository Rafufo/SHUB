<?php
/* CulturaETS — Soci (list + create). Vars: $orgId, $user, $tenant. */
$new = !empty($_GET['new']);
if ($new):
?>
<div class="page-head">
  <div><h1 class="page-title">Nuovo socio</h1><div class="page-sub">Registra un'adesione (l'anagrafica persona è riusata dal gestionale).</div></div>
  <a class="btn btn-ghost" href="app.php?r=soci">Annulla</a>
</div>
<div class="card card-pad" style="max-width:680px">
  <form method="post" action="app.php?r=soci">
    <?php echo ct_form_token(); ?><input type="hidden" name="_action" value="socio_create">
    <div class="form-grid">
      <div class="field"><label>Rif. anagrafica (ID persona) *</label><input class="input" type="number" min="1" name="person_ref" required placeholder="Es. 4242"><span class="hint">ID del contatto in anagrafica (nessuna duplicazione dei dati).</span></div>
      <div class="field"><label>Categoria *</label>
        <select class="select" name="category">
          <option value="ordinario">Ordinario</option>
          <option value="sostenitore">Sostenitore</option>
          <option value="onorario">Onorario</option>
          <option value="volontario">Volontario</option>
        </select>
      </div>
      <div class="field"><label>Piano quota</label><input class="input" name="fee_plan" placeholder="Es. standard"></div>
      <div class="field"><label>Data richiesta</label><input class="input" type="date" name="requested_at"></div>
      <div class="field full" style="flex-direction:row;align-items:center;gap:10px">
        <input type="checkbox" id="ve" name="voting_eligible" value="1" style="width:18px;height:18px"><label for="ve" style="margin:0">Diritto di voto</label>
        <span style="width:20px"></span>
        <input type="checkbox" id="an" name="admit_now" value="1" style="width:18px;height:18px"><label for="an" style="margin:0">Ammetti subito</label>
      </div>
    </div>
    <div class="form-actions">
      <a class="btn btn-ghost" href="app.php?r=soci">Annulla</a>
      <button class="btn btn-primary" type="submit"><?php echo ic('plus'); ?> Registra socio</button>
    </div>
  </form>
</div>
<?php
return;
endif;

$soci = CtSocio::listForOrg($orgId);
$active = 0; foreach ($soci as $s) { if ($s['status'] === 'ADMITTED') { $active++; } }
?>
<div class="page-head">
  <div><h1 class="page-title">Soci</h1><div class="page-sub"><?php echo count($soci); ?> adesioni · <?php echo $active; ?> attive</div></div>
  <a class="btn btn-primary" href="app.php?r=soci&new=1"><?php echo ic('plus'); ?> Nuovo socio</a>
</div>
<div class="card table-card">
  <?php if (empty($soci)): ?>
    <div class="empty">
      <div class="ico"><?php echo ic('users'); ?></div>
      <h3>Libro soci vuoto</h3>
      <p>Registra le adesioni: categoria, quota, diritto di voto e storico stati.</p>
      <div style="margin-top:14px"><a class="btn btn-primary" href="app.php?r=soci&new=1"><?php echo ic('plus'); ?> Registra il primo socio</a></div>
    </div>
  <?php else: ?>
    <table class="tbl">
      <thead><tr><th>Socio (rif.)</th><th>Categoria</th><th>Stato</th><th>Voto</th><th>Richiesta</th><th>Ammissione</th></tr></thead>
      <tbody>
      <?php foreach ($soci as $s):
        $st = array('ADMITTED' => array('Ammesso', 'badge-ok'), 'REQUESTED' => array('Richiesto', 'badge-brand'), 'SUSPENDED' => array('Sospeso', 'badge-warn'), 'ENDED' => array('Cessato', 'badge-neutral'));
        $sc = isset($st[$s['status']]) ? $st[$s['status']] : array($s['status'], 'badge-neutral'); ?>
        <tr>
          <td class="cell-strong">#<?php echo h($s['person_ref']); ?></td>
          <td class="cell-muted"><?php echo h(ucfirst($s['category'])); ?></td>
          <td><span class="badge <?php echo $sc[1]; ?>"><span class="d"></span><?php echo h($sc[0]); ?></span></td>
          <td><?php echo ((int) $s['voting_eligible'] === 1) ? '<span class="badge badge-brand"><span class="d"></span>Sì</span>' : '<span class="cell-muted">—</span>'; ?></td>
          <td class="cell-muted"><?php echo h($s['requested_at'] ?: '—'); ?></td>
          <td class="cell-muted"><?php echo h($s['admitted_at'] ?: '—'); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
