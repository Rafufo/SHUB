<?php
/*
 * CulturaETS — application (modern, self-contained UI over the CulturaETS backend).
 * GAzie is used only as the hidden fiscal engine (Contabilità/Anagrafiche/Fatturazione links).
 * All CulturaETS modules render as native CulturaETS pages using the Ct* classes.
 */
require("../../library/include/datlib.inc.php");

$base = __DIR__ . '/classes/';
foreach (array('CtDb', 'CtTenant', 'CtDashboard', 'CtProject', 'CtSocio', 'CtRuntsLookup', 'CtOrgProfile',
    'CtGovernance', 'CtVolunteer', 'CtCompliance', 'CtMuseum', 'CtLibrary', 'CtArchive', 'CtArchiveSearch',
    'CtReputation', 'CtReputationCampaign',
    'CtOrganization', 'CtMembership', 'CtEntitlement', 'CtSubscription', 'CtPlatform', 'CtGazieModules', 'CtCustomer', 'CtSupplier', 'CtArticle', 'CtInvoice', 'CtLedger', 'CtGazieCompany') as $c) {
    require_once($base . $c . '.php');
}

if (empty($_SESSION['user_name'])) {
    header('Location: ../root/admin.php');
    exit;
}
$user = $_SESSION['user_name'];
require_once $base . 'CtAppRequest.php';
$isSuper = CtPlatform::isSuperAdmin($user);
$route = isset($_GET['r']) ? (string) $_GET['r'] : 'dashboard';

// Super-admin impersonation: enter/leave a specific organization's workspace by id.
if ($isSuper && (isset($_GET['exit_admin']) || isset($_GET['org']))
    && !CtAppRequest::validToken($_GET['_context_token'] ?? null, 0)) {
    http_response_code(403);
    exit('Cambio organizzazione non valido. Riaprire la console organizzazioni.');
}
if ($isSuper && isset($_GET['exit_admin'])) {
    if (!empty($_SESSION['ct_admin_previous_company'])) {
        changeEnterprise((int) $_SESSION['ct_admin_previous_company']);
    }
    unset($_SESSION['ct_admin_org'], $_SESSION['ct_admin_previous_company']);
    header('Location: app.php?r=admin'); exit;
}
if ($isSuper && isset($_GET['org']) && $_GET['org'] !== '') {
    $requestedOrg = CtOrganization::find((int) $_GET['org']);
    if (!$requestedOrg || !CtGazieCompany::ready((int) $requestedOrg['gazie_company_id'])) {
        http_response_code(409);
        exit('L’azienda contabile dell’organizzazione non è inizializzata. Usare il comando di inizializzazione dalla console.');
    }
    if (empty($_SESSION['ct_admin_previous_company'])) {
        $_SESSION['ct_admin_previous_company'] = (int) ($_SESSION['company_id'] ?? 1);
    }
    changeEnterprise((int) $requestedOrg['gazie_company_id']);
    $_SESSION['ct_admin_org'] = (int) $requestedOrg['id'];
}
$adminOrgId = ($isSuper && !empty($_SESSION['ct_admin_org'])) ? (int) $_SESSION['ct_admin_org'] : 0;
$impersonating = false;

if ($adminOrgId > 0) {
    $org = CtOrganization::find($adminOrgId);
    $impersonating = ($org !== null);
} else {
    $org = CtTenant::currentOrganization();
}

// A platform admin who lands without an explicit route (and isn't managing an org) starts on the console.
if ($isSuper && !$impersonating && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['r'])) {
    header('Location: app.php?r=admin'); exit;
}

// The super-admin console does not require an org context.
if ($route === 'admin') {
    if (!$isSuper) { http_response_code(403); exit('Accesso riservato agli amministratori di piattaforma.'); }
    $orgId = 0;
    $tenant = 'Amministrazione piattaforma';
} else {
    if ($org === null) {
        if ($isSuper) { header('Location: app.php?r=admin'); exit; }
        http_response_code(403);
        exit('Nessuna organizzazione CulturaETS associata alla società corrente.');
    }
    $orgId = (int) $org['id'];
    $tenant = isset($org['name']) ? $org['name'] : 'CulturaETS';
    if (!$isSuper) {
        $membership = CtMembership::find($orgId, $user);
        if (!$membership || (int) $membership['active'] !== 1) {
            http_response_code(403);
            exit('Utente non abilitato a questa organizzazione.');
        }
    }
}

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function ct_form_token() {
    global $orgId;
    return '<input type="hidden" name="_csrf" value="' . h(CtAppRequest::token($orgId)) . '">';
}

// Check the action independently of the requested page: changing ?r= must never
// allow a POST to bypass company isolation or write permissions.
$requestAction = $_POST['_action'] ?? '';
if (CtAppRequest::usesEngine($route, $requestAction)
    && !CtAppRequest::engineMatches($org, $_SESSION['company_id'] ?? null, $gTables)) {
    http_response_code(409);
    exit('Azienda contabile non allineata all’organizzazione. Selezionare in GAzie l’azienda associata prima di accedere alla gestione finanziaria.');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CtAppRequest::validToken($_POST['_csrf'] ?? null, $orgId)) {
        http_response_code(403);
        exit('Sessione del modulo non valida o organizzazione cambiata. Ricaricare la pagina.');
    }
    if (!CtAppRequest::canAct($requestAction, $orgId, $user, $isSuper)) {
        http_response_code(403);
        exit('Operazione non consentita per questa organizzazione.');
    }
}

/* Feather-style inline icons */
function ic($n) {
    $p = array(
        'grid' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>',
        'users' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'folder' => '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
        'search' => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
        'file' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>',
        'book' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        'briefcase' => '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>',
        'building' => '<rect x="4" y="2" width="16" height="20" rx="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01M16 6h.01M8 10h.01M16 10h.01M8 14h.01M16 14h.01"/>',
        'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'landmark' => '<line x1="3" y1="22" x2="21" y2="22"/><line x1="6" y1="18" x2="6" y2="11"/><line x1="10" y1="18" x2="10" y2="11"/><line x1="14" y1="18" x2="14" y2="11"/><line x1="18" y1="18" x2="18" y2="11"/><polygon points="12 2 20 7 4 7"/>',
        'plus' => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
        'arrow' => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'menu' => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
        'inbox' => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
        'heart' => '<path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 1 0-7.78 7.78L12 21.23l8.84-8.84a5.5 5.5 0 0 0 0-7.78z"/>',
        'chevron' => '<polyline points="9 18 15 12 9 6"/>',
        'edit' => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.12 2.12 0 0 1 3 3L12 15l-4 1 1-4z"/>',
        'trash' => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
        'euro' => '<path d="M18 7a6 6 0 1 0 0 10"/><line x1="4" y1="10" x2="14" y2="10"/><line x1="4" y1="14" x2="12" y2="14"/>',
    );
    $d = isset($p[$n]) ? $p[$n] : $p['grid'];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . $d . '</svg>';
}

/* ---- Routing + POST (PRG) ---- */
$route = isset($_GET['r']) ? (string) $_GET['r'] : 'dashboard';
$flash = null;
if (isset($_SESSION['ct_flash'])) { $flash = $_SESSION['ct_flash']; unset($_SESSION['ct_flash']); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['_action']) ? $_POST['_action'] : '';
    if ($action === 'project_create') {
        $r = CtProject::create($orgId, $_POST);
        $_SESSION['ct_flash'] = $r['ok']
            ? array('ok', 'Progetto creato correttamente.')
            : array('err', 'Errore: ' . ($r['error'] ?: 'creazione non riuscita') . '.');
        header('Location: app.php?r=progetti' . ($r['ok'] && !empty($r['id']) ? '&id=' . (int) $r['id'] : '&new=1')); exit;
    }
    if ($action === 'project_update') {
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $r = CtProject::update($orgId, $id, $_POST);
        $_SESSION['ct_flash'] = $r['ok']
            ? array('ok', 'Progetto aggiornato.')
            : array('err', 'Errore: ' . ($r['error'] ?: 'aggiornamento non riuscito') . '.');
        header('Location: app.php?r=progetti&id=' . $id . ($r['ok'] ? '' : '&edit=1')); exit;
    }
    if ($action === 'project_delete') {
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $ok = CtProject::delete($orgId, $id);
        $_SESSION['ct_flash'] = $ok ? array('ok', 'Progetto eliminato.') : array('err', 'Eliminazione non riuscita.');
        header('Location: app.php?r=progetti'); exit;
    }
    if ($action === 'socio_create') {
        $ref = isset($_POST['person_ref']) ? (int) $_POST['person_ref'] : 0;
        $r = CtSocio::request($orgId, $ref, $_POST);
        if ($r['ok'] && !empty($_POST['admit_now'])) { CtSocio::admit($orgId, $r['id']); }
        $_SESSION['ct_flash'] = $r['ok']
            ? array('ok', 'Socio registrato correttamente.')
            : array('err', 'Errore: ' . ($r['error'] ?: 'registrazione non riuscita') . '.');
        header('Location: app.php?r=soci'); exit;
    }
    if ($action === 'gov_body_create') {
        $r = CtGovernance::createBody($orgId, $_POST, $user);
        $_SESSION['ct_flash'] = $r['ok'] ? array('ok', 'Organo creato.') : array('err', 'Errore: ' . ($r['error'] ?: 'operazione non riuscita') . '.');
        header('Location: app.php?r=governance'); exit;
    }
    if ($action === 'gov_appoint') {
        $r = CtGovernance::appoint($orgId, $_POST, $user);
        $_SESSION['ct_flash'] = $r['ok'] ? array('ok', 'Nomina registrata.') : array('err', 'Errore: ' . ($r['error'] ?: 'operazione non riuscita') . '.');
        header('Location: app.php?r=governance'); exit;
    }
    if ($action === 'volunteer_create') {
        $ref = isset($_POST['person_ref']) ? (int) $_POST['person_ref'] : 0;
        $r = CtVolunteer::create($orgId, $ref, $_POST);
        $_SESSION['ct_flash'] = $r['ok'] ? array('ok', 'Volontario registrato.') : array('err', 'Errore: ' . ($r['error'] ?: 'operazione non riuscita') . '.');
        header('Location: app.php?r=volontari'); exit;
    }
    if ($action === 'museum_collection_create') {
        $r = CtMuseum::createCollection($orgId, $_POST);
        $_SESSION['ct_flash'] = $r['ok'] ? array('ok', 'Collezione creata.') : array('err', 'Errore: ' . ($r['error'] ?: 'operazione non riuscita') . '.');
        header('Location: app.php?r=museo'); exit;
    }
    if ($action === 'museum_record_create') {
        $cid = isset($_POST['collection_id']) ? (int) $_POST['collection_id'] : 0;
        $r = CtMuseum::addRecord($orgId, $cid, $_POST);
        $_SESSION['ct_flash'] = $r['ok'] ? array('ok', 'Scheda catalografica creata.') : array('err', 'Errore: ' . ($r['error'] ?: 'operazione non riuscita') . '.');
        header('Location: app.php?r=museo&collection=' . $cid); exit;
    }
    if ($action === 'library_record_create') {
        $r = CtLibrary::createRecord($orgId, $_POST);
        $_SESSION['ct_flash'] = $r['ok'] ? array('ok', 'Record bibliografico creato.') : array('err', 'Errore: ' . ($r['error'] ?: 'operazione non riuscita') . '.');
        header('Location: app.php?r=biblioteca'); exit;
    }
    if ($action === 'archive_node_create') {
        $r = CtArchive::createNode($orgId, $_POST);
        $_SESSION['ct_flash'] = $r['ok'] ? array('ok', 'Nodo archivistico creato.') : array('err', 'Errore: ' . ($r['error'] ?: 'operazione non riuscita') . '.');
        $back = isset($_POST['parent_id']) && $_POST['parent_id'] !== '' ? '&node=' . (int) $_POST['parent_id'] : '';
        header('Location: app.php?r=archivi' . $back); exit;
    }
    if ($action === 'customer_create') {
        $code = CtCustomer::create($_POST);
        $_SESSION['ct_flash'] = $code
            ? array('ok', 'Cliente creato correttamente.')
            : array('err', 'Errore: creazione cliente non riuscita (ragione sociale obbligatoria).');
        header('Location: app.php?r=clienti' . ($code ? '&id=' . $code : '&new=1')); exit;
    }
    if ($action === 'customer_update') {
        $code = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $ok = CtCustomer::update($code, $_POST);
        $_SESSION['ct_flash'] = $ok
            ? array('ok', 'Cliente aggiornato.')
            : array('err', 'Errore: aggiornamento non riuscito.');
        header('Location: app.php?r=clienti&id=' . $code . ($ok ? '' : '&edit=1')); exit;
    }
    if ($action === 'supplier_create') {
        $code = CtSupplier::create($_POST);
        $_SESSION['ct_flash'] = $code
            ? array('ok', 'Fornitore creato correttamente.')
            : array('err', 'Errore: creazione fornitore non riuscita (ragione sociale obbligatoria).');
        header('Location: app.php?r=fornitori' . ($code ? '&id=' . $code : '&new=1')); exit;
    }
    if ($action === 'supplier_update') {
        $code = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $ok = CtSupplier::update($code, $_POST);
        $_SESSION['ct_flash'] = $ok
            ? array('ok', 'Fornitore aggiornato.')
            : array('err', 'Errore: aggiornamento non riuscito.');
        header('Location: app.php?r=fornitori&id=' . $code . ($ok ? '' : '&edit=1')); exit;
    }
    if ($action === 'article_create') {
        $ok = CtArticle::create($_POST);
        $_SESSION['ct_flash'] = $ok
            ? array('ok', 'Articolo creato correttamente.')
            : array('err', 'Errore: creazione non riuscita (codice duplicato o dati mancanti).');
        header('Location: app.php?r=articoli' . ($ok ? '&id=' . rawurlencode((string) $_POST['codice']) : '&new=1')); exit;
    }
    if ($action === 'article_update') {
        $code = isset($_POST['id']) ? (string) $_POST['id'] : '';
        $ok = CtArticle::update($code, $_POST);
        $_SESSION['ct_flash'] = $ok
            ? array('ok', 'Articolo aggiornato.')
            : array('err', 'Errore: aggiornamento non riuscito.');
        header('Location: app.php?r=articoli&id=' . rawurlencode($code) . ($ok ? '' : '&edit=1')); exit;
    }
    if ($action === 'reputation_source_create') {
        $r = CtReputation::createSource($orgId, $_POST);
        $_SESSION['ct_flash'] = $r['ok'] ? array('ok', 'Fonte aggiunta.') : array('err', 'Errore: ' . ($r['error'] ?: 'operazione non riuscita') . '.');
        header('Location: app.php?r=reputation'); exit;
    }
    // ---- Super-admin (platform) actions ----
    if (strpos($action, 'admin_') === 0) {
        if (!$isSuper) { http_response_code(403); exit('forbidden'); }
        $tid = isset($_POST['org_id']) ? (int) $_POST['org_id'] : 0;
        if ($action === 'admin_sub') {
            $status = ($_POST['sub_status'] === 'active') ? 'active' : 'canceled';
            CtSubscription::upsert($tid, array('status' => $status));
            $_SESSION['ct_flash'] = array('ok', 'Abbonamento aggiornato: ' . $status . '.');
        } elseif ($action === 'admin_entitlement') {
            $code = isset($_POST['code']) ? strtoupper((string) $_POST['code']) : '';
            if (($_POST['op'] ?? '') === 'grant') { CtEntitlement::grant($tid, $code); } else { CtEntitlement::revoke($tid, $code); }
            $_SESSION['ct_flash'] = array('ok', 'Entitlement ' . $code . ' aggiornato.');
        } elseif ($action === 'admin_provision') {
            $provision = CtGazieCompany::provision($tid, $user);
            $_SESSION['ct_flash'] = $provision['ok']
                ? array('ok', 'Azienda contabile inizializzata.')
                : array('err', 'Inizializzazione contabile non riuscita: ' . $provision['error']);
        } elseif ($action === 'admin_org_create') {
            $name = trim((string) ($_POST['name'] ?? ''));
            if ($name !== '') {
                $cid = CtOrganization::nextCompanyId();
                $newId = CtOrganization::create($name, $cid, 'active');
                $provision = $newId ? CtGazieCompany::provision($newId, $user) : array('ok' => false, 'error' => 'creazione organizzazione non riuscita');
                if ($provision['ok']) {
                    CtSubscription::upsert($newId, array('status' => 'active'));
                    CtEntitlement::grant($newId, 'BASE');
                    $_SESSION['ct_flash'] = array('ok', 'Organizzazione e azienda contabile create: ' . $name . '.');
                } else {
                    $_SESSION['ct_flash'] = array('err', 'Organizzazione creata, ma inizializzazione contabile non riuscita: ' . $provision['error']);
                }
            } else {
                $_SESSION['ct_flash'] = array('err', 'Nome organizzazione mancante.');
            }
        }
        header('Location: app.php?r=admin' . ($tid ? '&manage=' . $tid : '')); exit;
    }
}

/* ---- Navigation model (only real, implemented modules) ---- */
$nav = array(
    array('group' => 'Panoramica', 'items' => array(
        array('r' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'grid'),
        array('r' => 'organizzazione', 'label' => 'Organizzazione', 'icon' => 'building'),
    )),
    array('group' => 'Terzo Settore', 'items' => array(
        array('r' => 'soci', 'label' => 'Soci', 'icon' => 'users'),
        array('r' => 'volontari', 'label' => 'Volontari', 'icon' => 'heart'),
        array('r' => 'governance', 'label' => 'Governance', 'icon' => 'landmark'),
        array('r' => 'progetti', 'label' => 'Progetti & Impatto', 'icon' => 'briefcase'),
        array('r' => 'compliance', 'label' => 'Adempimenti', 'icon' => 'shield'),
        array('r' => 'runts', 'label' => 'RUNTS', 'icon' => 'search'),
        array('r' => 'documenti', 'label' => 'Documenti & AI', 'icon' => 'file'),
    )),
    array('group' => 'Cultura & Patrimonio', 'items' => array(
        array('r' => 'museo', 'label' => 'Museo', 'icon' => 'building'),
        array('r' => 'biblioteca', 'label' => 'Biblioteca', 'icon' => 'book'),
        array('r' => 'archivi', 'label' => 'Archivi', 'icon' => 'inbox'),
        array('r' => 'reputation', 'label' => 'Reputazione & AI', 'icon' => 'grid'),
    )),
    array('group' => 'Contabilità & Fisco', 'items' => array(
        array('label' => 'Contabilità', 'icon' => 'landmark', 'children' => array(
            array('label' => 'Prima nota', 'r' => 'primanota'),
            array('label' => 'Piano dei conti', 'u' => 'contab/admin_piacon.php'),
            array('label' => 'Scadenzario', 'u' => 'contab/expiry.php'),
            array('label' => 'Libro giornale', 'u' => 'contab/stampa_libgio.php'),
            array('label' => 'Registri IVA', 'u' => 'contab/stampa_regiva.php'),
            array('label' => 'Situazione conti', 'u' => 'contab/stampa_piacon.php'),
        )),
        array('label' => 'Anagrafiche', 'icon' => 'inbox', 'children' => array(
            array('label' => 'Clienti', 'r' => 'clienti'),
            array('label' => 'Fornitori', 'r' => 'fornitori'),
            array('label' => 'Prodotti e servizi', 'r' => 'articoli'),
        )),
        array('label' => 'Fatturazione', 'icon' => 'book', 'children' => array(
            array('label' => 'Preventivi', 'u' => 'vendit/admin_broven.php?tipdoc=VPR'),
            array('label' => 'Ordini', 'u' => 'vendit/admin_broven.php?tipdoc=VOR'),
            array('label' => 'DDT', 'u' => 'vendit/admin_docven.php?tipdoc=DDT'),
            array('label' => 'Fatture', 'r' => 'fatture'),
            array('label' => 'Note di credito', 'u' => 'vendit/admin_docven.php?tipdoc=FNC'),
        )),
    )),
);
if ($isSuper) {
    array_unshift($nav, array('group' => 'Amministrazione', 'items' => array(
        array('r' => 'admin', 'label' => 'Console organizzazioni', 'icon' => 'shield'),
    )));
}
$titles = array(
    'dashboard' => array('Dashboard', 'Panoramica della tua organizzazione'),
    'organizzazione' => array('Organizzazione', 'Anagrafica e profilo dell\'ente'),
    'soci' => array('Soci', 'Libro soci e adesioni'),
    'volontari' => array('Volontari', 'Profili, assicurazioni, ore e rimborsi'),
    'governance' => array('Governance', 'Organi, mandati e cariche'),
    'progetti' => array('Progetti & Impatto', 'Progetti, obiettivi e valutazione'),
    'compliance' => array('Adempimenti', 'Scadenze normative e alert'),
    'runts' => array('RUNTS', 'Ricerca nel Registro Unico del Terzo Settore'),
    'documenti' => array('Documenti & AI', 'Estrazione locale e revisione documenti'),
    'museo' => array('Museo', 'Collezioni e catalogo'),
    'biblioteca' => array('Biblioteca', 'Catalogo bibliografico e copie'),
    'archivi' => array('Archivi', 'Gerarchia fondi / serie / unità'),
    'reputation' => array('Reputazione & AI', 'Fonti, analisi locale e campagne'),
    'contabilita' => array('Contabilità', 'Motore contabile e fiscale'),
    'anagrafiche' => array('Anagrafiche', 'Clienti, fornitori e contatti'),
    'fatturazione' => array('Fatturazione', 'Documenti commerciali e fatture'),
    'gestionale' => array('Contabilità & Fisco', 'Area amministrativa e contabile'),
    'gaz' => array('Contabilità & Fisco', 'Area amministrativa e contabile'),
    'clienti' => array('Clienti', 'Anagrafica clienti dell\'organizzazione'),
    'fornitori' => array('Fornitori', 'Anagrafica fornitori dell\'organizzazione'),
    'articoli' => array('Prodotti e servizi', 'Catalogo articoli dell\'organizzazione'),
    'fatture' => array('Fatture', 'Fatture di vendita'),
    'primanota' => array('Prima Nota', 'Movimenti contabili'),
    'admin' => array('Console organizzazioni', 'Amministrazione piattaforma — tutte le organizzazioni'),
);
$cur = isset($titles[$route]) ? $titles[$route] : $titles['dashboard'];
// The embedded engine route renders a full-bleed iframe: only the fiscal page content
// shows (its own chrome is hidden), so the user stays inside CulturaETS.
$isEmbed = ($route === 'gaz');
$initials = strtoupper(substr($user, 0, 2));

header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo h($cur[0]); ?> · CulturaETS</title>
<link rel="stylesheet" href="public/culturets-app.css">
<script>/* The CulturaETS shell is always the top window; if it ever loads inside a frame
   (e.g. an embedded GAzie page redirected back here), break out instead of nesting. */
if (window.top !== window.self) { try { window.top.location = window.self.location.href; } catch (e) {} }</script>
</head>
<body>
<input type="checkbox" id="navtoggle" hidden>
<div class="app">
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-logo">Cu</div>
      <div class="brand-name">Cultura<span>ETS</span></div>
    </div>
    <nav class="nav">
      <?php foreach ($nav as $grp): ?>
        <div class="nav-group"><?php echo h($grp['group']); ?></div>
        <?php foreach ($grp['items'] as $it): ?>
          <?php if (!empty($it['children'])):
              $curU = isset($_GET['u']) ? (string) $_GET['u'] : '';
              $open = false; $subs = '';
              foreach ($it['children'] as $c) {
                  if (isset($c['r'])) {
                      $ca = ($c['r'] === $route);
                      $href = 'app.php?r=' . rawurlencode($c['r']);
                  } else {
                      $ca = ($route === 'gaz' && $curU === $c['u']);
                      $href = 'app.php?r=gaz&u=' . rawurlencode($c['u']) . '&t=' . rawurlencode($c['label']);
                  }
                  if ($ca) { $open = true; }
                  $subs .= '<a class="nav-subitem' . ($ca ? ' active' : '') . '" href="' . h($href) . '">' . h($c['label']) . '</a>';
              } ?>
            <details class="nav-tree"<?php echo $open ? ' open' : ''; ?>>
              <summary class="nav-item nav-parent"><?php echo ic($it['icon']); ?><span><?php echo h($it['label']); ?></span><?php echo ic('chevron'); ?></summary>
              <div class="nav-sub"><?php echo $subs; ?></div>
            </details>
          <?php else:
              $active = ($it['r'] === $route) ? ' active' : ''; ?>
            <a class="nav-item<?php echo $active; ?>" href="app.php?r=<?php echo h($it['r']); ?>"><?php echo ic($it['icon']); ?><span><?php echo h($it['label']); ?></span></a>
          <?php endif; ?>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>
    <div class="sidebar-foot">CulturaETS · piattaforma gestionale</div>
  </aside>

  <div class="main">
    <div class="topbar">
      <label class="burger" for="navtoggle"><?php echo ic('menu'); ?></label>
      <div class="crumb"><?php echo h($cur[0]); ?><small><?php echo h($cur[1]); ?></small></div>
      <div class="spacer"></div>
      <div class="tenant-chip"><span class="dot"></span><?php echo h($tenant); ?></div>
      <div class="user-chip"><span class="avatar"><?php echo h($initials); ?></span><?php echo h($user); ?></div>
      <a class="user-chip" href="../root/logout.php" title="Esci" style="color:var(--muted)"><?php echo ic('logout'); ?></a>
    </div>

    <div class="content<?php echo $isEmbed ? ' content-embed' : ''; ?>">
      <?php if ($flash): ?>
        <div class="alert alert-<?php echo $flash[0] === 'ok' ? 'ok' : 'danger'; ?>"><?php echo h($flash[1]); ?></div>
      <?php endif; ?>
      <?php if (!empty($impersonating) && $route !== 'admin'): ?>
        <div class="alert" style="background:#1e1b4b;color:#fff;border:1px solid #312e81;justify-content:space-between">
          <span><?php echo ic('shield'); ?> &nbsp;Modalità amministratore — stai gestendo <strong><?php echo h($tenant); ?></strong></span>
          <a class="btn btn-sm" style="background:#fff;color:#1e1b4b" href="app.php?exit_admin=1&amp;_context_token=<?php echo h(CtAppRequest::token(0)); ?>"><?php echo ic('logout'); ?> Esci dalla gestione</a>
        </div>
      <?php endif; ?>
      <?php
      $vf = __DIR__ . '/views/page_' . (preg_match('/^[a-z]+$/', $route) ? $route : 'dashboard') . '.php';
      if (!is_file($vf)) { $vf = __DIR__ . '/views/page_dashboard.php'; }
      require $vf;
      ?>
    </div>
  </div>
</div>
</body>
</html>
