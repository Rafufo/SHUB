<?php
/* CulturaETS — Organizzazione. Vars: $orgId, $org, $tenant. */
$profile = null;
if (method_exists('CtOrgProfile', 'get')) { $profile = CtOrgProfile::get($orgId); }
?>
<div class="page-head">
  <div><h1 class="page-title">Organizzazione</h1><div class="page-sub">Anagrafica e profilo dell'ente.</div></div>
</div>
<div class="two-col">
  <div class="card card-pad">
    <div class="section-title" style="margin-top:0">Dati dell'ente</div>
    <table class="tbl">
      <tbody>
        <tr><th style="width:220px">Denominazione</th><td class="cell-strong"><?php echo h($tenant); ?></td></tr>
        <tr><th>Stato</th><td><span class="badge badge-ok"><span class="d"></span><?php echo h($org['status'] ?? 'active'); ?></span></td></tr>
        <?php if ($profile): ?>
          <?php if (!empty($profile['cf'])): ?><tr><th>Codice fiscale</th><td><?php echo h($profile['cf']); ?></td></tr><?php endif; ?>
          <?php if (!empty($profile['tipologia'])): ?><tr><th>Tipologia</th><td><?php echo h($profile['tipologia']); ?></td></tr><?php endif; ?>
          <?php if (!empty($profile['sede'])): ?><tr><th>Sede</th><td><?php echo h($profile['sede']); ?></td></tr><?php endif; ?>
          <?php if (!empty($profile['pec'])): ?><tr><th>PEC</th><td><?php echo h($profile['pec']); ?></td></tr><?php endif; ?>
        <?php endif; ?>
      </tbody>
    </table>
    <?php if (!$profile): ?><p class="page-sub" style="margin-top:14px">Profilo esteso non ancora compilato.</p><?php endif; ?>
  </div>
  <div class="note">
    <h3>Un ente = un'organizzazione</h3>
    <p>CulturaETS è multi-organizzazione: ogni ente è un tenant isolato con il proprio abbonamento, i propri moduli e i propri dati. La contabilità è agganciata al motore fiscale integrato.</p>
  </div>
</div>
