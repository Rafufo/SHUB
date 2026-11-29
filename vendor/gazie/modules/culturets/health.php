<?php
/*
 * CulturaETS — module skeleton health/status page.
 * Follows GAzie page conventions: bootstrap via datlib.inc.php, session auth,
 * admin-only (Abilit == 9). No business feature; verifies the module loads and
 * the platform is wired (GAzie version + a live DB read).
 */
require("../../library/include/datlib.inc.php");

// Require an authenticated session (GAzie starts the session in function.inc.php).
if (empty($_SESSION['user_name'])) {
    header("Location: ../root/admin.php");
    exit;
}

// Admin-only: Abilit == 9 is the GAzie super-admin level.
$user_data = gaz_dbi_get_row($gTables['admin'], "user_name", $_SESSION['user_name']);
if (!$user_data || (int) $user_data['Abilit'] !== 9) {
    header($_SERVER['SERVER_PROTOCOL'] . ' 403 Forbidden', true, 403);
    echo 'CulturaETS: accesso riservato all\'amministratore.';
    exit;
}

// Live, non-mock status data.
$gazieVersion = defined('GAZIE_VERSION') ? GAZIE_VERSION : 'n/d';
$companyId = isset($_SESSION['company_id']) ? (int) $_SESSION['company_id'] : 1;
$dbRead = ($user_data ? 'OK' : 'KO'); // a successful $gTables['admin'] read proves DB connectivity
$moduleDir = __DIR__;

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="it">
<head><meta charset="utf-8"><title>CulturaETS — Stato</title>
<style>
body{font:14px system-ui,Segoe UI,Arial,sans-serif;margin:24px;color:#222}
h1{font-size:1.3em;margin:0 0 4px} .sub{color:#666;margin:0 0 18px}
table{border-collapse:collapse} td{padding:6px 12px;border-bottom:1px solid #eee}
td:first-child{color:#555} .ok{color:#1a7f37;font-weight:600}
</style></head>
<body>
<h1>CulturaETS</h1>
<p class="sub">Modulo attivo su GAzie. Pagina di stato (solo amministratore).</p>
<table>
<tr><td>Stato modulo</td><td class="ok">CARICATO</td></tr>
<tr><td>Base applicativa</td><td>GAzie <?php echo htmlspecialchars($gazieVersion, ENT_QUOTES, 'UTF-8'); ?></td></tr>
<tr><td>Lettura database</td><td class="<?php echo $dbRead === 'OK' ? 'ok' : ''; ?>"><?php echo $dbRead; ?></td></tr>
<tr><td>Azienda corrente (company_id)</td><td><?php echo $companyId; ?></td></tr>
<tr><td>Amministratore</td><td><?php echo htmlspecialchars($_SESSION['user_name'], ENT_QUOTES, 'UTF-8'); ?></td></tr>
<tr><td>Percorso modulo</td><td><?php echo htmlspecialchars(str_replace('\\', '/', $moduleDir), ENT_QUOTES, 'UTF-8'); ?></td></tr>
</table>
</body>
</html>
