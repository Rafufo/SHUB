<?php
/* CulturaETS — super-admin console (cross-tenant). Vars: $user, $isSuper. */
$ENTS = array('BASE' => 'Base', 'ETS' => 'ETS', 'CULTURA' => 'Cultura', 'MUSEO' => 'Museo', 'BIBLIOTECA' => 'Biblioteca', 'REPUTATION_AI' => 'Reputation/AI');
$manageId = isset($_GET['manage']) ? (int) $_GET['manage'] : 0;

if ($manageId):
  $o = CtOrganization::find($manageId);
  if (!$o) { echo '<div class="alert alert-danger">Organizzazione non trovata.</div>'; return; }
  $active = CtSubscription::isActive($manageId);
  $codes = CtEntitlement::activeCodes($manageId);
  $members = CtMembership::members($manageId);
  ?>
  <div class="page-head">
    <div><h1 class="page-title"><?php echo h($o['name']); ?></h1><div class="page-sub">Company #<?php echo (int) $o['gazie_company_id']; ?> · org #<?php echo (int) $o['id']; ?> · stato <?php echo h($o['status']); ?></div></div>
    <div style="display:flex;gap:10px">
      <a class="btn btn-ghost" href="app.php?r=admin">← Tutte le organizzazioni</a>
            <?php if (CtGazieCompany::ready((int) $o['gazie_company_id'])): ?>
              <a class="btn btn-primary" href="app.php?org=<?php echo (int) $o['id']; ?>&amp;r=dashboard&amp;_context_token=<?php echo h(CtAppRequest::token(0)); ?>"><?php echo ic('arrow'); ?> Entra nel workspace</a>
              <form method="post" action="app.php?r=admin" style="display:inline"><input type="hidden" name="_action" value="admin_provision"><?php echo ct_form_token(); ?><input type="hidden" name="org_id" value="<?php echo (int) $o['id']; ?>"><button class="btn btn-ghost">Sincronizza permessi</button></form>
            <?php else: ?>
              <form method="post" action="app.php?r=admin" style="display:inline"><input type="hidden" name="_action" value="admin_provision"><?php echo ct_form_token(); ?><input type="hidden" name="org_id" value="<?php echo (int) $o['id']; ?>"><button class="btn btn-primary">Inizializza contabilità</button></form>
            <?php endif; ?>
    </div>
  </div>

  <div class="two-col">
    <div>
      <div class="card card-pad" style="margin-bottom:18px">
        <div class="section-title" style="margin-top:0">Abbonamento</div>
        <div style="display:flex;align-items:center;gap:12px">
          <span class="badge <?php echo $active ? 'badge-ok' : 'badge-neutral'; ?>"><span class="d"></span><?php echo $active ? 'Attivo' : 'Non attivo'; ?></span>
          <form method="post" action="app.php?r=admin" style="margin-left:auto;display:flex;gap:8px">
            <?php echo ct_form_token(); ?><input type="hidden" name="_action" value="admin_sub"><input type="hidden" name="org_id" value="<?php echo (int) $o['id']; ?>">
            <input type="hidden" name="sub_status" value="<?php echo $active ? 'canceled' : 'active'; ?>">
            <button class="btn btn-sm <?php echo $active ? 'btn-ghost' : 'btn-primary'; ?>"><?php echo $active ? 'Disattiva' : 'Attiva'; ?></button>
          </form>
        </div>
      </div>

      <div class="card card-pad">
        <div class="section-title" style="margin-top:0">Moduli / add-on (entitlement)</div>
        <table class="tbl" style="margin:0 -22px -22px"><tbody>
        <?php foreach ($ENTS as $code => $label): $has = in_array($code, $codes, true); ?>
          <tr>
            <td class="cell-strong"><?php echo h($label); ?> <span class="cell-muted" style="font-weight:400">(<?php echo h($code); ?>)</span></td>
            <td style="text-align:right">
              <?php if ($has): ?><span class="badge badge-ok" style="margin-right:8px"><span class="d"></span>Attivo</span><?php endif; ?>
              <form method="post" action="app.php?r=admin" style="display:inline">
                <?php echo ct_form_token(); ?><input type="hidden" name="_action" value="admin_entitlement"><input type="hidden" name="org_id" value="<?php echo (int) $o['id']; ?>">
                <input type="hidden" name="code" value="<?php echo h($code); ?>"><input type="hidden" name="op" value="<?php echo $has ? 'revoke' : 'grant'; ?>">
                <button class="btn btn-sm <?php echo $has ? 'btn-ghost' : 'btn-primary'; ?>"><?php echo $has ? 'Revoca' : 'Attiva'; ?></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody></table>
      </div>
    </div>

    <div class="card table-card">
      <div class="table-head"><h3>Membri (<?php echo count($members); ?>)</h3></div>
      <?php if (empty($members)): ?>
        <div class="empty" style="padding:30px"><p>Nessun membro.</p></div>
      <?php else: ?>
        <table class="tbl"><thead><tr><th>Utente</th><th>Ruolo</th><th>Stato</th></tr></thead><tbody>
        <?php foreach ($members as $m): ?>
          <tr><td class="cell-strong"><?php echo h($m['gazie_user_name']); ?></td><td class="cell-muted"><?php echo h($m['role']); ?></td><td><?php echo ((int) $m['active'] === 1) ? '<span class="badge badge-ok"><span class="d"></span>Attivo</span>' : '<span class="badge badge-neutral"><span class="d"></span>Disatt.</span>'; ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
      <?php endif; ?>
    </div>
  </div>
  <?php
  return;
endif;

$orgs = CtOrganization::all();
?>
<div class="page-head">
  <div><h1 class="page-title">Console organizzazioni</h1><div class="page-sub"><?php echo count($orgs); ?> organizzazioni sulla piattaforma</div></div>
  <form method="post" action="app.php?r=admin" style="display:flex;gap:8px">
    <?php echo ct_form_token(); ?><input type="hidden" name="_action" value="admin_org_create">
    <input class="input" name="name" placeholder="Nuova organizzazione…" style="height:40px">
    <button class="btn btn-primary"><?php echo ic('plus'); ?> Crea</button>
  </form>
</div>
<div class="card table-card">
  <table class="tbl">
    <thead><tr><th>Organizzazione</th><th>Company</th><th>Abbonamento</th><th>Moduli</th><th>Membri</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($orgs as $o):
      $active = CtSubscription::isActive((int) $o['id']);
      $codes = CtEntitlement::activeCodes((int) $o['id']);
      $mc = count(CtMembership::members((int) $o['id'])); ?>
      <tr>
        <td class="cell-strong"><?php echo h($o['name']); ?></td>
        <td class="cell-muted">#<?php echo (int) $o['gazie_company_id']; ?></td>
        <td><span class="badge <?php echo $active ? 'badge-ok' : 'badge-neutral'; ?>"><span class="d"></span><?php echo $active ? 'Attivo' : 'Non attivo'; ?></span></td>
        <td class="cell-muted"><?php echo count($codes); ?> attivi</td>
        <td class="cell-muted"><?php echo $mc; ?></td>
        <td style="text-align:right;white-space:nowrap">
          <a class="btn btn-sm btn-ghost" href="app.php?r=admin&manage=<?php echo (int) $o['id']; ?>">Gestisci</a>
          <a class="btn btn-sm btn-primary" href="app.php?org=<?php echo (int) $o['id']; ?>&amp;r=dashboard&amp;_context_token=<?php echo h(CtAppRequest::token(0)); ?>">Entra</a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
