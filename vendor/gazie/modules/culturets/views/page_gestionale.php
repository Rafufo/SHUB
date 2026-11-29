<?php
/* CulturaETS — amministrazione e contabilità (native launcher).
   Il motore fiscale lavora sotto; qui si accede solo alle aree CulturaETS. */
$areas = array(
  array('Contabilità', 'Prima nota, piano dei conti, registri IVA, bilanci', 'contabilita', 'landmark'),
  array('Anagrafiche', 'Clienti, fornitori, articoli e servizi', 'anagrafiche', 'inbox'),
  array('Fatturazione', 'Preventivi, ordini, DDT, fatture e note di credito', 'fatturazione', 'book'),
);
?>
<div class="page-head">
  <div><h1 class="page-title">Contabilità & Fisco</h1><div class="page-sub">Area amministrativa e contabile della tua organizzazione.</div></div>
</div>
<div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(280px,1fr))">
  <?php foreach ($areas as $a): ?>
    <a class="card card-pad" href="app.php?r=<?php echo h($a[2]); ?>" style="display:flex;align-items:center;gap:14px">
      <span class="ico" style="margin:0;width:38px;height:38px;border-radius:10px;background:var(--panel-2);color:var(--brand);display:grid;place-items:center"><?php echo ic($a[3]); ?></span>
      <span style="flex:1"><span class="cell-strong" style="display:block"><?php echo h($a[0]); ?></span><span class="cell-muted" style="font-size:.84rem"><?php echo h($a[1]); ?></span></span>
      <?php echo ic('arrow'); ?>
    </a>
  <?php endforeach; ?>
</div>
