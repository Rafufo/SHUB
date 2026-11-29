<?php /* CulturaETS — Anagrafiche (motore fiscale integrato). */
$links = array(
  array('Clienti', 'Anagrafica clienti', '../vendit/admin_client.php', 'users'),
  array('Fornitori', 'Anagrafica fornitori', '../acquis/admin_fornit.php', 'inbox'),
  array('Prodotti e servizi', 'Articoli', '../magazz/admin_artico.php', 'briefcase'),
);
?>
<div class="page-head">
  <div><h1 class="page-title">Anagrafiche</h1><div class="page-sub">Clienti, fornitori e articoli — riusati dal motore fiscale, senza duplicazione dei dati.</div></div>
</div>
<div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(280px,1fr))">
  <?php foreach ($links as $l): ?>
    <a class="card card-pad" href="app.php?r=gaz&amp;u=<?php echo h(rawurlencode(ltrim($l[2], './'))); ?>&amp;t=<?php echo h(rawurlencode($l[0])); ?>&amp;back=anagrafiche" style="display:flex;align-items:center;gap:14px">
      <span class="ico" style="margin:0;width:38px;height:38px;border-radius:10px;background:var(--panel-2);color:var(--brand);display:grid;place-items:center"><?php echo ic($l[3]); ?></span>
      <span style="flex:1"><span class="cell-strong" style="display:block"><?php echo h($l[0]); ?></span><span class="cell-muted" style="font-size:.84rem"><?php echo h($l[1]); ?></span></span>
      <?php echo ic('arrow'); ?>
    </a>
  <?php endforeach; ?>
</div>
