<?php
/* CulturaETS — Prodotti e servizi (nativo, lettura): elenco + dettaglio.
   UI CulturaETS al 100%; i dati vengono dal motore GAzie (tabella artico). */
$cod  = isset($_GET['id']) ? (string) $_GET['id'] : '';
$q    = isset($_GET['q']) ? (string) $_GET['q'] : '';
$new  = !empty($_GET['new']);
$edit = !empty($_GET['edit']);
$eur = function ($v) { return ($v !== null && $v !== '') ? '€ ' . number_format((float) $v, 2, ',', '.') : '—'; };

/* ---------- Create / Edit ---------- */
if ($new || ($cod !== '' && $edit)):
  $a = ($cod !== '') ? CtArticle::find($cod) : null;
  if ($cod !== '' && !$a) { echo '<div class="alert alert-danger">Articolo non trovato.</div>'; return; }
  $isEdit = ($cod !== '');
  $v = function ($k, $d = '') use ($a) { return ($a && isset($a[$k]) && $a[$k] !== null) ? $a[$k] : $d; };
  $cancel = $isEdit ? 'app.php?r=articoli&id=' . rawurlencode($cod) : 'app.php?r=articoli';
  $rates = CtArticle::vatRates();
  $curVat = (int) $v('aliiva', 1);
  $curKind = (int) $v('good_or_service', 1) === 2 ? 2 : 1;
?>
<div class="page-head">
  <div><h1 class="page-title"><?php echo $isEdit ? 'Modifica articolo' : 'Nuovo articolo'; ?></h1>
    <div class="page-sub"><?php echo $isEdit ? h($v('descri')) : 'Aggiungi un prodotto o servizio al catalogo.'; ?></div></div>
  <a class="btn btn-ghost" href="<?php echo h($cancel); ?>">Annulla</a>
</div>
<div class="card card-pad" style="max-width:860px">
  <form method="post" action="app.php?r=articoli<?php echo $isEdit ? '&id=' . rawurlencode($cod) : ''; ?>">
    <?php echo ct_form_token(); ?><input type="hidden" name="_action" value="<?php echo $isEdit ? 'article_update' : 'article_create'; ?>">
    <?php if ($isEdit): ?><input type="hidden" name="id" value="<?php echo h($cod); ?>"><?php endif; ?>
    <div class="form-grid">
      <div class="field"><label>Codice *</label><input class="input" name="codice" required value="<?php echo h($v('codice')); ?>"<?php echo $isEdit ? ' readonly' : ''; ?> placeholder="Es. SERV-001"></div>
      <div class="field"><label>Tipo</label>
        <select class="select" name="good_or_service">
          <option value="1"<?php echo $curKind !== 2 ? ' selected' : ''; ?>>Bene</option>
          <option value="2"<?php echo $curKind === 2 ? ' selected' : ''; ?>>Servizio</option>
        </select>
      </div>
      <div class="field full"><label>Descrizione *</label><input class="input" name="descri" required value="<?php echo h($v('descri')); ?>" placeholder="Descrizione dell'articolo"></div>
      <div class="field"><label>Unità di misura</label><input class="input" name="unimis" maxlength="3" value="<?php echo h($v('unimis', 'pz')); ?>" placeholder="pz"></div>
      <div class="field"><label>Aliquota IVA</label>
        <select class="select" name="aliiva">
          <?php foreach ($rates as $r): ?><option value="<?php echo $r['codice']; ?>"<?php echo $curVat === $r['codice'] ? ' selected' : ''; ?>><?php echo h($r['label']); ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="field"><label>Barcode</label><input class="input" name="barcode" value="<?php echo h($v('barcode')); ?>"></div>
      <div class="field"><label>Prezzo di acquisto (€)</label><input class="input" type="number" step="0.01" min="0" name="preacq" value="<?php echo h($v('preacq') !== '' ? (float) $v('preacq') : ''); ?>" placeholder="0,00"></div>
      <div class="field"><label>Prezzo di vendita (€)</label><input class="input" type="number" step="0.01" min="0" name="preve1" value="<?php echo h($v('preve1') !== '' ? (float) $v('preve1') : ''); ?>" placeholder="0,00"></div>
    </div>
    <div class="form-actions">
      <a class="btn btn-ghost" href="<?php echo h($cancel); ?>">Annulla</a>
      <button class="btn btn-primary" type="submit"><?php echo ic($isEdit ? 'edit' : 'plus'); ?> <?php echo $isEdit ? 'Salva modifiche' : 'Crea articolo'; ?></button>
    </div>
  </form>
</div>
<?php
return;
endif;

/* ---------- Detail ---------- */
if ($cod !== ''):
  $a = CtArticle::find($cod);
  if (!$a) { echo '<div class="alert alert-danger">Articolo non trovato.</div>'; return; }
  $iva = ($a['iva_aliquo'] !== null) ? rtrim(rtrim(number_format((float) $a['iva_aliquo'], 2, ',', ''), '0'), ',') . '%' : '—';
?>
<div class="page-head">
  <div>
    <a class="btn btn-ghost btn-sm" href="app.php?r=articoli" style="margin-bottom:10px"><?php echo ic('arrow'); ?> Tutti i prodotti</a>
    <h1 class="page-title"><?php echo h($a['descri'] ?: $a['codice']); ?></h1>
    <div class="page-sub"><span class="badge badge-brand"><span class="d"></span><?php echo h(CtArticle::kind($a['good_or_service'])); ?></span> · codice <?php echo h($a['codice']); ?></div>
  </div>
  <a class="btn btn-ghost" href="app.php?r=articoli&id=<?php echo rawurlencode($a['codice']); ?>&edit=1"><?php echo ic('edit'); ?> Modifica</a>
</div>
<div class="two-col">
  <div class="card card-pad">
    <div class="section-title" style="margin-top:0">Dati articolo</div>
    <table class="tbl" style="margin:0 -22px -22px"><tbody>
      <tr><td class="cell-muted">Codice</td><td class="cell-strong" style="text-align:right"><?php echo h($a['codice']); ?></td></tr>
      <tr><td class="cell-muted">Descrizione</td><td class="cell-strong" style="text-align:right"><?php echo h($a['descri'] ?: '—'); ?></td></tr>
      <tr><td class="cell-muted">Tipo</td><td class="cell-strong" style="text-align:right"><?php echo h(CtArticle::kind($a['good_or_service'])); ?></td></tr>
      <tr><td class="cell-muted">Unità di misura</td><td class="cell-strong" style="text-align:right"><?php echo h($a['unimis'] ?: '—'); ?></td></tr>
      <tr><td class="cell-muted">Barcode</td><td class="cell-strong" style="text-align:right"><?php echo h($a['barcode'] ?: '—'); ?></td></tr>
      <tr><td class="cell-muted">Aliquota IVA</td><td class="cell-strong" style="text-align:right"><?php echo h($iva); ?><?php echo !empty($a['iva_descri']) ? ' <span class="cell-muted" style="font-weight:400">(' . h($a['iva_descri']) . ')</span>' : ''; ?></td></tr>
    </tbody></table>
  </div>
  <div class="card card-pad">
    <div class="section-title" style="margin-top:0">Prezzi</div>
    <table class="tbl" style="margin:0 -22px -22px"><tbody>
      <tr><td class="cell-muted">Prezzo di acquisto</td><td class="cell-strong" style="text-align:right"><?php echo h($eur($a['preacq'])); ?></td></tr>
      <tr><td class="cell-muted">Prezzo di vendita 1</td><td class="cell-strong" style="text-align:right"><?php echo h($eur($a['preve1'])); ?></td></tr>
      <tr><td class="cell-muted">Prezzo di vendita 2</td><td class="cell-strong" style="text-align:right"><?php echo h($eur($a['preve2'])); ?></td></tr>
      <tr><td class="cell-muted">Prezzo di vendita 3</td><td class="cell-strong" style="text-align:right"><?php echo h($eur($a['preve3'])); ?></td></tr>
      <tr><td class="cell-muted">Ultimo costo</td><td class="cell-strong" style="text-align:right"><?php echo h($eur($a['last_cost'])); ?></td></tr>
    </tbody></table>
  </div>
</div>
<?php
return;
endif;

/* ---------- List ---------- */
$articles = CtArticle::listAll($q);
$total = CtArticle::total();
?>
<div class="page-head">
  <div><h1 class="page-title">Prodotti e servizi</h1><div class="page-sub"><?php echo number_format($total, 0, ',', '.'); ?> articoli in catalogo</div></div>
  <a class="btn btn-primary" href="app.php?r=articoli&new=1"><?php echo ic('plus'); ?> Nuovo articolo</a>
</div>
<form method="get" action="app.php" style="margin-bottom:16px;display:flex;gap:8px;max-width:460px">
  <input type="hidden" name="r" value="articoli">
  <input class="input" name="q" value="<?php echo h($q); ?>" placeholder="Cerca per descrizione, codice o barcode…" style="height:42px">
  <button class="btn btn-ghost" type="submit"><?php echo ic('search'); ?> Cerca</button>
</form>
<div class="card table-card">
  <?php if (empty($articles)): ?>
    <div class="empty">
      <div class="ico"><?php echo ic('briefcase'); ?></div>
      <h3><?php echo $q !== '' ? 'Nessun articolo trovato' : 'Nessun articolo'; ?></h3>
      <p><?php echo $q !== '' ? 'Prova con un altro termine di ricerca.' : 'Il catalogo articoli è vuoto.'; ?></p>
    </div>
  <?php else: ?>
    <?php if ($q === '' && $total > count($articles)): ?>
      <div class="alert" style="background:var(--brand-tint);color:var(--brand-ink);border:1px solid #ddd6fe">Mostrati i primi <?php echo count($articles); ?> di <?php echo number_format($total, 0, ',', '.'); ?>. Usa la ricerca per trovare un articolo specifico.</div>
    <?php endif; ?>
    <table class="tbl tbl-click">
      <thead><tr><th>Descrizione</th><th>Codice</th><th>Tipo</th><th>U.M.</th><th>Prezzo</th><th>IVA</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($articles as $a):
        $href = 'app.php?r=articoli&id=' . rawurlencode($a['codice']);
        $iva = ($a['aliquo'] !== null) ? rtrim(rtrim(number_format((float) $a['aliquo'], 2, ',', ''), '0'), ',') . '%' : '—'; ?>
        <tr onclick="location.href='<?php echo $href; ?>'">
          <td class="cell-strong"><a href="<?php echo $href; ?>" onclick="event.stopPropagation()"><?php echo h($a['descri'] ?: $a['codice']); ?></a></td>
          <td class="cell-muted"><?php echo h($a['codice']); ?></td>
          <td class="cell-muted"><?php echo h(CtArticle::kind($a['good_or_service'])); ?></td>
          <td class="cell-muted"><?php echo h($a['unimis'] ?: '—'); ?></td>
          <td class="cell-muted"><?php echo h($eur($a['preve1'])); ?></td>
          <td class="cell-muted"><?php echo h($iva); ?></td>
          <td style="text-align:right;color:var(--faint)"><?php echo ic('chevron'); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
