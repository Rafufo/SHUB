<?php
/* CulturaETS — RUNTS lookup. Vars: $orgId. */
$cf = isset($_GET['cf']) ? trim((string) $_GET['cf']) : '';
$res = ($cf !== '') ? CtRuntsLookup::byCf($cf) : null;
?>
<div class="page-head">
  <div><h1 class="page-title">RUNTS</h1><div class="page-sub">Ricerca nel Registro Unico Nazionale del Terzo Settore (dataset ufficiale).</div></div>
</div>

<div class="card card-pad" style="max-width:720px">
  <form method="get" action="app.php" style="display:flex;gap:10px;align-items:flex-end">
    <input type="hidden" name="r" value="runts">
    <div class="field" style="flex:1"><label>Codice fiscale dell'ente</label><input class="input" name="cf" value="<?php echo h($cf); ?>" placeholder="Es. 01234567897"></div>
    <button class="btn btn-primary" type="submit"><?php echo ic('search'); ?> Cerca</button>
  </form>
</div>

<?php if ($res !== null): ?>
  <div style="margin-top:20px">
  <?php if ($res['status'] === 'unique'): $p = $res['proposal']; ?>
    <div class="card card-pad">
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
        <span class="badge badge-ok"><span class="d"></span>Ente trovato</span>
        <?php if (!empty($res['source']['publication_date'])): ?><span class="cell-muted" style="font-size:.82rem">Dataset del <?php echo h($res['source']['publication_date']); ?></span><?php endif; ?>
      </div>
      <table class="tbl">
        <tbody>
          <tr><th style="width:220px">Denominazione</th><td class="cell-strong"><?php echo h($p['denominazione'] ?: '—'); ?></td></tr>
          <tr><th>Codice fiscale</th><td><?php echo h($p['codice_fiscale']); ?></td></tr>
          <tr><th>Sezione</th><td><?php echo h($p['sezione'] ?: '—'); ?></td></tr>
          <tr><th>N. repertorio</th><td><?php echo h($p['numero_repertorio'] ?: '—'); ?></td></tr>
          <tr><th>Data iscrizione</th><td><?php echo h($p['data_iscrizione'] ?: '—'); ?></td></tr>
        </tbody>
      </table>
      <p class="page-sub" style="margin-top:14px">Dati proposti dal registro — vanno confermati prima di essere salvati nel profilo dell'ente.</p>
    </div>
  <?php elseif ($res['status'] === 'ambiguous'): ?>
    <div class="alert alert-danger">Trovate più corrispondenze per questo codice fiscale: serve una verifica manuale.</div>
  <?php elseif ($res['status'] === 'not_found'): ?>
    <div class="empty card">
      <div class="ico"><?php echo ic('search'); ?></div>
      <h3>Non trovato nel dataset corrente</h3>
      <p>Nessun ente con codice fiscale <strong><?php echo h($res['cf']); ?></strong> nel dataset RUNTS attualmente caricato.</p>
    </div>
  <?php else: ?>
    <div class="alert alert-danger">Codice fiscale non valido.</div>
  <?php endif; ?>
  </div>
<?php else: ?>
  <div class="note" style="margin-top:20px;max-width:720px">
    <h3>Fonte ufficiale</h3>
    <p>La ricerca interroga il dataset RUNTS ufficiale importato localmente. Nessun dato viene inventato: se l'ente non è nel dataset corrente, viene indicato come "non trovato".</p>
  </div>
<?php endif; ?>
