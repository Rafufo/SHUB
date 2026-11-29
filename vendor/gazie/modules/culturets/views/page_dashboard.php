<?php
/* CulturaETS dashboard view. Vars in scope: $orgId, $user, $tenant, $org. */
$c = CtDashboard::counters($orgId);
$projects = CtProject::listForOrg($orgId);
$soci = CtSocio::listForOrg($orgId);
$subMap = array('active' => array('Attivo', 'badge-ok'), 'past_due' => array('Scaduto', 'badge-danger'), 'none' => array('Nessuno', 'badge-neutral'));
$sub = isset($subMap[$c['subscription_status']]) ? $subMap[$c['subscription_status']] : array($c['subscription_status'], 'badge-neutral');
$activeSoci = 0;
foreach ($soci as $s) { if ($s['status'] === 'ADMITTED') { $activeSoci++; } }
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Buongiorno 👋</h1>
    <div class="page-sub">Ecco la situazione di <strong><?php echo h($tenant); ?></strong>.</div>
  </div>
  <div style="display:flex;gap:10px">
    <a class="btn btn-ghost" href="app.php?r=runts"><?php echo ic('search'); ?> Cerca RUNTS</a>
    <a class="btn btn-primary" href="app.php?r=progetti&new=1"><?php echo ic('plus'); ?> Nuovo progetto</a>
  </div>
</div>

<div class="grid stats">
  <?php
  $cards = array(
    array('users', $activeSoci, 'Soci attivi', true),
    array('briefcase', count($projects), 'Progetti', false),
    array('file', (int) $c['documents'], 'Documenti', false),
    array('grid', (int) $c['timeline_events'], 'Eventi timeline', false),
  );
  foreach ($cards as $cd): ?>
    <div class="card stat <?php echo $cd[3] ? 'accent' : ''; ?>">
      <div class="ico"><?php echo ic($cd[0]); ?></div>
      <div class="val"><?php echo h($cd[1]); ?></div>
      <div class="lbl"><?php echo h($cd[2]); ?></div>
    </div>
  <?php endforeach; ?>
  <div class="card stat">
    <div class="ico"><?php echo ic('shield'); ?></div>
    <div class="val" style="font-size:1.2rem;margin-top:6px"><span class="badge <?php echo $sub[1]; ?>"><span class="d"></span><?php echo h($sub[0]); ?></span></div>
    <div class="lbl">Abbonamento</div>
  </div>
</div>

<div class="section-title">Azioni rapide</div>
<div class="qa">
  <a href="app.php?r=soci&new=1"><?php echo ic('plus'); ?> Nuovo socio</a>
  <a href="app.php?r=progetti&new=1"><?php echo ic('plus'); ?> Nuovo progetto</a>
  <a href="app.php?r=runts"><?php echo ic('search'); ?> Verifica RUNTS</a>
  <a href="app.php?r=documenti"><?php echo ic('file'); ?> Carica documento</a>
  <a href="app.php?r=contabilita"><?php echo ic('landmark'); ?> Prima nota</a>
</div>

<div class="two-col" style="margin-top:26px">
  <div class="card table-card">
    <div class="table-head"><h3>Progetti recenti</h3><a class="btn btn-ghost btn-sm" href="app.php?r=progetti">Vedi tutti</a></div>
    <?php if (empty($projects)): ?>
      <div class="empty">
        <div class="ico"><?php echo ic('briefcase'); ?></div>
        <h3>Nessun progetto</h3>
        <p>Crea il primo progetto per iniziare a misurare l'impatto.</p>
        <div style="margin-top:14px"><a class="btn btn-primary" href="app.php?r=progetti&new=1"><?php echo ic('plus'); ?> Nuovo progetto</a></div>
      </div>
    <?php else: ?>
      <table class="tbl">
        <thead><tr><th>Titolo</th><th>Stato</th><th>Periodo</th><th>Budget</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($projects, 0, 6) as $p):
          $st = array('ACTIVE' => 'badge-ok', 'PLANNED' => 'badge-brand', 'SUSPENDED' => 'badge-warn', 'CLOSED' => 'badge-neutral');
          $sc = isset($st[$p['status']]) ? $st[$p['status']] : 'badge-neutral'; ?>
          <tr>
            <td class="cell-strong"><?php echo h($p['title']); ?></td>
            <td><span class="badge <?php echo $sc; ?>"><span class="d"></span><?php echo h($p['status']); ?></span></td>
            <td class="cell-muted"><?php echo h($p['period_start'] ?: '—'); ?><?php echo $p['period_end'] ? ' → ' . h($p['period_end']) : ''; ?></td>
            <td class="cell-muted"><?php echo $p['budget'] !== null ? '€ ' . number_format((float) $p['budget'], 2, ',', '.') : '—'; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <div>
    <div class="note">
      <h3>Motore fiscale integrato</h3>
      <p>Contabilità, anagrafiche e fatturazione sono gestite dal motore fiscale integrato, con quadratura e adempimenti conservati. CulturaETS non duplica il registro contabile.</p>
      <div style="margin-top:12px"><a class="btn btn-ghost btn-sm" href="app.php?r=contabilita">Apri contabilità <?php echo ic('arrow'); ?></a></div>
    </div>
    <div class="card card-pad" style="margin-top:18px">
      <div class="section-title" style="margin:0 0 10px">Stato RUNTS</div>
      <?php if ((int) $c['runts_matched'] === 1): ?>
        <span class="badge badge-ok"><span class="d"></span>Ente trovato nel dataset corrente</span>
      <?php else: ?>
        <span class="badge badge-neutral"><span class="d"></span>Non ancora verificato</span>
        <p style="color:var(--muted);font-size:.86rem;margin:10px 0 0">Cerca l'ente per codice fiscale nel Registro Unico.</p>
        <div style="margin-top:12px"><a class="btn btn-ghost btn-sm" href="app.php?r=runts"><?php echo ic('search'); ?> Verifica ora</a></div>
      <?php endif; ?>
    </div>
  </div>
</div>
