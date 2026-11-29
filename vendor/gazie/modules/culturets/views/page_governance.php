<?php
/* CulturaETS — Governance. Vars: $orgId, $user. */
$mode = isset($_GET['new']) ? $_GET['new'] : '';
$today = date('Y-m-d');
$bodies = CtGovernance::bodies($orgId);

if ($mode === 'body'): ?>
<div class="page-head"><div><h1 class="page-title">Nuovo organo</h1><div class="page-sub">Assemblea, Consiglio Direttivo, Organo di controllo…</div></div><a class="btn btn-ghost" href="app.php?r=governance">Annulla</a></div>
<div class="card card-pad" style="max-width:680px">
  <form method="post" action="app.php?r=governance"><?php echo ct_form_token(); ?><input type="hidden" name="_action" value="gov_body_create">
    <div class="form-grid">
      <div class="field full"><label>Nome organo *</label><input class="input" name="name" required placeholder="Es. Consiglio Direttivo"></div>
      <div class="field"><label>Tipo</label><input class="input" name="body_type" placeholder="board / assembly / control"></div>
      <div class="field"><label>In carica dal *</label><input class="input" type="date" name="effective_from" value="<?php echo $today; ?>" required></div>
    </div>
    <div class="form-actions"><a class="btn btn-ghost" href="app.php?r=governance">Annulla</a><button class="btn btn-primary"><?php echo ic('plus'); ?> Crea organo</button></div>
  </form>
</div>
<?php return; endif;

if ($mode === 'appoint'): ?>
<div class="page-head"><div><h1 class="page-title">Nuova nomina</h1><div class="page-sub">Assegna una carica a una persona (con decorrenza).</div></div><a class="btn btn-ghost" href="app.php?r=governance">Annulla</a></div>
<div class="card card-pad" style="max-width:680px">
  <?php if (empty($bodies)): ?><div class="alert alert-danger">Crea prima un organo.</div><?php else: ?>
  <form method="post" action="app.php?r=governance"><?php echo ct_form_token(); ?><input type="hidden" name="_action" value="gov_appoint">
    <div class="form-grid">
      <div class="field"><label>Organo *</label><select class="select" name="body_id" required><?php foreach ($bodies as $b): ?><option value="<?php echo (int) $b['id']; ?>"><?php echo h($b['name']); ?></option><?php endforeach; ?></select></div>
      <div class="field"><label>Carica *</label><input class="input" name="office" required placeholder="Es. Presidente"></div>
      <div class="field"><label>Persona *</label><input class="input" name="person_name" required placeholder="Nome e cognome"></div>
      <div class="field"><label>Decorrenza *</label><input class="input" type="date" name="effective_from" value="<?php echo $today; ?>" required></div>
    </div>
    <div class="form-actions"><a class="btn btn-ghost" href="app.php?r=governance">Annulla</a><button class="btn btn-primary"><?php echo ic('plus'); ?> Registra nomina</button></div>
  </form>
  <?php endif; ?>
</div>
<?php return; endif; ?>

<div class="page-head">
  <div><h1 class="page-title">Governance</h1><div class="page-sub"><?php echo count($bodies); ?> organi · cariche in carica al <?php echo h($today); ?></div></div>
  <div style="display:flex;gap:10px">
    <a class="btn btn-ghost" href="app.php?r=governance&new=appoint"><?php echo ic('plus'); ?> Nomina</a>
    <a class="btn btn-primary" href="app.php?r=governance&new=body"><?php echo ic('plus'); ?> Nuovo organo</a>
  </div>
</div>

<?php if (empty($bodies)): ?>
  <div class="card empty"><div class="ico"><?php echo ic('landmark'); ?></div><h3>Nessun organo</h3><p>Crea gli organi di governo e registra le cariche, effective-dated.</p><div style="margin-top:14px"><a class="btn btn-primary" href="app.php?r=governance&new=body"><?php echo ic('plus'); ?> Crea organo</a></div></div>
<?php else: foreach ($bodies as $b):
  $apps = CtGovernance::appointmentsAt($orgId, $today, (int) $b['id']); ?>
  <div class="card table-card" style="margin-bottom:18px">
    <div class="table-head"><h3><?php echo h($b['name']); ?> <?php if ($b['body_type']): ?><span class="badge badge-neutral"><span class="d"></span><?php echo h($b['body_type']); ?></span><?php endif; ?></h3><span class="cell-muted" style="font-size:.82rem">dal <?php echo h($b['effective_from']); ?></span></div>
    <?php if (empty($apps)): ?>
      <div class="empty" style="padding:26px"><p>Nessuna carica in essere.</p></div>
    <?php else: ?>
      <table class="tbl"><thead><tr><th>Carica</th><th>Persona</th><th>Dal</th></tr></thead><tbody>
      <?php foreach ($apps as $a): ?><tr><td class="cell-strong"><?php echo h($a['office']); ?></td><td><?php echo h($a['person_name']); ?></td><td class="cell-muted"><?php echo h($a['effective_from']); ?></td></tr><?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
  </div>
<?php endforeach; endif; ?>
