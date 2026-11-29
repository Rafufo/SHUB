<?php
/*
 * CulturaETS — ETS reporting schema (versioned) + account mapping (ETS_SPEC.md, ACCOUNTING_FISCAL.md).
 * The GAzie ledger stays the single source of truth: this maps ledger accounts (codcon) to ETS
 * report lines and stores NO amounts. Mapping is validated against the versioned schema; ledger
 * accounts without a mapping are flagged. Schemas are global + versioned; mappings are tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtEtsReporting
{
    /**
     * Register a report schema version. Lines: [{line_code,label,section}].
     *
     * @param  array $data  code(required), version, title, lines(required array)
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
        if (empty($data['lines']) || !is_array($data['lines'])) {
            return self::err('missing_lines');
        }
        $seen = array();
        foreach ($data['lines'] as $l) {
            if (!is_array($l) || empty($l['line_code'])) {
                return self::err('invalid_line');
            }
            $lc = (string) $l['line_code'];
            if (isset($seen[$lc])) {
                return self::err('duplicate_line_code');
            }
            $seen[$lc] = true;
        }
        $title = isset($data['title']) && $data['title'] !== '' ? (string) $data['title'] : null;
        $lines = json_encode(array_values($data['lines']));
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_ets_report_schemas` (`code`,`version`,`title`,`lines`,`active`,`created_at`) VALUES (?,?,?,?,1,NOW())");
        mysqli_stmt_bind_param($stmt, 'siss', $code, $version, $title, $lines);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed'); // duplicate code+version
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * A schema version (decoded), or null.
     *
     * @return array|null
     */
    public static function schema($code, $version)
    {
        $db = CtDb::conn();
        $code = mysqli_real_escape_string($db, (string) $code);
        $version = (int) $version;
        $res = mysqli_query($db, "SELECT id, code, version, title, `lines` FROM ct_ets_report_schemas WHERE code = '$code' AND version = $version AND active = 1 LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return null;
        }
        $row['lines'] = json_decode($row['lines'], true) ?: array();
        return $row;
    }

    /**
     * Latest active schema version for a code, or null.
     *
     * @return array|null
     */
    public static function latestSchema($code)
    {
        $db = CtDb::conn();
        $code = mysqli_real_escape_string($db, (string) $code);
        $res = mysqli_query($db, "SELECT version FROM ct_ets_report_schemas WHERE code = '$code' AND active = 1 ORDER BY version DESC LIMIT 1");
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? self::schema($code, (int) $row[0]) : null;
    }

    /**
     * Map a ledger account to a schema line (validated against the schema). Upserts.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function mapAccount($orgId, $schemaCode, $schemaVersion, $accountCode, $lineCode)
    {
        $schema = self::schema($schemaCode, $schemaVersion);
        if (!$schema) {
            return array('ok' => false, 'error' => 'schema_not_found');
        }
        if (!self::lineExists($schema, $lineCode)) {
            return array('ok' => false, 'error' => 'unknown_line'); // mapping validated
        }
        $accountCode = (int) $accountCode;
        if ($accountCode <= 0) {
            return array('ok' => false, 'error' => 'invalid_account');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $schemaVersion = (int) $schemaVersion;
        $lineCode = (string) $lineCode;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_ets_account_mappings` (`org_id`,`schema_code`,`schema_version`,`account_code`,`line_code`,`created_at`) VALUES (?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE line_code = VALUES(line_code)");
        mysqli_stmt_bind_param($stmt, 'isiis', $orgId, $schemaCode, $schemaVersion, $accountCode, $lineCode);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * The report line an account maps to, or null.
     *
     * @return string|null
     */
    public static function lineFor($orgId, $schemaCode, $schemaVersion, $accountCode)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $schemaCode = mysqli_real_escape_string($db, (string) $schemaCode);
        $schemaVersion = (int) $schemaVersion;
        $accountCode = (int) $accountCode;
        $res = mysqli_query($db, "SELECT line_code FROM ct_ets_account_mappings WHERE org_id=$orgId AND schema_code='$schemaCode' AND schema_version=$schemaVersion AND account_code=$accountCode LIMIT 1");
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (string) $row[0] : null;
    }

    /**
     * Flag ledger accounts that are not mapped for a schema version.
     *
     * @param  int              $orgId
     * @param  string           $schemaCode
     * @param  int              $schemaVersion
     * @param  array<int,int>   $ledgerAccounts  account codes present in the ledger
     * @return array<int,int>   unmapped account codes
     */
    public static function unmappedAccounts($orgId, $schemaCode, $schemaVersion, array $ledgerAccounts)
    {
        $mapped = array();
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sc = mysqli_real_escape_string($db, (string) $schemaCode);
        $sv = (int) $schemaVersion;
        $res = mysqli_query($db, "SELECT account_code FROM ct_ets_account_mappings WHERE org_id=$orgId AND schema_code='$sc' AND schema_version=$sv");
        while ($res && ($r = mysqli_fetch_row($res))) {
            $mapped[(int) $r[0]] = true;
        }
        $out = array();
        foreach ($ledgerAccounts as $acc) {
            $acc = (int) $acc;
            if (!isset($mapped[$acc])) {
                $out[] = $acc;
            }
        }
        return $out;
    }

    /**
     * Validate a schema version's mapping for an org against the ledger accounts.
     *
     * @return array{ok:bool,unmapped:array<int,int>,invalid_lines:array<int,int>}
     */
    public static function validateMapping($orgId, $schemaCode, $schemaVersion, array $ledgerAccounts)
    {
        $schema = self::schema($schemaCode, $schemaVersion);
        $unmapped = self::unmappedAccounts($orgId, $schemaCode, $schemaVersion, $ledgerAccounts);
        // Any stored mapping pointing at a line no longer in the schema is invalid.
        $invalid = array();
        if ($schema) {
            $db = CtDb::conn();
            $orgId = (int) $orgId;
            $sc = mysqli_real_escape_string($db, (string) $schemaCode);
            $sv = (int) $schemaVersion;
            $res = mysqli_query($db, "SELECT account_code, line_code FROM ct_ets_account_mappings WHERE org_id=$orgId AND schema_code='$sc' AND schema_version=$sv");
            while ($res && ($r = mysqli_fetch_assoc($res))) {
                if (!self::lineExists($schema, $r['line_code'])) {
                    $invalid[] = (int) $r['account_code'];
                }
            }
        }
        return array('ok' => empty($unmapped) && empty($invalid), 'unmapped' => $unmapped, 'invalid_lines' => $invalid);
    }

    /**
     * @param  array  $schema
     * @param  string $lineCode
     * @return bool
     */
    private static function lineExists(array $schema, $lineCode)
    {
        foreach ($schema['lines'] as $l) {
            if (isset($l['line_code']) && (string) $l['line_code'] === (string) $lineCode) {
                return true;
            }
        }
        return false;
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
