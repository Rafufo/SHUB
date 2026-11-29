<?php
/** Request checks for the native CulturaETS application. */
require_once __DIR__ . '/CtModuleGuard.php';

class CtAppRequest
{
    public static function token($orgId)
    {
        if (empty($_SESSION['ct_form_secret'])) {
            $_SESSION['ct_form_secret'] = bin2hex(random_bytes(32));
        }
        return hash_hmac('sha256', (string) (int) $orgId, $_SESSION['ct_form_secret']);
    }

    public static function validToken($token, $orgId)
    {
        return is_string($token) && !empty($_SESSION['ct_form_secret'])
            && hash_equals(self::token($orgId), $token);
    }

    public static function actionAccess($action)
    {
        $map = array(
            'project_create' => array('projects', 'projects.manage'),
            'project_update' => array('projects', 'projects.manage'),
            'project_delete' => array('projects', 'projects.manage'),
            'socio_create' => array('soci', 'members.manage'),
            'gov_body_create' => array('governance', 'governance.manage'),
            'gov_appoint' => array('governance', 'governance.manage'),
            'volunteer_create' => array('volontari', 'volunteers.manage'),
            'museum_collection_create' => array('collection', 'museum.catalog'),
            'museum_record_create' => array('collection', 'museum.catalog'),
            'library_record_create' => array('bibliographic', 'library.manage'),
            'archive_node_create' => array(null, 'archive.manage'),
            'customer_create' => array('anagrafiche', 'accounting.manage'),
            'customer_update' => array('anagrafiche', 'accounting.manage'),
            'supplier_create' => array('anagrafiche', 'accounting.manage'),
            'supplier_update' => array('anagrafiche', 'accounting.manage'),
            'article_create' => array('products', 'accounting.manage'),
            'article_update' => array('products', 'accounting.manage'),
            'reputation_source_create' => array('sources', 'reputation.manage'),
        );
        return is_string($action) && isset($map[$action]) ? $map[$action] : null;
    }

    public static function canAct($action, $orgId, $user, $isSuper)
    {
        if (in_array($action, array('admin_sub', 'admin_entitlement', 'admin_org_create', 'admin_provision'), true)) {
            return $isSuper;
        }
        $access = self::actionAccess($action);
        return $access !== null && $orgId > 0
            && ($isSuper || ($access[0] === null
                ? CtPermission::can($orgId, $user, $access[1])
                : CtModuleGuard::canAccess($orgId, $user, $access[0], $access[1])));
    }

    public static function usesEngine($route, $action = '')
    {
        return in_array($route, array('gaz', 'gestionale', 'contabilita', 'anagrafiche',
            'fatturazione', 'clienti', 'fornitori', 'articoli', 'fatture', 'primanota'), true)
            || in_array($action, array('customer_create', 'customer_update', 'supplier_create',
                'supplier_update', 'article_create', 'article_update'), true);
    }

    public static function engineMatches($org, $companyId, array $tables)
    {
        if (!is_array($org) || empty($org['gazie_company_id']) || (int) $companyId <= 0
            || (int) $org['gazie_company_id'] !== (int) $companyId) {
            return false;
        }
        foreach (array('clfoco', 'artico', 'tesdoc', 'tesmov') as $name) {
            if (!isset($tables[$name]) || !preg_match('/_(\d+)' . $name . '$/', $tables[$name], $m)
                || (int) $m[1] !== (int) $companyId) {
                return false;
            }
        }
        return true;
    }
}
