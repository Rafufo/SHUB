<?php
/*
 * CulturaETS — archival digital representations (ARCHIVE_SPEC.md, MUSEUM_SPEC.md).
 * Reuses the DAM (CtDam) for the actual binaries: an archival node's digital representations are
 * LINKS to existing DAM assets — no duplicate binary store. Access to a representation is enforced
 * by BOTH the DAM asset access level and the archival node visibility. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtDam.php');
require_once(__DIR__ . '/CtArchive.php');
require_once(__DIR__ . '/CtPermission.php');

class CtArchiveAsset
{
    const ROLES = array('MASTER', 'ACCESS', 'THUMBNAIL');

    /**
     * Link an existing DAM asset to an archival node as a digital representation.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function attach($orgId, $nodeId, $assetId, $role = 'ACCESS')
    {
        $orgId = (int) $orgId;
        $nodeId = (int) $nodeId;
        $assetId = (int) $assetId;
        if (!CtArchive::find($orgId, $nodeId)) {
            return self::err('node_not_found');
        }
        if (!CtDam::find($orgId, $assetId)) {
            return self::err('asset_not_found'); // binary lives in DAM; must exist there
        }
        $role = strtoupper((string) $role);
        if (!in_array($role, self::ROLES, true)) {
            return self::err('invalid_role');
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_archival_representations` (`org_id`,`node_id`,`asset_id`,`role`,`created_at`) VALUES (?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE role=VALUES(role)");
        mysqli_stmt_bind_param($stmt, 'iiis', $orgId, $nodeId, $assetId, $role);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        $id = (int) mysqli_insert_id($db);
        return array('ok' => true, 'error' => null, 'id' => $id);
    }

    /**
     * Representations of a node (joined to DAM asset metadata).
     *
     * @return array<int,array>
     */
    public static function representations($orgId, $nodeId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $nodeId = (int) $nodeId;
        $res = mysqli_query($db, "SELECT r.id, r.asset_id, r.role, a.filename, a.mime, a.access_level
            FROM ct_archival_representations r
            JOIN ct_dam_assets a ON a.id = r.asset_id AND a.org_id = r.org_id
            WHERE r.org_id=$orgId AND r.node_id=$nodeId ORDER BY r.id");
        $out = array();
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Can a user access a node's digital representation? Enforces BOTH the DAM asset access level
     * and the archival node visibility.
     *
     * @return bool
     */
    public static function canAccessRepresentation($orgId, $userName, $nodeId, $assetId)
    {
        $orgId = (int) $orgId;
        $nodeId = (int) $nodeId;
        $assetId = (int) $assetId;
        // Must be a real representation of this node.
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_archival_representations WHERE org_id=$orgId AND node_id=$nodeId AND asset_id=$assetId LIMIT 1");
        if (!$res || mysqli_num_rows($res) === 0) {
            return false;
        }
        if (!CtDam::canAccess($orgId, $userName, $assetId)) {
            return false; // DAM access level enforced
        }
        $node = CtArchive::find($orgId, $nodeId);
        return $node ? self::nodeVisibilityAllows($orgId, $userName, $node['visibility']) : false;
    }

    /**
     * @return bool
     */
    private static function nodeVisibilityAllows($orgId, $userName, $visibility)
    {
        switch (strtoupper((string) $visibility)) {
            case 'PUBLIC':
                return true;
            case 'INTERNAL':
                return CtPermission::can((int) $orgId, $userName, 'read') || CtPermission::can((int) $orgId, $userName, 'org.view');
            case 'RESTRICTED':
                return CtPermission::can((int) $orgId, $userName, 'archive.restricted');
        }
        return false;
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
