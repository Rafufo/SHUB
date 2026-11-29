<?php
/*
 * CulturaETS module — table-name registry (GAzie module convention).
 * datlib.inc.php auto-includes this file (modules/<module>/lib.data.php) when a page
 * of this module bootstraps, letting the module register its own $gTables entries.
 *
 * CulturaETS SaaS/platform tables are cross-organization and are NOT company-id prefixed
 * like the GAzie "gaz_NNN..." tables. They use a flat "ct_" prefix. No business tables
 * exist yet (P003 is a skeleton). Later tasks add entries here, e.g.:
 *   $gTables['ct_organizations']      = 'ct_organizations';
 *   $gTables['ct_organization_users'] = 'ct_organization_users';
 */
if (!isset($gTables) || !is_array($gTables)) {
    $gTables = array();
}
// (no CulturaETS tables registered yet)
