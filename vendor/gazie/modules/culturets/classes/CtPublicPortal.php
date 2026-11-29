<?php
/*
 * CulturaETS — configurable public portal shell (API_PUBLIC_PORTAL.md, UX_FLOW.md).
 * The organization curates a public profile (approved fields only) and enables portal sections
 * (profile / projects / events / patrimony). The assembled portal draws exclusively from PUBLIC
 * projections (CtProjectEventApi, CtMuseumArchiveApi) — no private data is ever included.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtProjectEventApi.php');
require_once(__DIR__ . '/CtMuseumArchiveApi.php');

class CtPublicPortal
{
    const SECTIONS = array('PROFILE', 'PROJECTS', 'EVENTS', 'PATRIMONY');
    /** Approved public profile fields (whitelist — anything else is dropped). */
    const PROFILE_FIELDS = array('name', 'description', 'website', 'public_email', 'city');

    /**
     * Configure the portal: enabled sections + approved public profile fields.
     *
     * @param  int   $orgId
     * @param  array $config  sections (list), profile (assoc; only approved keys kept)
     * @return array{ok:bool,error:?string}
     */
    public static function configure($orgId, array $config)
    {
        $orgId = (int) $orgId;
        $sections = array();
        if (isset($config['sections']) && is_array($config['sections'])) {
            foreach ($config['sections'] as $s) {
                $s = strtoupper((string) $s);
                if (in_array($s, self::SECTIONS, true) && !in_array($s, $sections, true)) {
                    $sections[] = $s;
                }
            }
        }
        // Profile: keep ONLY approved public fields (defense against leaking private data).
        $profile = array();
        if (isset($config['profile']) && is_array($config['profile'])) {
            foreach (self::PROFILE_FIELDS as $f) {
                if (isset($config['profile'][$f]) && $config['profile'][$f] !== '') {
                    $profile[$f] = (string) $config['profile'][$f];
                }
            }
        }
        $db = CtDb::conn();
        $sJson = json_encode($sections);
        $pJson = json_encode($profile);
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_portal_config` (`org_id`,`sections`,`profile`,`created_at`) VALUES (?,?,?,NOW()) ON DUPLICATE KEY UPDATE sections=VALUES(sections), profile=VALUES(profile)");
        mysqli_stmt_bind_param($stmt, 'iss', $orgId, $sJson, $pJson);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * The stored config, or defaults (no sections enabled).
     *
     * @return array{sections:array,profile:array}
     */
    public static function config($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT sections, profile FROM ct_portal_config WHERE org_id=$orgId LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return array('sections' => array(), 'profile' => array());
        }
        $sections = $row['sections'] ? json_decode($row['sections'], true) : array();
        $profile = $row['profile'] ? json_decode($row['profile'], true) : array();
        return array('sections' => is_array($sections) ? $sections : array(), 'profile' => is_array($profile) ? $profile : array());
    }

    /**
     * Assemble the public portal for an organization — only enabled sections, only public data.
     *
     * @param  int   $orgId
     * @param  array $params  optional per-section params (e.g. per_page)
     * @return array{sections:array<int,string>,profile:?array,projects:?array,events:?array,patrimony:?array}
     */
    public static function portal($orgId, array $params = array())
    {
        $orgId = (int) $orgId;
        $cfg = self::config($orgId);
        $out = array('sections' => $cfg['sections']);

        if (in_array('PROFILE', $cfg['sections'], true)) {
            $out['profile'] = $cfg['profile']; // approved fields only
        }
        if (in_array('PROJECTS', $cfg['sections'], true)) {
            $out['projects'] = CtProjectEventApi::publicProjects($orgId, $params);
        }
        if (in_array('EVENTS', $cfg['sections'], true)) {
            $out['events'] = CtProjectEventApi::publicEvents($orgId, $params);
        }
        if (in_array('PATRIMONY', $cfg['sections'], true)) {
            $out['patrimony'] = array(
                'museum_records' => CtMuseumArchiveApi::museumPublicRecords($orgId, $params),
                'museum_assets' => CtMuseumArchiveApi::museumPublicAssets($orgId, $params),
                'archive' => CtMuseumArchiveApi::archivePublicNodes($orgId, $params),
            );
        }
        return $out;
    }
}
