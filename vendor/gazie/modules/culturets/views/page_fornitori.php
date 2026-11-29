<?php
/* CulturaETS — Fornitori (nativo): elenco, dettaglio, creazione, modifica.
   UI CulturaETS al 100%; i dati vengono dal motore GAzie (Anagrafica). Vars: $orgId, $user. */
$cod  = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$new  = !empty($_GET['new']);
$edit = !empty($_GET['edit']);
$q    = isset($_GET['q']) ? (string) $_GET['q'] : '';

$tipo = function ($s) { return $s === 'F' ? 'Persona fisica' : 'Persona giuridica'; };

/* ---------- Create / Edit ---------- */
if ($new || ($cod && $edit)):
  $c = $cod ? CtSupplier::find($cod) : null;
  if ($cod && !$c) { echo '<div class="alert alert-danger">Fornitore non trovato.</div>'; return; }
  $isEdit = (bool) $cod;
  $v = function ($k, $d = '') use ($c) { return ($c && isset($c[$k]) && $c[$k] !== null) ? $c[$k] : $d; };
  $cancel = $isEdit ? 'app.php?r=fornitori&id=' . $cod : 'app.php?r=fornitori';
  $sex = $v('sexper', 'G');
?>
<div class="page-head">
  <div><h1 class="page-title"><?php echo $isEdit ? 'Modifica fornitore' : 'Nuovo fornitore'; ?></h1>
    <div class="page-sub"><?php echo $isEdit ? h($v('ragso1')) : 'Inserisci un nuovo fornitore in anagrafica.'; ?></div></div>
  <a class="btn btn-ghost" href="<?php echo h($cancel); ?>">Annulla</a>
</div>
<div class="card card-pad" style="max-width:860px">
  <form method="post" action="app.php?r=fornitori<?php echo $isEdit ? '&id=' . $cod : ''; ?>">
    <?php echo ct_form_token(); ?><input type="hidden" name="_action" value="<?php echo $isEdit ? 'supplier_update' : 'supplier_create'; ?>">
    <?php if ($isEdit): ?><input type="hidden" name="id" value="<?php echo $cod; ?>"><?php endif; ?>
    <div class="section-title" style="margin-top:0">Anagrafica</div>
    <div class="form-grid">
      <div class="field full"><label>Ragione sociale *</label><input class="input" name="ragso1" required value="<?php echo h($v('ragso1')); ?>" placeholder="Denominazione o cognome nome"></div>
      <div class="field full"><label>Ragione sociale (riga 2)</label><input class="input" name="ragso2" value="<?php echo h($v('ragso2')); ?>"></div>
      <div class="field"><label>Tipo soggetto</label>
        <select class="select" name="sexper">
          <option value="G"<?php echo $sex !== 'F' ? ' selected' : ''; ?>>Persona giuridica</option>
          <option value="F"<?php echo $sex === 'F' ? ' selected' : ''; ?>>Persona fisica</option>
        </select>
      </div>
    </div>
    <div class="section-title">Sede</div>
    <div class="form-grid">
      <div class="field full"><label>Indirizzo</label><input class="input" name="indspe" value="<?php echo h($v('indspe')); ?>"></div>
      <div class="field"><label>CAP</label><input class="input" name="capspe" value="<?php echo h($v('capspe')); ?>"></div>
      <div class="field"><label>Città</label><input class="input" name="citspe" value="<?php echo h($v('citspe')); ?>"></div>
      <div class="field"><label>Prov.</label><input class="input" name="prospe" maxlength="2" value="<?php echo h($v('prospe')); ?>" placeholder="Es. MI"></div>
      <div class="field"><label>Paese (ISO)</label><input class="input" name="country" maxlength="3" value="<?php echo h($v('country', 'IT')); ?>"></div>
    </div>
    <div class="section-title">Dati fiscali e contatti</div>
    <div class="form-grid">
      <div class="field"><label>Partita IVA</label><input class="input" name="pariva" value="<?php echo h($v('pariva')); ?>"></div>
      <div class="field"><label>Codice fiscale</label><input class="input" name="codfis" value="<?php echo h($v('codfis')); ?>"></div>
      <div class="field"><label>Telefono</label><input class="input" name="telefo" value="<?php echo h($v('telefo')); ?>"></div>
      <div class="field"><label>Cellulare</label><input class="input" name="cell" value="<?php echo h($v('cell')); ?>"></div>
      <div class="field"><label>Email</label><input class="input" type="email" name="e_mail" value="<?php echo h($v('e_mail')); ?>"></div>
      <div class="field"><label>PEC</label><input class="input" type="email" name="pec_email" value="<?php echo h($v('pec_email')); ?>"></div>
    </div>
    <div class="form-actions">
      <a class="btn btn-ghost" href="<?php echo h($cancel); ?>">Annulla</a>
      <button class="btn btn-primary" type="submit"><?php echo ic($isEdit ? 'edit' : 'plus'); ?> <?php echo $isEdit ? 'Salva modifiche' : 'Crea fornitore'; ?></button>
    </div>
  </form>
</div>
<?php
return;
endif;

/* ---------- Detail ---------- */
if ($cod):
  $c = CtSupplier::find($cod);
  if (!$c) { echo '<div class="alert alert-danger">Fornitore non trovato.</div>'; return; }
  $addr = trim(($c['indspe'] ?? '') . '');
  $cityline = trim(trim(($c['capspe'] ?? '') . ' ' . ($c['citspe'] ?? '')) . (!empty($c['prospe']) ? ' (' . $c['prospe'] . ')' : ''));
?>
<div class="page-head">
  <div>
    <a class="btn btn-ghost btn-sm" href="app.php?r=fornitori" style="margin-bottom:10px"><?php echo ic('arrow'); ?> Tutti i fornitori</a>
    <h1 class="page-title"><?php echo h($c['ragso1']); ?><?php echo !empty($c['ragso2']) ? ' ' . h($c['ragso2']) : ''; ?></h1>
    <div class="page-sub"><span class="badge badge-brand"><span class="d"></span><?php echo h($tipo($c['sexper'] ?? 'G')); ?></span> · fornitore #<?php echo (int) $c['codice']; ?></div>
  </div>
  <a class="btn btn-ghost" href="app.php?r=fornitori&id=<?php echo $cod; ?>&edit=1"><?php echo ic('edit'); ?> Modifica</a>
</div>
<div class="two-col">
  <div class="card card-pad">
    <div class="section-title" style="margin-top:0">Recapiti</div>
    <table class="tbl" style="margin:0 -22px -22px"><tbody>
      <tr><td class="cell-muted">Indirizzo</td><td class="cell-strong" style="text-align:right"><?php echo $addr !== '' ? h($addr) : '—'; ?></td></tr>
      <tr><td class="cell-muted">Città</td><td class="cell-strong" style="text-align:right"><?php echo $cityline !== '' ? h($cityline) : '—'; ?></td></tr>
      <tr><td class="cell-muted">Paese</td><td class="cell-strong" style="text-align:right"><?php echo h($c['country'] ?: '—'); ?></td></tr>
      <tr><td class="cell-muted">Telefono</td><td class="cell-strong" style="text-align:right"><?php echo h($c['telefo'] ?: '—'); ?></td></tr>
      <tr><td class="cell-muted">Cellulare</td><td class="cell-strong" style="text-align:right"><?php echo h($c['cell'] ?: '—'); ?></td></tr>
      <tr><td class="cell-muted">Email</td><td class="cell-strong" style="text-align:right"><?php echo h($c['e_mail'] ?: '—'); ?></td></tr>
      <tr><td class="cell-muted">PEC</td><td class="cell-strong" style="text-align:right"><?php echo h($c['pec_email'] ?: '—'); ?></td></tr>
    </tbody></table>
  </div>
  <div class="card card-pad">
    <div class="section-title" style="margin-top:0">Dati fiscali</div>
    <table class="tbl" style="margin:0 -22px -22px"><tbody>
      <tr><td class="cell-muted">Partita IVA</td><td class="cell-strong" style="text-align:right"><?php echo h(($c['pariva'] && $c['pariva'] !== '0') ? $c['pariva'] : '—'); ?></td></tr>
      <tr><td class="cell-muted">Codice fiscale</td><td class="cell-strong" style="text-align:right"><?php echo h($c['codfis'] ?: '—'); ?></td></tr>
      <tr><td class="cell-muted">Tipo soggetto</td><td class="cell-strong" style="text-align:right"><?php echo h($tipo($c['sexper'] ?? 'G')); ?></td></tr>
      <tr><td class="cell-muted">Codice fornitore</td><td class="cell-strong" style="text-align:right"><?php echo (int) $c['codice']; ?></td></tr>
    </tbody></table>
  </div>
</div>
<?php
return;
endif;

/* ---------- List ---------- */
$suppliers = CtSupplier::listAll($q);
?>
<div class="page-head">
  <div><h1 class="page-title">Fornitori</h1><div class="page-sub"><?php echo count($suppliers); ?> fornitori in anagrafica</div></div>
  <a class="btn btn-primary" href="app.php?r=fornitori&new=1"><?php echo ic('plus'); ?> Nuovo fornitore</a>
</div>
<form method="get" action="app.php" style="margin-bottom:16px;display:flex;gap:8px;max-width:460px">
  <input type="hidden" name="r" value="fornitori">
  <input class="input" name="q" value="<?php echo h($q); ?>" placeholder="Cerca per nome, P.IVA o codice fiscale…" style="height:42px">
  <button class="btn btn-ghost" type="submit"><?php echo ic('search'); ?> Cerca</button>
</form>
<div class="card table-card">
  <?php if (empty($suppliers)): ?>
    <div class="empty">
      <div class="ico"><?php echo ic('inbox'); ?></div>
      <h3><?php echo $q !== '' ? 'Nessun fornitore trovato' : 'Nessun fornitore ancora'; ?></h3>
      <p><?php echo $q !== '' ? 'Prova con un altro termine di ricerca.' : 'Aggiungi il primo fornitore all\'anagrafica dell\'organizzazione.'; ?></p>
      <?php if ($q === ''): ?><div style="margin-top:14px"><a class="btn btn-primary" href="app.php?r=fornitori&new=1"><?php echo ic('plus'); ?> Nuovo fornitore</a></div><?php endif; ?>
    </div>
  <?php else: ?>
    <table class="tbl tbl-click">
      <thead><tr><th>Ragione sociale</th><th>P. IVA</th><th>Cod. fiscale</th><th>Città</th><th>Contatti</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($suppliers as $c):
        $href = 'app.php?r=fornitori&id=' . (int) $c['codice'];
        $city = trim(($c['citspe'] ?? '') . (!empty($c['prospe']) ? ' (' . $c['prospe'] . ')' : ''));
        $contact = $c['e_mail'] ?: ($c['telefo'] ?: ''); ?>
        <tr onclick="location.href='<?php echo $href; ?>'">
          <td class="cell-strong"><a href="<?php echo $href; ?>" onclick="event.stopPropagation()"><?php echo h($c['ragso1']); ?><?php echo !empty($c['ragso2']) ? ' ' . h($c['ragso2']) : ''; ?></a></td>
          <td class="cell-muted"><?php echo h(($c['pariva'] && $c['pariva'] !== '0') ? $c['pariva'] : '—'); ?></td>
          <td class="cell-muted"><?php echo h($c['codfis'] ?: '—'); ?></td>
          <td class="cell-muted"><?php echo $city !== '' ? h($city) : '—'; ?></td>
          <td class="cell-muted"><?php echo $contact !== '' ? h($contact) : '—'; ?></td>
          <td style="text-align:right;color:var(--faint)"><?php echo ic('chevron'); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
