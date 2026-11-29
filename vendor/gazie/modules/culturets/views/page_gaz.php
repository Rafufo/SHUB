<?php
/* CulturaETS — embedded fiscal-engine page. Renders a whitelisted engine URL inside the
   CulturaETS shell (iframe). The engine's own chrome is hidden globally, so only the
   functional content shows and the user never leaves CulturaETS. */
$u = isset($_GET['u']) ? (string) $_GET['u'] : 'contab/admin_movcon.php';
// Safe: <module>/<file>.php optionally followed by a simple query string; never traversal.
if (strpos($u, '..') !== false ||
    !preg_match('#^[a-z0-9]+/[a-z0-9_]+\.php(\?[A-Za-z0-9=&_%\.\-]*)?$#', $u)) {
    $u = 'contab/admin_movcon.php';
}
$src = '../' . $u;
$label = isset($_GET['t']) ? (string) $_GET['t'] : 'Gestionale';
$back = isset($_GET['back']) && preg_match('/^[a-z]+$/', $_GET['back']) ? $_GET['back'] : '';
?>
<div class="gaz-embed-bar">
  <?php if ($back): ?><a class="btn btn-sm btn-ghost" href="app.php?r=<?php echo h($back); ?>"><?php echo ic('arrow'); ?> Indietro</a><?php endif; ?>
  <span class="cell-strong"><?php echo h($label); ?></span>
</div>
<iframe class="gaz-embed" src="<?php echo h($src); ?>" title="<?php echo h($label); ?>"></iframe>
