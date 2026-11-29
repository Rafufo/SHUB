<?php
/*
 * CulturaETS — dashboard UI (PRODUCT_SPEC.md, UX_FLOW.md).
 * Renders the required base widgets from the real tenant-scoped counters (CtDashboard) and a
 * permission-aware quick-actions bar (derived from CtAppLayout's access-checked catalog).
 * Values always come from real data; empty organizations show zeros, never fake figures.
 * Rendered inside the authenticated shell (topbar + responsive sidebar), responsive grid.
 */
require_once(__DIR__ . '/CtDashboard.php');
require_once(__DIR__ . '/CtAppLayout.php');

class CtDashboardView
{
    /** Required base widgets (always rendered, even at zero). */
    private static function baseWidgets(array $c)
    {
        return array(
            array('label' => 'Membri attivi', 'value' => (int) $c['members_active'], 'route' => 'soci'),
            array('label' => 'Inviti in sospeso', 'value' => (int) $c['invites_pending'], 'route' => 'soci'),
            array('label' => 'Documenti', 'value' => (int) $c['documents'], 'route' => 'documentale'),
            array('label' => 'In elaborazione', 'value' => (int) $c['documents_processing'], 'route' => 'documentale'),
            array('label' => 'Eventi timeline', 'value' => (int) $c['timeline_events'], 'route' => 'organization'),
            array('label' => 'Abbonamento', 'value' => self::subLabel($c['subscription_status']), 'route' => 'billing'),
        );
    }

    /**
     * Permission-aware quick actions (only what this user may do in this tenant).
     *
     * @param  int    $orgId
     * @param  string $userName
     * @return array<int,array{label:string,route:string}>
     */
    public static function quickActions($orgId, $userName)
    {
        $actions = array();
        foreach (CtAppLayout::accessibleNav($orgId, $userName) as $section) {
            foreach ($section['items'] as $it) {
                if (!empty($it['actions'])) {
                    foreach ($it['actions'] as $a) {
                        $actions[] = array('label' => $a['label'], 'route' => $a['route']);
                    }
                }
            }
        }
        return $actions;
    }

    /**
     * Full dashboard page (shell + widgets + quick actions).
     *
     * @param  int    $orgId
     * @param  string $userName
     * @param  string $tenant
     * @return string
     */
    public static function render($orgId, $userName, $tenant)
    {
        $c = CtDashboard::counters($orgId);
        $widgets = self::baseWidgets($c);

        $cards = '';
        foreach ($widgets as $w) {
            $href = 'app.php?r=' . rawurlencode($w['route']);
            $cards .= '<a class="ct-widget" href="' . self::e($href) . '">'
                . '<div class="ct-widget-val">' . self::e((string) $w['value']) . '</div>'
                . '<div class="ct-widget-lbl">' . self::e($w['label']) . '</div>'
                . '</a>';
        }

        $qa = self::quickActions($orgId, $userName);
        $quick = '';
        if (!empty($qa)) {
            $quick .= '<div class="ct-quick"><div class="ct-quick-title">Azioni rapide</div><div class="ct-quick-row">';
            foreach ($qa as $a) {
                $href = 'app.php?r=' . rawurlencode($a['route']);
                $quick .= '<a class="ct-quick-btn" href="' . self::e($href) . '">' . self::e($a['label']) . '</a>';
            }
            $quick .= '</div></div>';
        }

        $content = '<style>' . self::css() . '</style>'
            . '<h1 class="ct-h1">Dashboard</h1>'
            . $quick
            . '<div class="ct-widgets">' . $cards . '</div>';

        return CtAppLayout::render(array(
            'org_id' => $orgId,
            'user' => $userName,
            'tenant' => $tenant,
            'active' => 'dashboard',
            'title' => 'Dashboard',
        ), $content);
    }

    /**
     * @param  string $status
     * @return string
     */
    private static function subLabel($status)
    {
        $map = array('active' => 'Attivo', 'past_due' => 'Scaduto', 'canceled' => 'Annullato', 'incomplete' => 'Incompleto', 'none' => '—');
        return isset($map[$status]) ? $map[$status] : $status;
    }

    /**
     * @return string
     */
    private static function css()
    {
        return '.ct-h1{margin:0 0 16px;font-size:1.5rem}'
            . '.ct-widgets{display:grid;gap:16px;grid-template-columns:repeat(auto-fill,minmax(180px,1fr))}'
            . '.ct-widget{display:block;padding:18px;background:#fff;border:1px solid var(--line);border-radius:12px;color:inherit}'
            . '.ct-widget:hover{border-color:var(--brand)}'
            . '.ct-widget-val{font-size:1.9rem;font-weight:800;color:var(--brand)}'
            . '.ct-widget-lbl{color:var(--muted);margin-top:4px}'
            . '.ct-quick{margin:0 0 22px}'
            . '.ct-quick-title{font-size:.78rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);margin-bottom:8px}'
            . '.ct-quick-row{display:flex;flex-wrap:wrap;gap:10px}'
            . '.ct-quick-btn{padding:9px 14px;background:var(--brand);color:#fff;border-radius:8px;font-weight:600;font-size:.9rem}'
            . '.ct-quick-btn:hover{background:#57224f}'
            . '@media (max-width:560px){.ct-widgets{grid-template-columns:repeat(2,1fr)}}';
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
