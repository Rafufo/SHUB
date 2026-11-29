<?php /* CulturaETS — Contabilità (motore fiscale integrato). */
$links = array(
  array('Prima nota', 'Registrazioni contabili', '../contab/admin_movcon.php', 'landmark'),
  array('Piano dei conti', 'Struttura dei conti', '../contab/admin_piacon.php', 'grid'),
  array('Scadenzario', 'Scadenze attive e passive', '../contab/expiry.php', 'inbox'),
  array('Libro giornale', 'Stampa informativa', '../contab/stampa_libgio.php', 'book'),
  array('Registri IVA', 'Vendite / acquisti', '../contab/stampa_regiva.php', 'file'),
  array('Situazione conti', 'Bilancio di verifica', '../contab/stampa_piacon.php', 'briefcase'),
);
?>
<div class="page-head">
  <div><h1 class="page-title">Contabilità</h1><div class="page-sub">Motore fiscale integrato — quadratura, esercizi e adempimenti conservati. CulturaETS non tiene un secondo registro.</div></div>
</div>
<div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(280px,1fr))">
  <?php foreach ($links as $l): ?>
    <a class="card card-pad" href="app.php?r=gaz&amp;u=<?php echo h(rawurlencode(ltrim($l[2], './'))); ?>&amp;t=<?php echo h(rawurlencode($l[0])); ?>&amp;back=contabilita" style="display:flex;align-items:center;gap:14px">
      <span class="stat" style="padding:0"><span class="ico" style="margin:0"><?php echo ic($l[3]); ?></span></span>
      <span style="flex:1"><span class="cell-strong" style="display:block"><?php echo h($l[0]); ?></span><span class="cell-muted" style="font-size:.84rem"><?php echo h($l[1]); ?></span></span>
      <?php echo ic('arrow'); ?>
    </a>
  <?php endforeach; ?>
</div>
