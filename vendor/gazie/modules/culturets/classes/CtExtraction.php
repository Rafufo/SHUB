<?php
/*
 * CulturaETS — JSON-Schema structured extraction by document type.
 * Uses Ollama structured output driven by the type's versioned schema, then validates the
 * returned JSON deterministically: wrong types/enums are rejected (invalid_output), while
 * missing values stay null and are never invented.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtExtractionSchema.php');
require_once(__DIR__ . '/CtOllamaClient.php');

class CtExtraction
{
    /**
     * Extract structured data for a document type from its text.
     *
     * @param  string        $type
     * @param  string        $text
     * @param  CtOllamaClient $ollama
     * @return array{ok:bool,error:?string,data:?array,schema_version:?int,model:?string}
     */
    public static function extract($type, $text, CtOllamaClient $ollama)
    {
        $s = CtExtractionSchema::forType($type);
        if ($s === null) {
            return array('ok' => false, 'error' => 'no_schema', 'data' => null, 'schema_version' => null, 'model' => null);
        }
        $model = $ollama->model('extraction');
        $prompt = "Estrai i campi richiesti dal seguente documento italiano di tipo $type. "
            . "Se un valore non e' presente lascia null, non inventare. Rispondi solo con JSON conforme allo schema.\n\nTESTO:\n"
            . substr((string) $text, 0, 4000);

        $r = $ollama->structured($prompt, $s['schema'], $model);
        if (!$r['ok']) {
            return array('ok' => false, 'error' => 'llm_failed', 'data' => null, 'schema_version' => $s['version'], 'model' => $model);
        }

        $clean = self::validate($r['data'], $s['schema']);
        if ($clean === null) {
            return array('ok' => false, 'error' => 'invalid_output', 'data' => null, 'schema_version' => $s['version'], 'model' => $model);
        }

        return array('ok' => true, 'error' => null, 'data' => $clean, 'schema_version' => $s['version'], 'model' => $model);
    }

    /**
     * Extract and persist the result for a document version.
     *
     * @param  int           $orgId
     * @param  int           $versionId
     * @param  string        $type
     * @param  string        $text
     * @param  CtOllamaClient $ollama
     * @return array
     */
    public static function extractAndStore($orgId, $versionId, $type, $text, CtOllamaClient $ollama)
    {
        $r = self::extract($type, $text, $ollama);
        if ($r['ok']) {
            $db = CtDb::conn();
            $orgId = (int) $orgId;
            $versionId = (int) $versionId;
            $data = json_encode($r['data']);
            $stmt = mysqli_prepare($db, "INSERT INTO `ct_document_extractions` (`org_id`,`version_id`,`doc_type`,`schema_version`,`data`,`model`,`source`,`created_at`) VALUES (?,?,?,?,?,?, 'ollama', NOW())");
            mysqli_stmt_bind_param($stmt, 'iisiss', $orgId, $versionId, $type, $r['schema_version'], $data, $r['model']);
            mysqli_stmt_execute($stmt);
        }
        return $r;
    }

    /**
     * Validate + clean data against a schema. Returns cleaned data (missing -> null) or
     * null when the output is invalid (wrong type/enum, or a required key absent).
     *
     * @param  mixed $data
     * @param  array $schema
     * @return array|null
     */
    public static function validate($data, array $schema)
    {
        if (!is_array($data)) {
            return null;
        }
        $props = isset($schema['properties']) ? $schema['properties'] : array();
        $required = isset($schema['required']) ? $schema['required'] : array();
        $out = array();

        foreach ($props as $key => $def) {
            $present = array_key_exists($key, $data);
            $value = $present ? $data[$key] : null;

            if ($value === null || $value === '') {
                // Missing value stays null (never invented).
                if (in_array($key, $required, true) && !$present) {
                    return null; // required key entirely absent -> malformed
                }
                $out[$key] = null;
                continue;
            }

            if (!self::typeOk($value, isset($def['type']) ? $def['type'] : 'string')) {
                return null; // wrong type -> invalid output
            }
            if (isset($def['enum']) && !in_array($value, $def['enum'], true)) {
                return null; // outside enum -> invalid output
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /**
     * @param  mixed  $value
     * @param  string $type
     * @return bool
     */
    private static function typeOk($value, $type)
    {
        switch ($type) {
            case 'string':
                return is_string($value);
            case 'number':
                return is_int($value) || is_float($value);
            case 'integer':
                return is_int($value);
            case 'boolean':
                return is_bool($value);
            case 'array':
                return is_array($value) && array_keys($value) === range(0, count($value) - 1);
            case 'object':
                return is_array($value);
            default:
                return true;
        }
    }
}
