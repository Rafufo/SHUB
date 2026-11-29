<?php
/*
 * CulturaETS — cataloguing schema/field engine (MUSEUM_SPEC.md).
 * Schemas are data-driven and versioned: sections -> fields with type, required, repeatable and
 * vocabulary references. There is NO hardcoded one-schema table; field values are stored generically
 * (ct_catalog_field_values) and validated against the selected schema version. Schemas are global.
 */
require_once(__DIR__ . '/CtDb.php');

class CtCatalogSchema
{
    const FIELD_TYPES = array('TEXT', 'NUMBER', 'DATE', 'BOOL', 'VOCAB');

    /**
     * Register a schema version. Definition: [ 'sections' => [ {code,label,fields:[{code,label,type,required,repeatable,vocab_ref}]} ] ]
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function registerSchema(array $data)
    {
        $code = isset($data['code']) ? trim((string) $data['code']) : '';
        if ($code === '') {
            return self::err('missing_code');
        }
        $version = isset($data['version']) ? (int) $data['version'] : 1;
        if ($version < 1) {
            return self::err('invalid_version');
        }
        if (empty($data['sections']) || !is_array($data['sections'])) {
            return self::err('missing_sections');
        }
        $seenFields = array();
        foreach ($data['sections'] as $section) {
            if (!is_array($section) || empty($section['code']) || empty($section['fields']) || !is_array($section['fields'])) {
                return self::err('invalid_section');
            }
            foreach ($section['fields'] as $f) {
                if (!is_array($f) || empty($f['code']) || empty($f['type'])) {
                    return self::err('invalid_field');
                }
                if (!in_array(strtoupper((string) $f['type']), self::FIELD_TYPES, true)) {
                    return self::err('invalid_field_type');
                }
                $fc = (string) $f['code'];
                if (isset($seenFields[$fc])) {
                    return self::err('duplicate_field_code');
                }
                $seenFields[$fc] = true;
            }
        }
        $definition = json_encode(array('sections' => array_values($data['sections'])));
        $title = isset($data['title']) && $data['title'] !== '' ? (string) $data['title'] : null;
        $source = isset($data['source']) && $data['source'] !== '' ? (string) $data['source'] : null;
        $sourceUrl = isset($data['source_url']) && $data['source_url'] !== '' ? (string) $data['source_url'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_catalog_schemas` (`code`,`version`,`title`,`source`,`source_url`,`definition`,`active`,`created_at`) VALUES (?,?,?,?,?,?,1,NOW())");
        mysqli_stmt_bind_param($stmt, 'sissss', $code, $version, $title, $source, $sourceUrl, $definition);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * @return array|null  decoded schema (with 'sections')
     */
    public static function schema($code, $version)
    {
        $db = CtDb::conn();
        $code = mysqli_real_escape_string($db, (string) $code);
        $version = (int) $version;
        $res = mysqli_query($db, "SELECT id, code, version, title, source, source_url, definition FROM ct_catalog_schemas WHERE code='$code' AND version=$version AND active=1 LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return null;
        }
        $def = json_decode($row['definition'], true);
        $row['sections'] = isset($def['sections']) ? $def['sections'] : array();
        return $row;
    }

    /**
     * @return array|null
     */
    public static function latestSchema($code)
    {
        $db = CtDb::conn();
        $code = mysqli_real_escape_string($db, (string) $code);
        $res = mysqli_query($db, "SELECT version FROM ct_catalog_schemas WHERE code='$code' AND active=1 ORDER BY version DESC LIMIT 1");
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? self::schema($code, (int) $row[0]) : null;
    }

    /**
     * Flatten field definitions of a schema: field_code => def.
     *
     * @param  array $schema
     * @return array<string,array>
     */
    public static function fieldDefs(array $schema)
    {
        $out = array();
        foreach ($schema['sections'] as $section) {
            foreach ($section['fields'] as $f) {
                $out[(string) $f['code']] = array(
                    'type' => strtoupper((string) $f['type']),
                    'required' => !empty($f['required']),
                    'repeatable' => !empty($f['repeatable']),
                    'vocab_ref' => isset($f['vocab_ref']) && $f['vocab_ref'] !== '' ? (string) $f['vocab_ref'] : null,
                );
            }
        }
        return $out;
    }

    /**
     * Validate a set of field values against a schema version.
     * $values: field_code => scalar | array (for repeatable). $vocab: vocab_ref => [allowed values].
     *
     * @return array{ok:bool,errors:array<int,array>}
     */
    public static function validateValues($schemaCode, $version, array $values, array $vocab = array())
    {
        $schema = self::schema($schemaCode, $version);
        if (!$schema) {
            return array('ok' => false, 'errors' => array(array('field' => null, 'error' => 'schema_not_found')));
        }
        $defs = self::fieldDefs($schema);
        $errors = array();

        // Unknown fields rejected.
        foreach ($values as $code => $v) {
            if (!isset($defs[$code])) {
                $errors[] = array('field' => $code, 'error' => 'unknown_field');
            }
        }
        foreach ($defs as $code => $def) {
            $present = array_key_exists($code, $values);
            $raw = $present ? $values[$code] : null;
            $isEmpty = !$present || $raw === null || $raw === '' || (is_array($raw) && count($raw) === 0);
            if ($def['required'] && $isEmpty) {
                $errors[] = array('field' => $code, 'error' => 'required');
                continue;
            }
            if ($isEmpty) {
                continue;
            }
            $list = is_array($raw) ? array_values($raw) : array($raw);
            if (is_array($raw) && !$def['repeatable']) {
                $errors[] = array('field' => $code, 'error' => 'not_repeatable');
                continue;
            }
            foreach ($list as $val) {
                if (!self::typeOk($def['type'], $val)) {
                    $errors[] = array('field' => $code, 'error' => 'invalid_type');
                    break;
                }
                if ($def['type'] === 'VOCAB' && $def['vocab_ref'] !== null && isset($vocab[$def['vocab_ref']])) {
                    if (!in_array((string) $val, array_map('strval', $vocab[$def['vocab_ref']]), true)) {
                        $errors[] = array('field' => $code, 'error' => 'not_in_vocab');
                        break;
                    }
                }
            }
        }
        return array('ok' => empty($errors), 'errors' => $errors);
    }

    /**
     * Store field values for a record generically (EAV) after validation.
     *
     * @return array{ok:bool,error:?string,errors:array}
     */
    public static function setValues($orgId, $recordId, $schemaCode, $version, array $values, array $vocab = array())
    {
        $v = self::validateValues($schemaCode, $version, $values, $vocab);
        if (!$v['ok']) {
            return array('ok' => false, 'error' => 'validation_failed', 'errors' => $v['errors']);
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        mysqli_query($db, "DELETE FROM ct_catalog_field_values WHERE org_id=$orgId AND record_id=$recordId");
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_catalog_field_values` (`org_id`,`record_id`,`field_code`,`ordinal`,`value`,`created_at`) VALUES (?,?,?,?,?,NOW())");
        foreach ($values as $code => $raw) {
            $list = is_array($raw) ? array_values($raw) : array($raw);
            foreach ($list as $ordinal => $val) {
                if ($val === null || $val === '') {
                    continue;
                }
                $sval = is_bool($val) ? ($val ? '1' : '0') : (string) $val;
                $code = (string) $code;
                $ord = (int) $ordinal;
                mysqli_stmt_bind_param($stmt, 'iisis', $orgId, $recordId, $code, $ord, $sval);
                mysqli_stmt_execute($stmt);
            }
        }
        return array('ok' => true, 'error' => null, 'errors' => array());
    }

    /**
     * Read stored values for a record: field_code => scalar or array (repeatable).
     *
     * @return array<string,mixed>
     */
    public static function getValues($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $res = mysqli_query($db, "SELECT field_code, ordinal, value FROM ct_catalog_field_values WHERE org_id=$orgId AND record_id=$recordId ORDER BY field_code, ordinal");
        $byField = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $byField[$r['field_code']][] = $r['value'];
        }
        $out = array();
        foreach ($byField as $code => $vals) {
            $out[$code] = (count($vals) === 1) ? $vals[0] : $vals;
        }
        return $out;
    }

    private static function typeOk($type, $val)
    {
        switch ($type) {
            case 'NUMBER':
                return is_numeric($val);
            case 'DATE':
                $d = DateTime::createFromFormat('Y-m-d', (string) $val);
                return $d && $d->format('Y-m-d') === (string) $val;
            case 'BOOL':
                return is_bool($val) || $val === 0 || $val === 1 || $val === '0' || $val === '1';
            case 'TEXT':
            case 'VOCAB':
                return is_scalar($val);
        }
        return false;
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
