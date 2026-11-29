<?php
/*
 * CulturaETS — document extraction review UI (split view: source vs extracted fields).
 * Tenant resolved server-side; requires the documents permission. Applies accept/reject/edit
 * via CtExtractionReview (audited).
 */
require("../../library/include/datlib.inc.php");

$base = __DIR__ . '/classes/';
require_once($base . 'CtTenant.php');
require_once($base . 'CtPermission.php');
require_once($base . 'CtExtractionReview.php');
require_once($base . 'CtDocument.php');

if (empty($_SESSION['user_name'])) {
    header('Location: ../root/admin.php');
    exit;
}
$user = $_SESSION['user_name'];
$org = CtTenant::currentOrganization();
if ($org === null) {
    header($_SERVER['SERVER_PROTOCOL'] . ' 403 Forbidden', true, 403);
    exit('Nessuna organizzazione corrente.');
}
$orgId = (int) $org['id'];
if (!CtPermission::can($orgId, $user, 'documents.view') && !CtPermission::can($orgId, $user, 'documents.manage')) {
    header($_SERVER['SERVER_PROTOCOL'] . ' 403 Forbidden', true, 403);
    exit('Permesso negato.');
}
$canWrite = CtPermission::can($orgId, $user, 'documents.manage') || CtPermission::can($orgId, $user, 'org.view');

$versionId = isset($_REQUEST['version_id']) ? (int) $_REQUEST['version_id'] : 0;
$action = isset($_POST['do']) ? $_POST['do'] : '';
$field = isset($_POST['field']) ? (string) $_POST['field'] : '';
$msg = '';

if ($action && $versionId > 0 && $canWrite) {
    if ($action === 'accept') {
        CtExtractionReview::accept($orgId, $versionId, $field, $user);
    } elseif ($action === 'reject') {
        CtExtractionReview::reject($orgId, $versionId, $field, $user);
    } elseif ($action === 'edit') {
        CtExtractionReview::edit($orgId, $versionId, $field, isset($_POST['value']) ? (string) $_POST['value'] : '', $user);
    }
    $msg = 'Aggiornato.';
}

$review = $versionId > 0 ? CtExtractionReview::build($orgId, $versionId) : array('doc_type' => null, 'fields' => array());
function e($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html><html lang="it"><head><meta charset="utf-8"><title>Revisione documento</title>
<style>
body{font:14px system-ui,Segoe UI,Arial,sans-serif;margin:16px;color:#1c2530}
.split{display:flex;gap:18px}.col{flex:1;border:1px solid #e7e9ee;border-radius:8px;padding:14px}
table{border-collapse:collapse;width:100%}td,th{padding:6px 8px;border-bottom:1px solid #eee;text-align:left;vertical-align:top}
.conf{color:#6a2c70;font-weight:600}.cur{color:#5b6675}.btn{padding:4px 10px;border:1px solid #ddd;border-radius:6px;background:#fff;cursor:pointer}
.ok{color:#1a7f37}
</style></head><body>
<h2>Revisione estrazione documento <?php echo $review['doc_type'] ? '(' . e($review['doc_type']) . ')' : ''; ?></h2>
<?php if ($msg) {
    echo '<p class="ok">' . e($msg) . '</p>';
} ?>
<div class="split">
  <div class="col">
    <h3>Documento (fonte)</h3>
    <p class="cur">Versione #<?php echo (int) $versionId; ?>. Anteprima/allegato disponibile via download autorizzato.</p>
  </div>
  <div class="col">
    <h3>Campi estratti</h3>
    <?php if (!$review['fields']) {
        echo '<p class="cur">Nessuna estrazione per questa versione.</p>';
    } else { ?>
    <table>
      <tr><th>Campo</th><th>Valore corrente</th><th>Estratto</th><th>Conf.</th><th>Azioni</th></tr>
      <?php foreach ($review['fields'] as $f) { ?>
      <tr>
        <td><?php echo e($f['field']); ?></td>
        <td class="cur"><?php echo e($f['current_value']); ?></td>
        <td><?php echo e(is_scalar($f['extracted_value']) ? $f['extracted_value'] : json_encode($f['extracted_value'])); ?></td>
        <td class="conf"><?php echo $f['confidence'] !== null ? round($f['confidence'] * 100) . '%' : '-'; ?></td>
        <td>
          <?php if ($canWrite) { ?>
          <form method="post" style="display:inline">
            <input type="hidden" name="token" value="<?php echo function_exists('newToken') ? newToken() : ''; ?>">
            <input type="hidden" name="version_id" value="<?php echo (int) $versionId; ?>">
            <input type="hidden" name="field" value="<?php echo e($f['field']); ?>">
            <button class="btn" name="do" value="accept">Accetta</button>
            <button class="btn" name="do" value="reject">Rifiuta</button>
            <input type="text" name="value" placeholder="modifica" size="14">
            <button class="btn" name="do" value="edit">Salva</button>
          </form>
          <?php } ?>
        </td>
      </tr>
      <?php } ?>
    </table>
    <?php } ?>
  </div>
</div>
</body></html>
