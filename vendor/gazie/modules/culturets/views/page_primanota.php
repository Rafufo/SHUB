<?php
/* CulturaETS — Prima Nota (nativo, lettura): elenco + dettaglio movimenti.
   La registrazione resta al motore fiscale (partita doppia, registri IVA, giornale). */
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$q  = isset($_GET['q']) ? (string) $_GET['q'] : '';
$eur = function ($v) { return '€ ' . number_format((float) $v, 2, ',', '.'); };
$dfmt = function ($d) { return ($d && $d !== '0000-00-00') ? date('d/m/Y', strtotime($d)) : '—'; };

/* ---------- Detail ---------- */
if ($id):
  $m = CtLedger::find($id);
  if (!$m) { echo '<div class="alert alert-danger">Movimento non trovato.</div>'; return; }
  $quadra = abs($m['tot_dare'] - $m['tot_avere']) < 0.005;
?>
<div class="page-head">
  <div>
    <a class="btn btn-ghost btn-sm" href="app.php?r=primanota" style="margin-bottom:10px"><?php echo ic('arrow'); ?> Tutti i movimenti</a>
    <h1 class="page-title"><?php echo h($m['descri'] ?: ($m['causale'] ?: 'Movimento')); ?></h1>
    <div class="page-sub">registrato il <?php echo h($dfmt($m['datreg'])); ?><?php echo $m['causale'] ? ' · ' . h($m['causale']) : ''; ?><?php echo $m['numdoc'] ? ' · doc. ' . h($m['numdoc']) : ''; ?></div>
  </div>
  <span class="badge <?php echo $quadra ? 'badge-ok' : 'badge-warn'; ?>"><span class="d"></span><?php echo $quadra ? 'Quadrato' : 'Non quadrato'; ?></span>
</div>
<div class="card table-card">
  <table class="tbl"><thead><tr><th>Conto</th><th style="text-align:right">Dare</th><th style="text-align:right">Avere</th></tr></thead>
    <tbody>
    <?php if (empty($m['rows'])): ?>
      <tr><td colspan="3" class="cell-muted" style="text-align:center;padding:22px">Nessuna riga.</td></tr>
    <?php else: foreach ($m['rows'] as $r): ?>
      <tr>
        <td class="cell-strong"><?php echo h($r['codcon']); ?></td>
        <td class="cell-muted" style="text-align:right"><?php echo $r['darave'] === 'D' ? h($eur($r['import'])) : ''; ?></td>
        <td class="cell-muted" style="text-align:right"><?php echo $r['darave'] !== 'D' ? h($eur($r['import'])) : ''; ?></td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
    <tfoot><tr><th>Totali</th><th style="text-align:right"><?php echo h($eur($m['tot_dare'])); ?></th><th style="text-align:right"><?php echo h($eur($m['tot_avere'])); ?></th></tr></tfoot>
  </table>
</div>
<?php
return;
endif;

/* ---------- List ---------- */
$moves = CtLedger::listAll($q);
?>
<div class="page-head">
  <div><h1 class="page-title">Prima Nota</h1><div class="page-sub"><?php echo count($moves); ?> movimenti contabili</div></div>
</div>
<form method="get" action="app.php" style="margin-bottom:16px;display:flex;gap:8px;max-width:460px">
  <input type="hidden" name="r" value="primanota">
  <input class="input" name="q" value="<?php echo h($q); ?>" placeholder="Cerca per descrizione, causale o documento…" style="height:42px">
  <button class="btn btn-ghost" type="submit"><?php echo ic('search'); ?> Cerca</button>
</form>
<div class="card table-card">
  <?php if (empty($moves)): ?>
    <div class="empty">
      <div class="ico"><?php echo ic('landmark'); ?></div>
      <h3><?php echo $q !== '' ? 'Nessun movimento trovato' : 'Nessun movimento'; ?></h3>
      <p>Le registrazioni contabili del motore fiscale compaiono qui, consultabili in interfaccia CulturaETS.</p>
    </div>
  <?php else: ?>
    <table class="tbl tbl-click">
      <thead><tr><th>Data</th><th>Descrizione</th><th>Causale</th><th>Documento</th><th style="text-align:right">Importo</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($moves as $m): $href = 'app.php?r=primanota&id=' . (int) $m['id_tes']; ?>
        <tr onclick="location.href='<?php echo $href; ?>'">
          <td class="cell-muted"><?php echo h($dfmt($m['datreg'])); ?></td>
          <td class="cell-strong"><a href="<?php echo $href; ?>" onclick="event.stopPropagation()"><?php echo h($m['descri'] ?: '—'); ?></a></td>
          <td class="cell-muted"><?php echo h($m['causale'] ?: '—'); ?></td>
          <td class="cell-muted"><?php echo h($m['numdoc'] ?: '—'); ?></td>
          <td class="cell-muted" style="text-align:right"><?php echo h($eur($m['totdare'])); ?></td>
          <td style="text-align:right;color:var(--faint)"><?php echo ic('chevron'); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
