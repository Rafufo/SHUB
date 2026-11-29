<?php
/*
 * CulturaETS — digital asset management (MUSEUM_SPEC.md, SECURITY_PRIVACY.md).
 * Originals are immutable: their content identity (filename/sha256/mime/size) cannot be changed
 * once created (there is no content-update method); only rights metadata may be updated. Derivatives
 * reference their original. Access is authorized by access level + user permission. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtPermission.php');

class CtDam
{
    const KINDS = array('ORIGINAL', 'DERIVATIVE');
    const ACCESS_LEVELS = array('PUBLIC', 'INTERNAL', 'RESTRICTED');

    /**
     * Add an original asset.
     *
     * @param  array $data  filename(required), sha256(required), mime, byte_size, record_id, rights(array), access_level
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function addOriginal($orgId, array $data)
    {
        return self::insert((int) $orgId, 'ORIGINAL', null, $data);
    }

    /**
     * Add a derivative referencing an original.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function addDerivative($orgId, $originalId, array $data)
    {
        $orgId = (int) $orgId;
        $parent = self::find($orgId, $originalId);
        if (!$parent) {
            return self::err('original_not_found');
        }
        if ($parent['kind'] !== 'ORIGINAL') {
            return self::err('parent_not_original'); // derivatives attach only to originals
        }
        return self::insert($orgId, 'DERIVATIVE', (int) $originalId, $data);
    }

    /**
     * Update rights metadata (allowed — content stays immutable).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function setRights($orgId, $id, array $rights)
    {
        if (!self::find($orgId, $id)) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $json = json_encode($rights);
        $stmt = mysqli_prepare($db, "UPDATE ct_dam_assets SET rights=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $json, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Set the access level.
     *
     * @return bool
     */
    public static function setAccessLevel($orgId, $id, $level)
    {
        $level = strtoupper((string) $level);
        if (!in_array($level, self::ACCESS_LEVELS, true)) {
            return false;
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE ct_dam_assets SET access_level=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $level, $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0;
    }

    /**
     * Is a user authorized to access an asset?
     * PUBLIC: anyone. INTERNAL: active org member. RESTRICTED: needs the dam.restricted permission.
     *
     * @return bool
     */
    public static function canAccess($orgId, $userName, $assetId)
    {
        $asset = self::find($orgId, $assetId);
        if (!$asset) {
            return false;
        }
        switch ($asset['access_level']) {
            case 'PUBLIC':
                return true;
            case 'INTERNAL':
                return CtPermission::can((int) $orgId, $userName, 'read') || CtPermission::can((int) $orgId, $userName, 'org.view');
            case 'RESTRICTED':
                return CtPermission::can((int) $orgId, $userName, 'dam.restricted');
        }
        return false;
    }

    /**
     * @return array<int,array>
     */
    public static function derivatives($orgId, $originalId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $originalId = (int) $originalId;
        $res = mysqli_query($db, "SELECT id, filename, mime, sha256, access_level FROM ct_dam_assets WHERE org_id=$orgId AND parent_asset_id=$originalId AND kind='DERIVATIVE' ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, record_id, kind, parent_asset_id, filename, mime, sha256, byte_size, rights, access_level FROM ct_dam_assets WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Rights metadata (decoded) for an asset.
     *
     * @return array
     */
    public static function rights($orgId, $id)
    {
        $a = self::find($orgId, $id);
        if (!$a || $a['rights'] === null) {
            return array();
        }
        $r = json_decode($a['rights'], true);
        return is_array($r) ? $r : array();
    }

    // ---- helpers ------------------------------------------------------

    private static function insert($orgId, $kind, $parentId, array $data)
    {
        $filename = isset($data['filename']) ? trim((string) $data['filename']) : '';
        if ($filename === '') {
            return self::err('missing_filename');
        }
        $sha = isset($data['sha256']) ? trim((string) $data['sha256']) : '';
        if ($sha === '') {
            return self::err('missing_sha256');
        }
        $access = isset($data['access_level']) ? strtoupper((string) $data['access_level']) : 'INTERNAL';
        if (!in_array($access, self::ACCESS_LEVELS, true)) {
            return self::err('invalid_access_level');
        }
        $recordId = self::intOrNull($data, 'record_id');
        $mime = self::s($data, 'mime');
        $size = isset($data['byte_size']) && is_numeric($data['byte_size']) ? (int) $data['byte_size'] : 0;
        $rights = isset($data['rights']) && is_array($data['rights']) ? json_encode($data['rights']) : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_dam_assets` (`org_id`,`record_id`,`kind`,`parent_asset_id`,`filename`,`mime`,`sha256`,`byte_size`,`rights`,`access_level`,`created_at`) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iisisssiss', $orgId, $recordId, $kind, $parentId, $filename, $mime, $sha, $size, $rights, $access);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    private static function intOrNull(array $data, $key)
    {
        return (isset($data[$key]) && $data[$key] !== '' && $data[$key] !== null) ? (int) $data[$key] : null;
    }

    private static function s(array $data, $key)
    {
        return (isset($data[$key]) && $data[$key] !== '') ? (string) $data[$key] : null;
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
