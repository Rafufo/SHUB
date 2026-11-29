<?php
/* CulturaETS — Fatture (nativo, lettura): elenco + dettaglio.
   L'emissione resta al motore fiscale (numerazione/IVA/SdI). */
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$q  = isset($_GET['q']) ? (string) $_GET['q'] : '';
$eur = function ($v) { return '€ ' . number_format((float) $v, 2, ',', '.'); };
$dfmt = function ($d) { return ($d && $d !== '0000-00-00') ? date('d/m/Y', strtotime($d)) : '—'; };

/* ---------- Detail ---------- */
if ($id):
  $f = CtInvoice::find($id);
  if (!$f) { echo '<div class="alert alert-danger">Documento non trovato.</div>'; return; }
?>
<div class="page-head">
  <div>
    <a class="btn btn-ghost btn-sm" href="app.php?r=fatture" style="margin-bottom:10px"><?php echo ic('arrow'); ?> Tutte le fatture</a>
    <h1 class="page-title"><?php echo h(CtInvoice::typeLabel($f['tipdoc'])); ?> n. <?php echo h($f['numdoc']); ?></h1>
    <div class="page-sub">del <?php echo h($dfmt($f['datemi'])); ?> · <?php echo h($f['ragso1'] ?: 'Cliente #' . $f['clfoco']); ?></div>
  </div>
</div>
<div class="card table-card" style="margin-bottom:18px">
  <table class="tbl"><thead><tr><th>Descrizione</th><th style="text-align:right">Q.tà</th><th style="text-align:right">Prezzo</th><th style="text-align:right">Sconto</th><th style="text-align:right">IVA</th><th style="text-align:right">Imponibile</th></tr></thead>
    <tbody>
    <?php if (empty($f['rows'])): ?>
      <tr><td colspan="6" class="cell-muted" style="text-align:center;padding:22px">Nessuna riga.</td></tr>
    <?php else: foreach ($f['rows'] as $r): ?>
      <tr>
        <td class="cell-strong"><?php echo h($r['descri']); ?></td>
        <td class="cell-muted" style="text-align:right"><?php echo h(rtrim(rtrim(number_format((float) $r['quanti'], 3, ',', '.'), '0'), ',')); ?> <?php echo h($r['unimis']); ?></td>
        <td class="cell-muted" style="text-align:right"><?php echo h($eur($r['prelis'])); ?></td>
        <td class="cell-muted" style="text-align:right"><?php echo (float) $r['sconto'] ? h(rtrim(rtrim(number_format((float) $r['sconto'], 2, ',', ''), '0'), ',')) . '%' : '—'; ?></td>
        <td class="cell-muted" style="text-align:right"><?php echo (float) $r['pervat']; ?>%</td>
        <td class="cell-strong" style="text-align:right"><?php echo h($eur($r['imponibile'])); ?></td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>
<div class="card card-pad" style="max-width:380px;margin-left:auto">
  <table class="tbl" style="margin:0 -22px -22px"><tbody>
    <tr><td class="cell-muted">Imponibile</td><td class="cell-strong" style="text-align:right"><?php echo h($eur($f['tot_imponibile'])); ?></td></tr>
    <tr><td class="cell-muted">IVA</td><td class="cell-strong" style="text-align:right"><?php echo h($eur($f['tot_iva'])); ?></td></tr>
    <tr><td class="cell-strong">Totale documento</td><td class="cell-strong" style="text-align:right;color:var(--brand)"><?php echo h($eur($f['tot_totale'])); ?></td></tr>
  </tbody></table>
</div>
<div class="note" style="margin-top:16px"><p style="margin:0;color:var(--muted);font-size:.85rem">Totali calcolati dalle righe a scopo di consultazione. L'emissione e i valori fiscali ufficiali (bolli, arrotondamenti, SdI) sono gestiti dal motore fiscale.</p></div>
<?php
return;
endif;

/* ---------- List ---------- */
$invoices = CtInvoice::listAll($q, 'FAI');
?>
<div class="page-head">
  <div><h1 class="page-title">Fatture</h1><div class="page-sub"><?php echo count($invoices); ?> fatture di vendita</div></div>
</div>
<form method="get" action="app.php" style="margin-bottom:16px;display:flex;gap:8px;max-width:460px">
  <input type="hidden" name="r" value="fatture">
  <input class="input" name="q" value="<?php echo h($q); ?>" placeholder="Cerca per numero o cliente…" style="height:42px">
  <button class="btn btn-ghost" type="submit"><?php echo ic('search'); ?> Cerca</button>
</form>
<div class="card table-card">
  <?php if (empty($invoices)): ?>
    <div class="empty">
      <div class="ico"><?php echo ic('book'); ?></div>
      <h3><?php echo $q !== '' ? 'Nessuna fattura trovata' : 'Nessuna fattura'; ?></h3>
      <p>Le fatture emesse dal motore fiscale compaiono qui, consultabili in interfaccia CulturaETS.</p>
    </div>
  <?php else: ?>
    <table class="tbl tbl-click">
      <thead><tr><th>Numero</th><th>Data</th><th>Cliente</th><th style="text-align:right">Imponibile</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($invoices as $f): $href = 'app.php?r=fatture&id=' . (int) $f['id_tes']; ?>
        <tr onclick="location.href='<?php echo $href; ?>'">
          <td class="cell-strong"><a href="<?php echo $href; ?>" onclick="event.stopPropagation()"><?php echo h($f['numdoc']); ?></a></td>
          <td class="cell-muted"><?php echo h($dfmt($f['datemi'])); ?></td>
          <td class="cell-muted"><?php echo h($f['ragso1'] ?: '—'); ?></td>
          <td class="cell-muted" style="text-align:right"><?php echo h($eur($f['imponibile'])); ?></td>
          <td style="text-align:right;color:var(--faint)"><?php echo ic('chevron'); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
