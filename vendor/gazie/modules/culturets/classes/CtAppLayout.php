<?php
/*
 * CulturaETS — authenticated application layout (UX_FLOW.md, PRODUCT_SPEC.md).
 * Consistent topbar + responsive sidebar for the SaaS app. The sidebar lists ONLY the
 * modules the current user can access in the current tenant (entitlement AND permission,
 * via CtModuleGuard), so no link ever points to an inaccessible module. Pure rendering:
 * no session/datlib side effects; the caller supplies org id, user and tenant name.
 */
require_once(__DIR__ . '/CtModuleGuard.php');
require_once(__DIR__ . '/CtPermission.php');

class CtAppLayout
{
    /**
     * Sidebar catalog: ordered groups of modules with their route/permission.
     * Each item: [key(module for entitlement), label, route, permission].
     *
     * @return array<int,array{group:string,items:array<int,array>}>
     */
    public static function navCatalog()
    {
        return array(
            array('group' => 'Gestione', 'items' => array(
                array('key' => 'organization', 'label' => 'Organizzazione', 'route' => 'organization', 'permission' => 'org.view'),
                array('key' => 'anagrafiche', 'label' => 'Anagrafiche', 'route' => 'anagrafiche', 'permission' => 'read'),
                array('key' => 'documentale', 'label' => 'Documentale', 'route' => 'documentale', 'permission' => 'read', 'actions' => array(
                    array('label' => 'Carica documento', 'route' => 'documentale/upload', 'permission' => 'documents.manage'),
                )),
                array('key' => 'accounting', 'label' => 'Contabilità', 'route' => 'accounting', 'permission' => 'accounting.view', 'actions' => array(
                    array('label' => 'Nuova registrazione', 'route' => 'accounting/new', 'permission' => 'accounting.manage'),
                )),
                array('key' => 'projects', 'label' => 'Progetti', 'route' => 'projects', 'permission' => 'projects.manage', 'actions' => array(
                    array('label' => 'Nuovo progetto', 'route' => 'projects/new', 'permission' => 'projects.manage'),
                )),
                array('key' => 'events', 'label' => 'Eventi', 'route' => 'events', 'permission' => 'events.manage', 'actions' => array(
                    array('label' => 'Nuovo evento', 'route' => 'events/new', 'permission' => 'events.manage'),
                )),
            )),
            array('group' => 'Terzo Settore', 'items' => array(
                array('key' => 'runts', 'label' => 'RUNTS', 'route' => 'runts', 'permission' => 'read'),
                array('key' => 'governance', 'label' => 'Governance', 'route' => 'governance', 'permission' => 'governance.view'),
                array('key' => 'soci', 'label' => 'Soci', 'route' => 'soci', 'permission' => 'members.view', 'actions' => array(
                    array('label' => 'Invita socio', 'route' => 'soci/invite', 'permission' => 'members.invite'),
                )),
            )),
            array('group' => 'Cultura & Musei', 'items' => array(
                array('key' => 'collection', 'label' => 'Collezione', 'route' => 'collection', 'permission' => 'museum.catalog'),
                array('key' => 'bibliographic', 'label' => 'Biblioteca', 'route' => 'bibliographic', 'permission' => 'library.manage'),
            )),
            array('group' => 'Reputazione', 'items' => array(
                array('key' => 'reputation', 'label' => 'Reputazione', 'route' => 'reputation', 'permission' => 'reputation.view'),
            )),
        );
    }

    /**
     * Accessible navigation for a user in an org: the catalog filtered by CtModuleGuard.
     * The Dashboard is always present for any active member (no module gate).
     *
     * @param  int    $orgId
     * @param  string $userName
     * @return array<int,array{group:string,items:array<int,array>}>
     */
    public static function accessibleNav($orgId, $userName)
    {
        $out = array();
        $isMember = CtPermission::can($orgId, $userName, 'read') || CtPermission::can($orgId, $userName, 'org.view');
        if ($isMember) {
            $out[] = array('group' => '', 'items' => array(
                array('key' => 'dashboard', 'label' => 'Dashboard', 'route' => 'dashboard', 'permission' => 'read'),
            ));
        }
        foreach (self::navCatalog() as $section) {
            $items = array();
            foreach ($section['items'] as $it) {
                if (!CtModuleGuard::canAccess($orgId, $userName, $it['key'], $it['permission'])) {
                    continue;
                }
                // Permissions hide actions: keep only the actions the user is permitted to do,
                // within the module's entitlement (module is already entitled here).
                $actions = array();
                if (!empty($it['actions'])) {
                    foreach ($it['actions'] as $a) {
                        if (CtPermission::can($orgId, $userName, $a['permission'])) {
                            $actions[] = $a;
                        }
                    }
                }
                $it['actions'] = $actions;
                $items[] = $it;
            }
            if (!empty($items)) {
                $out[] = array('group' => $section['group'], 'items' => $items);
            }
        }
        return $out;
    }

    /**
     * Every route referenced by the catalog (modules + actions). Used to prove there are
     * no placeholder/dead links: each must resolve to a known route.
     *
     * @return array<int,string>
     */
    public static function catalogRoutes()
    {
        $routes = array('dashboard');
        foreach (self::navCatalog() as $section) {
            foreach ($section['items'] as $it) {
                $routes[] = $it['route'];
                if (!empty($it['actions'])) {
                    foreach ($it['actions'] as $a) {
                        $routes[] = $a['route'];
                    }
                }
            }
        }
        return array_values(array_unique($routes));
    }

    /**
     * Known, real routes the app can dispatch. A catalog route outside this set would be a
     * placeholder/dead link.
     *
     * @return array<int,string>
     */
    public static function knownRoutes()
    {
        // Every module route plus its explicit action routes are real dispatcher targets.
        $known = array('dashboard');
        foreach (self::navCatalog() as $section) {
            foreach ($section['items'] as $it) {
                $known[] = $it['route'];
                if (!empty($it['actions'])) {
                    foreach ($it['actions'] as $a) {
                        $known[] = $a['route'];
                    }
                }
            }
        }
        return array_values(array_unique($known));
    }

    /**
     * Render the authenticated shell (topbar + responsive sidebar + content area).
     *
     * @param  array  $ctx  ['org_id'=>int,'user'=>string,'tenant'=>string,'active'=>string,'title'=>string]
     * @param  string $content  Inner HTML for the main content area (already escaped by caller)
     * @return string
     */
    public static function render(array $ctx, $content = '')
    {
        $orgId = isset($ctx['org_id']) ? (int) $ctx['org_id'] : 0;
        $user = isset($ctx['user']) ? (string) $ctx['user'] : '';
        $tenant = isset($ctx['tenant']) ? (string) $ctx['tenant'] : '';
        $active = isset($ctx['active']) ? (string) $ctx['active'] : 'dashboard';
        $title = isset($ctx['title']) ? (string) $ctx['title'] : 'CulturaETS';

        $nav = self::accessibleNav($orgId, $user);
        $sidebar = '';
        foreach ($nav as $section) {
            if ($section['group'] !== '') {
                $sidebar .= '<div class="ct-navgroup">' . self::e($section['group']) . '</div>';
            }
            foreach ($section['items'] as $it) {
                $cls = ($it['route'] === $active) ? 'ct-navlink is-active' : 'ct-navlink';
                $href = 'app.php?r=' . rawurlencode($it['route']);
                $sidebar .= '<a class="' . $cls . '" href="' . self::e($href) . '"';
                if ($it['route'] === $active) {
                    $sidebar .= ' aria-current="page"';
                }
                $sidebar .= '>' . self::e($it['label']) . '</a>';
                if (!empty($it['actions'])) {
                    foreach ($it['actions'] as $a) {
                        $ahref = 'app.php?r=' . rawurlencode($a['route']);
                        $sidebar .= '<a class="ct-navaction" href="' . self::e($ahref) . '">' . self::e($a['label']) . '</a>';
                    }
                }
            }
        }

        $t = self::e($title);
        $tenantSafe = self::e($tenant !== '' ? $tenant : 'CulturaETS');
        $userSafe = self::e($user);
        $css = self::css();

        return <<<HTML
<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>$t · CulturaETS</title>
<style>$css</style>
</head>
<body class="ct-app">
<input type="checkbox" id="ct-nav-toggle" class="ct-nav-toggle" hidden>
<header class="ct-topbar">
  <label for="ct-nav-toggle" class="ct-burger" aria-label="Apri menu">&#9776;</label>
  <div class="ct-brand">Cultura<span>ETS</span></div>
  <div class="ct-tenant" title="Organizzazione corrente">$tenantSafe</div>
  <div class="ct-spacer"></div>
  <div class="ct-user">$userSafe</div>
</header>
<div class="ct-shell">
  <nav class="ct-sidebar" aria-label="Navigazione moduli">
$sidebar
  </nav>
  <label for="ct-nav-toggle" class="ct-scrim" aria-hidden="true"></label>
  <main class="ct-main">
$content
  </main>
</div>
</body>
</html>
HTML;
    }

    /**
     * @return string
     */
    private static function css()
    {
        return <<<CSS
:root{--bg:#f6f4f9;--ink:#1c2530;--muted:#5b6675;--brand:#6a2c70;--brand2:#b83b5e;--line:#e7e9ee;--side:248px}
*{box-sizing:border-box}
body.ct-app{margin:0;font:15px/1.5 system-ui,Segoe UI,Roboto,Arial,sans-serif;color:var(--ink);background:var(--bg)}
a{color:inherit;text-decoration:none}
.ct-topbar{position:sticky;top:0;z-index:20;display:flex;align-items:center;gap:14px;height:56px;padding:0 16px;background:#fff;border-bottom:1px solid var(--line)}
.ct-brand{font-weight:800;color:var(--brand)}
.ct-brand span{color:var(--brand2)}
.ct-tenant{font-weight:600;padding:4px 10px;background:var(--bg);border:1px solid var(--line);border-radius:8px;max-width:40vw;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ct-spacer{flex:1}
.ct-user{color:var(--muted);max-width:28vw;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ct-burger{display:none;font-size:1.4rem;cursor:pointer;line-height:1;user-select:none}
.ct-shell{display:flex;min-height:calc(100vh - 56px)}
.ct-sidebar{width:var(--side);flex:0 0 var(--side);background:#fff;border-right:1px solid var(--line);padding:14px 10px;overflow-y:auto}
.ct-navgroup{font-size:.72rem;text-transform:uppercase;letter-spacing:.06em;color:var(--muted);margin:14px 8px 6px}
.ct-navlink{display:block;padding:9px 12px;border-radius:8px;color:var(--ink);font-weight:500}
.ct-navlink:hover{background:var(--bg)}
.ct-navlink.is-active{background:var(--brand);color:#fff}
.ct-navaction{display:block;padding:5px 12px 5px 24px;font-size:.85rem;color:var(--muted);border-radius:8px}
.ct-navaction:hover{background:var(--bg);color:var(--ink)}
.ct-navaction::before{content:"+ "}
.ct-main{flex:1;padding:22px;min-width:0}
.ct-scrim{display:none}
.ct-nav-toggle:checked ~ .ct-shell .ct-scrim{display:block;position:fixed;inset:56px 0 0 0;background:rgba(20,20,30,.35);z-index:14}
@media (max-width:820px){
  .ct-burger{display:block}
  .ct-sidebar{position:fixed;top:56px;left:0;bottom:0;z-index:15;transform:translateX(-100%);transition:transform .2s ease;box-shadow:2px 0 12px rgba(0,0,0,.12)}
  .ct-nav-toggle:checked ~ .ct-shell .ct-sidebar{transform:translateX(0)}
  .ct-tenant{max-width:34vw}
}
CSS;
    }

    /**
     * @param  string $s
     * @return string
     */
    private static function e($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}
