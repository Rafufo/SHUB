<?php
/* CulturaETS — Adempimenti / Compliance. Vars: $orgId. */
$today = date('Y-m-d');
$list = CtCompliance::checklist($orgId);
$alerts = CtCompliance::alerts($orgId, $today);
?>
<div class="page-head"><div><h1 class="page-title">Adempimenti</h1><div class="page-sub">Obblighi generati dalle regole normative versionate. Alert su scadenze.</div></div></div>

<div class="grid stats" style="margin-bottom:6px">
  <div class="card stat"><div class="ico"><?php echo ic('shield'); ?></div><div class="val"><?php echo count($list); ?></div><div class="lbl">Adempimenti totali</div></div>
  <div class="card stat"><div class="ico"><?php echo ic('file'); ?></div><div class="val" style="color:var(--danger)"><?php echo count($alerts['overdue']); ?></div><div class="lbl">Scaduti</div></div>
  <div class="card stat"><div class="ico"><?php echo ic('inbox'); ?></div><div class="val" style="color:var(--warn)"><?php echo count($alerts['due_soon']); ?></div><div class="lbl">In scadenza (30gg)</div></div>
</div>

<div class="card table-card" style="margin-top:16px">
  <div class="table-head"><h3>Checklist adempimenti</h3></div>
  <?php if (empty($list)): ?>
    <div class="empty"><div class="ico"><?php echo ic('shield'); ?></div><h3>Nessun adempimento</h3><p>Gli adempimenti vengono generati automaticamente dalle regole normative applicabili all'ente.</p></div>
  <?php else: ?>
    <table class="tbl"><thead><tr><th>Adempimento</th><th>Norma</th><th>Scadenza</th><th>Responsabile</th><th>Stato</th></tr></thead><tbody>
    <?php foreach ($list as $o):
      $st = array('OPEN' => array('Aperto', 'badge-brand'), 'IN_PROGRESS' => array('In corso', 'badge-warn'), 'DONE' => array('Completato', 'badge-ok'), 'WAIVED' => array('Esonerato', 'badge-neutral'));
      $sc = isset($st[$o['status']]) ? $st[$o['status']] : array($o['status'], 'badge-neutral');
      $overdue = ($o['due_at'] && $o['due_at'] < $today && in_array($o['status'], array('OPEN', 'IN_PROGRESS'), true)); ?>
      <tr>
        <td class="cell-strong"><?php echo h($o['title']); ?></td>
        <td class="cell-muted"><?php echo h($o['rule_code']); ?> v<?php echo h($o['rule_version']); ?></td>
        <td class="<?php echo $overdue ? '' : 'cell-muted'; ?>" style="<?php echo $overdue ? 'color:var(--danger);font-weight:600' : ''; ?>"><?php echo h($o['due_at'] ?: '—'); ?></td>
        <td class="cell-muted"><?php echo h($o['responsible'] ?: '—'); ?></td>
        <td><span class="badge <?php echo $sc[1]; ?>"><span class="d"></span><?php echo h($sc[0]); ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</div>
