<?php
/*
 * CulturaETS — catalog record dynamic values + validation (MUSEUM_SPEC.md).
 * Binds a catalog record to a specific cataloguing schema VERSION and stores/validates its dynamic
 * field values against that bound version (typed values, repeatability, required checks) — even if
 * a newer schema version exists. Delegates the field engine to CtCatalogSchema. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtCatalogSchema.php');

class CtCatalogRecord
{
    /**
     * Bind a record to a schema version (must exist).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function attachSchema($orgId, $recordId, $schemaCode, $version)
    {
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        if (!self::recordExists($orgId, $recordId)) {
            return array('ok' => false, 'error' => 'record_not_found');
        }
        if (!CtCatalogSchema::schema($schemaCode, $version)) {
            return array('ok' => false, 'error' => 'schema_not_found');
        }
        $db = CtDb::conn();
        $version = (int) $version;
        $stmt = mysqli_prepare($db, "UPDATE ct_catalog_records SET schema_code=?, schema_version=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'siii', $schemaCode, $version, $orgId, $recordId);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * The schema binding of a record: ['schema_code'=>?, 'schema_version'=>?].
     *
     * @return array|null
     */
    public static function binding($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $res = mysqli_query($db, "SELECT schema_code, schema_version FROM ct_catalog_records WHERE org_id=$orgId AND id=$recordId LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return null;
        }
        return array('schema_code' => $row['schema_code'], 'schema_version' => $row['schema_version'] !== null ? (int) $row['schema_version'] : null);
    }

    /**
     * Save dynamic values validated against the record's bound schema version.
     *
     * @return array{ok:bool,error:?string,errors:array}
     */
    public static function saveValues($orgId, $recordId, array $values, array $vocab = array())
    {
        $b = self::binding($orgId, $recordId);
        if ($b === null) {
            return array('ok' => false, 'error' => 'record_not_found', 'errors' => array());
        }
        if ($b['schema_code'] === null || $b['schema_version'] === null) {
            return array('ok' => false, 'error' => 'no_schema_bound', 'errors' => array());
        }
        return CtCatalogSchema::setValues($orgId, $recordId, $b['schema_code'], $b['schema_version'], $values, $vocab);
    }

    /**
     * Validate the record's stored values against its bound schema version.
     *
     * @return array{ok:bool,errors:array}
     */
    public static function validateRecord($orgId, $recordId, array $vocab = array())
    {
        $b = self::binding($orgId, $recordId);
        if ($b === null || $b['schema_code'] === null || $b['schema_version'] === null) {
            return array('ok' => false, 'errors' => array(array('field' => null, 'error' => 'no_schema_bound')));
        }
        return CtCatalogSchema::validateValues($b['schema_code'], $b['schema_version'], CtCatalogSchema::getValues($orgId, $recordId), $vocab);
    }

    /**
     * @return array<string,mixed>
     */
    public static function values($orgId, $recordId)
    {
        return CtCatalogSchema::getValues($orgId, $recordId);
    }

    private static function recordExists($orgId, $recordId)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_catalog_records WHERE org_id=" . (int) $orgId . " AND id=" . (int) $recordId . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }
}
