<?php
/* CulturaETS — Progetti: elenco, dettaglio, creazione e modifica. Vars: $orgId, $user, $tenant. */
$pid  = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$new  = !empty($_GET['new']);
$edit = !empty($_GET['edit']);

$LBL = array('ACTIVE' => 'Attivo', 'PLANNED' => 'Pianificato', 'SUSPENDED' => 'Sospeso', 'CLOSED' => 'Concluso');
$SC  = array('ACTIVE' => 'badge-ok', 'PLANNED' => 'badge-brand', 'SUSPENDED' => 'badge-warn', 'CLOSED' => 'badge-neutral');
$money = function ($v) { return ($v !== null && $v !== '') ? '€ ' . number_format((float) $v, 2, ',', '.') : '—'; };

/* ---------- Create / Edit form (shared) ---------- */
if ($new || ($pid && $edit)):
  $p = $pid ? CtProject::find($orgId, $pid) : null;
  if ($pid && !$p) { echo '<div class="alert alert-danger">Progetto non trovato.</div>'; return; }
  $isEdit = (bool) $pid;
  $val = function ($k, $d = '') use ($p) { return ($p && isset($p[$k]) && $p[$k] !== null) ? $p[$k] : $d; };
  $cancel = $isEdit ? 'app.php?r=progetti&id=' . $pid : 'app.php?r=progetti';
  $curStatus = $val('status', 'ACTIVE');
?>
<div class="page-head">
  <div><h1 class="page-title"><?php echo $isEdit ? 'Modifica progetto' : 'Nuovo progetto'; ?></h1>
    <div class="page-sub"><?php echo $isEdit ? h($p['title']) : 'Crea un progetto e inizia a misurarne l\'impatto.'; ?></div></div>
  <a class="btn btn-ghost" href="<?php echo h($cancel); ?>">Annulla</a>
</div>
<div class="card card-pad" style="max-width:820px">
  <form method="post" action="app.php?r=progetti<?php echo $isEdit ? '&id=' . $pid : ''; ?>">
    <?php echo ct_form_token(); ?><input type="hidden" name="_action" value="<?php echo $isEdit ? 'project_update' : 'project_create'; ?>">
    <?php if ($isEdit): ?><input type="hidden" name="id" value="<?php echo $pid; ?>"><?php endif; ?>
    <div class="form-grid">
      <div class="field full"><label>Titolo *</label><input class="input" name="title" required value="<?php echo h($val('title')); ?>" placeholder="Es. Festival Cultura Viva 2026"></div>
      <div class="field full"><label>Descrizione</label><textarea class="textarea" name="description" placeholder="Obiettivi e attività principali del progetto"><?php echo h($val('description')); ?></textarea></div>
      <div class="field"><label>Stato</label>
        <select class="select" name="status">
          <?php foreach ($LBL as $k => $lab): ?>
            <option value="<?php echo $k; ?>"<?php echo $curStatus === $k ? ' selected' : ''; ?>><?php echo $lab; ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field"><label>Responsabile</label><input class="input" name="responsible" value="<?php echo h($val('responsible')); ?>" placeholder="Nome e cognome"></div>
      <div class="field"><label>Inizio</label><input class="input" type="date" name="period_start" value="<?php echo h($val('period_start')); ?>"></div>
      <div class="field"><label>Fine</label><input class="input" type="date" name="period_end" value="<?php echo h($val('period_end')); ?>"></div>
      <div class="field"><label>Budget (€)</label><input class="input" type="number" step="0.01" min="0" name="budget" value="<?php echo h($val('budget')); ?>" placeholder="0,00"></div>
      <div class="field"><label>Finanziatore</label><input class="input" name="funder" value="<?php echo h($val('funder')); ?>" placeholder="Es. Fondazione / Bando"></div>
    </div>
    <div class="form-actions">
      <a class="btn btn-ghost" href="<?php echo h($cancel); ?>">Annulla</a>
      <button class="btn btn-primary" type="submit"><?php echo ic($isEdit ? 'edit' : 'plus'); ?> <?php echo $isEdit ? 'Salva modifiche' : 'Crea progetto'; ?></button>
    </div>
  </form>
</div>
<?php
return;
endif;

/* ---------- Detail ---------- */
if ($pid):
  $p = CtProject::find($orgId, $pid);
  if (!$p) { echo '<div class="alert alert-danger">Progetto non trovato.</div>'; return; }
  $sc = isset($SC[$p['status']]) ? $SC[$p['status']] : 'badge-neutral';
  $slbl = isset($LBL[$p['status']]) ? $LBL[$p['status']] : $p['status'];
  $period = ($p['period_start'] ?: '—') . ($p['period_end'] ? ' → ' . h($p['period_end']) : '');
?>
<div class="page-head">
  <div>
    <a class="btn btn-ghost btn-sm" href="app.php?r=progetti" style="margin-bottom:10px"><?php echo ic('arrow'); ?> Tutti i progetti</a>
    <h1 class="page-title"><?php echo h($p['title']); ?></h1>
    <div class="page-sub"><span class="badge <?php echo $sc; ?>"><span class="d"></span><?php echo h($slbl); ?></span></div>
  </div>
  <div style="display:flex;gap:8px;align-items:flex-start">
    <a class="btn btn-ghost" href="app.php?r=progetti&id=<?php echo $pid; ?>&edit=1"><?php echo ic('edit'); ?> Modifica</a>
    <form method="post" action="app.php?r=progetti" onsubmit="return confirm('Eliminare definitivamente questo progetto?');" style="display:inline">
      <?php echo ct_form_token(); ?><input type="hidden" name="_action" value="project_delete"><input type="hidden" name="id" value="<?php echo $pid; ?>">
      <button class="btn btn-ghost" style="color:var(--danger)"><?php echo ic('trash'); ?> Elimina</button>
    </form>
  </div>
</div>
<div class="two-col">
  <div class="card card-pad">
    <div class="section-title" style="margin-top:0">Descrizione</div>
    <p style="margin:0;color:<?php echo $p['description'] ? 'var(--ink)' : 'var(--faint)'; ?>;line-height:1.6"><?php echo $p['description'] ? nl2br(h($p['description'])) : 'Nessuna descrizione.'; ?></p>
  </div>
  <div class="card card-pad">
    <div class="section-title" style="margin-top:0">Dettagli</div>
    <table class="tbl" style="margin:0 -22px -22px"><tbody>
      <tr><td class="cell-muted">Stato</td><td style="text-align:right"><span class="badge <?php echo $sc; ?>"><span class="d"></span><?php echo h($slbl); ?></span></td></tr>
      <tr><td class="cell-muted">Responsabile</td><td class="cell-strong" style="text-align:right"><?php echo h($p['responsible'] ?: '—'); ?></td></tr>
      <tr><td class="cell-muted">Periodo</td><td class="cell-strong" style="text-align:right"><?php echo h($period); ?></td></tr>
      <tr><td class="cell-muted">Budget</td><td class="cell-strong" style="text-align:right"><?php echo h($money($p['budget'])); ?></td></tr>
      <tr><td class="cell-muted">Finanziatore</td><td class="cell-strong" style="text-align:right"><?php echo h($p['funder'] ?: '—'); ?></td></tr>
      <tr><td class="cell-muted">Commessa collegata</td><td class="cell-strong" style="text-align:right"><?php echo $p['gazie_commessa_id'] ? '#' . (int) $p['gazie_commessa_id'] : '—'; ?></td></tr>
    </tbody></table>
  </div>
</div>
<?php
return;
endif;

/* ---------- List ---------- */
$projects = CtProject::listForOrg($orgId);
?>
<div class="page-head">
  <div><h1 class="page-title">Progetti &amp; Impatto</h1><div class="page-sub"><?php echo count($projects); ?> progetti · obiettivi, indicatori e valutazione</div></div>
  <a class="btn btn-primary" href="app.php?r=progetti&new=1"><?php echo ic('plus'); ?> Nuovo progetto</a>
</div>
<div class="card table-card">
  <?php if (empty($projects)): ?>
    <div class="empty">
      <div class="ico"><?php echo ic('briefcase'); ?></div>
      <h3>Nessun progetto ancora</h3>
      <p>I progetti raccolgono obiettivi, indicatori, eventi e la valutazione d'impatto.</p>
      <div style="margin-top:14px"><a class="btn btn-primary" href="app.php?r=progetti&new=1"><?php echo ic('plus'); ?> Crea il primo progetto</a></div>
    </div>
  <?php else: ?>
    <table class="tbl tbl-click">
      <thead><tr><th>Titolo</th><th>Stato</th><th>Responsabile</th><th>Periodo</th><th>Budget</th><th>Finanziatore</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($projects as $p):
        $sc = isset($SC[$p['status']]) ? $SC[$p['status']] : 'badge-neutral';
        $slbl = isset($LBL[$p['status']]) ? $LBL[$p['status']] : $p['status'];
        $href = 'app.php?r=progetti&id=' . (int) $p['id']; ?>
        <tr onclick="location.href='<?php echo $href; ?>'">
          <td class="cell-strong"><a href="<?php echo $href; ?>" onclick="event.stopPropagation()"><?php echo h($p['title']); ?></a></td>
          <td><span class="badge <?php echo $sc; ?>"><span class="d"></span><?php echo h($slbl); ?></span></td>
          <td class="cell-muted"><?php echo h($p['responsible'] ?: '—'); ?></td>
          <td class="cell-muted"><?php echo h($p['period_start'] ?: '—'); ?><?php echo $p['period_end'] ? ' → ' . h($p['period_end']) : ''; ?></td>
          <td class="cell-muted"><?php echo h($money($p['budget'])); ?></td>
          <td class="cell-muted"><?php echo h($p['funder'] ?: '—'); ?></td>
          <td style="text-align:right;color:var(--faint)"><?php echo ic('chevron'); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
<?php
/* end progetti */
