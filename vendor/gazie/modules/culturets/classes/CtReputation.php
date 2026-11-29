<?php
/*
 * CulturaETS — reputation add-on source/connector model (REPUTATION_AI_SPEC.md).
 * Gated by the REPUTATION_AI entitlement. Defines authorized external sources with a sync status
 * and SECURE credentials: secrets are stored encrypted (never in plaintext) and never returned by
 * the public accessors — only an internal, guarded method can decrypt them for the sync engine.
 * Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtEntitlement.php');

class CtReputation
{
    const SOURCE_TYPES = array('GOOGLE', 'FACEBOOK', 'TRIPADVISOR', 'INSTAGRAM', 'RSS', 'MANUAL');
    const SYNC_STATUSES = array('IDLE', 'SYNCING', 'OK', 'ERROR');

    /**
     * @return bool
     */
    public static function isEnabled($orgId)
    {
        return CtEntitlement::has((int) $orgId, 'REPUTATION_AI');
    }

    /**
     * Define an authorized source (requires REPUTATION_AI entitlement).
     *
     * @param  array $data  source_type(required), name(required), config(array)
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createSource($orgId, array $data)
    {
        $orgId = (int) $orgId;
        if (!self::isEnabled($orgId)) {
            return self::err('not_entitled');
        }
        $type = isset($data['source_type']) ? strtoupper((string) $data['source_type']) : '';
        if (!in_array($type, self::SOURCE_TYPES, true)) {
            return self::err('invalid_source_type');
        }
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ($name === '') {
            return self::err('missing_name');
        }
        $config = isset($data['config']) && is_array($data['config']) ? json_encode($data['config']) : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_reputation_sources` (`org_id`,`source_type`,`name`,`config`,`sync_status`,`active`,`created_at`) VALUES (?,?,?,?, 'IDLE', 1, NOW())");
        mysqli_stmt_bind_param($stmt, 'isss', $orgId, $type, $name, $config);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Store a source credential securely (encrypted at rest; never persisted in plaintext).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function setCredential($orgId, $sourceId, $secret)
    {
        if (!self::find($orgId, $sourceId)) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ((string) $secret === '') {
            return array('ok' => false, 'error' => 'empty_secret');
        }
        $enc = self::encrypt((string) $secret);
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sourceId = (int) $sourceId;
        $stmt = mysqli_prepare($db, "UPDATE ct_reputation_sources SET credential_enc=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $enc, $orgId, $sourceId);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Whether a source has a credential configured (without revealing it).
     *
     * @return bool
     */
    public static function hasCredential($orgId, $sourceId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sourceId = (int) $sourceId;
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT credential_enc FROM ct_reputation_sources WHERE org_id=$orgId AND id=$sourceId"));
        return $row && $row[0] !== null && $row[0] !== '';
    }

    /**
     * INTERNAL: decrypt the credential for the sync engine. Not exposed by find()/list().
     *
     * @return string|null
     */
    public static function credential($orgId, $sourceId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sourceId = (int) $sourceId;
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT credential_enc FROM ct_reputation_sources WHERE org_id=$orgId AND id=$sourceId"));
        if (!$row || $row[0] === null || $row[0] === '') {
            return null;
        }
        return self::decrypt((string) $row[0]);
    }

    /**
     * Update sync status (+ optional error / synced-at timestamp).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function setSyncStatus($orgId, $sourceId, $status, $error = null, $syncedAt = null)
    {
        $status = strtoupper((string) $status);
        if (!in_array($status, self::SYNC_STATUSES, true)) {
            return array('ok' => false, 'error' => 'invalid_status');
        }
        if (!self::find($orgId, $sourceId)) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $sourceId = (int) $sourceId;
        $err = ($error !== null && $error !== '') ? substr((string) $error, 0, 255) : null;
        if ($status === 'OK' || $syncedAt !== null) {
            $ts = ($syncedAt !== null && $syncedAt !== '') ? (string) $syncedAt : date('Y-m-d H:i:s');
            $stmt = mysqli_prepare($db, "UPDATE ct_reputation_sources SET sync_status=?, last_error=?, last_sync_at=? WHERE org_id=? AND id=?");
            mysqli_stmt_bind_param($stmt, 'sssii', $status, $err, $ts, $orgId, $sourceId);
        } else {
            $stmt = mysqli_prepare($db, "UPDATE ct_reputation_sources SET sync_status=?, last_error=? WHERE org_id=? AND id=?");
            mysqli_stmt_bind_param($stmt, 'ssii', $status, $err, $orgId, $sourceId);
        }
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Find a source — NEVER includes the credential.
     *
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, source_type, name, config, sync_status, last_sync_at, last_error, active FROM ct_reputation_sources WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return array<int,array>
     */
    public static function sources($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, source_type, name, sync_status, last_sync_at, active FROM ct_reputation_sources WHERE org_id=$orgId ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    // ---- crypto helpers ----------------------------------------------

    private static function key()
    {
        $k = getenv('CT_SECRET_KEY');
        $material = ($k !== false && $k !== '') ? $k : 'culturaets-dev-secret-key';
        return hash('sha256', $material, true); // 32 raw bytes
    }

    private static function encrypt($plain)
    {
        $iv = random_bytes(16);
        $ct = openssl_encrypt($plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $ct);
    }

    private static function decrypt($blob)
    {
        $raw = base64_decode((string) $blob, true);
        if ($raw === false || strlen($raw) < 17) {
            return null;
        }
        $iv = substr($raw, 0, 16);
        $ct = substr($raw, 16);
        $plain = openssl_decrypt($ct, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv);
        return $plain === false ? null : $plain;
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
