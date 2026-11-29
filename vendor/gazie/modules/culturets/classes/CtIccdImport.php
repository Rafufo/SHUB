<?php
/*
 * CulturaETS — ICCD schema import foundation (MUSEUM_SPEC.md, REFERENCE_SOURCES.md).
 * Imports a CURATED official ICCD schema definition file (JSON) into the cataloguing schema engine.
 * The importer NEVER invents fields — it registers exactly the sections/fields present in the file —
 * records the source and version, and is idempotent (re-importing the same code+version is a safe
 * no-op). No network access: the definition must be a curated local file.
 */
require_once(__DIR__ . '/CtCatalogSchema.php');

class CtIccdImport
{
    /**
     * Import a curated schema definition file (JSON).
     *
     * @param  string $path
     * @return array{ok:bool,error:?string,imported:bool,already:bool,code:?string,version:?int}
     */
    public static function importFile($path)
    {
        if (!is_file($path)) {
            return self::err('file_not_found');
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return self::err('read_failed');
        }
        $def = json_decode($raw, true);
        if (!is_array($def)) {
            return self::err('bad_json');
        }
        return self::importDefinition($def);
    }

    /**
     * Import a parsed curated definition array.
     *
     * @param  array $def  code, version, title, source, source_url, sections
     * @return array{ok:bool,error:?string,imported:bool,already:bool,code:?string,version:?int}
     */
    public static function importDefinition(array $def)
    {
        $code = isset($def['code']) ? trim((string) $def['code']) : '';
        $version = isset($def['version']) ? (int) $def['version'] : 0;
        if ($code === '' || $version < 1) {
            return self::err('missing_code_or_version');
        }
        if (empty($def['sections']) || !is_array($def['sections'])) {
            return self::err('missing_sections');
        }
        // Idempotent: if this exact code+version already exists, do nothing (safe re-import).
        if (CtCatalogSchema::schema($code, $version) !== null) {
            return array('ok' => true, 'error' => null, 'imported' => false, 'already' => true, 'code' => $code, 'version' => $version);
        }
        // Register EXACTLY what the file declares (no invented fields).
        $payload = array(
            'code' => $code,
            'version' => $version,
            'title' => isset($def['title']) ? $def['title'] : null,
            'source' => isset($def['source']) ? $def['source'] : 'ICCD',
            'source_url' => isset($def['source_url']) ? $def['source_url'] : null,
            'sections' => $def['sections'],
        );
        $r = CtCatalogSchema::registerSchema($payload);
        if (!$r['ok']) {
            return array('ok' => false, 'error' => $r['error'], 'imported' => false, 'already' => false, 'code' => $code, 'version' => $version);
        }
        return array('ok' => true, 'error' => null, 'imported' => true, 'already' => false, 'code' => $code, 'version' => $version);
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'imported' => false, 'already' => false, 'code' => null, 'version' => null);
    }
}
