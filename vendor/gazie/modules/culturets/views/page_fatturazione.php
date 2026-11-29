<?php /* CulturaETS — Fatturazione (motore fiscale integrato). */
$links = array(
  array('Preventivi', 'Preventivi a cliente', '../vendit/admin_broven.php?tipdoc=VPR', 'file'),
  array('Ordini', 'Ordini da cliente', '../vendit/admin_broven.php?tipdoc=VOR', 'inbox'),
  array('DDT', 'Documenti di trasporto', '../vendit/admin_docven.php?tipdoc=DDT', 'briefcase'),
  array('Fatture', 'Fatture di vendita', '../vendit/admin_docven.php?tipdoc=FAI', 'book'),
  array('Note di credito', 'Note di credito', '../vendit/admin_docven.php?tipdoc=FNC', 'file'),
  array('Elenco documenti', 'Documenti emessi', '../vendit/docume_vendit.php', 'grid'),
);
?>
<div class="page-head">
  <div><h1 class="page-title">Fatturazione</h1><div class="page-sub">Documenti commerciali e fatture — un solo registro fiscale, nessuna doppia contabilizzazione.</div></div>
</div>
<div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(280px,1fr))">
  <?php foreach ($links as $l): ?>
    <a class="card card-pad" href="app.php?r=gaz&amp;u=<?php echo h(rawurlencode(ltrim($l[2], './'))); ?>&amp;t=<?php echo h(rawurlencode($l[0])); ?>&amp;back=fatturazione" style="display:flex;align-items:center;gap:14px">
      <span class="ico" style="margin:0;width:38px;height:38px;border-radius:10px;background:var(--panel-2);color:var(--brand);display:grid;place-items:center"><?php echo ic($l[3]); ?></span>
      <span style="flex:1"><span class="cell-strong" style="display:block"><?php echo h($l[0]); ?></span><span class="cell-muted" style="font-size:.84rem"><?php echo h($l[1]); ?></span></span>
      <?php echo ic('arrow'); ?>
    </a>
  <?php endforeach; ?>
</div>
