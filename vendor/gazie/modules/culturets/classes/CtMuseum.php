<?php
/*
 * CulturaETS — museum collection core (MUSEUM_SPEC.md).
 * Gated by the MUSEO entitlement. Collections and catalog records are tenant-scoped. Catalog
 * records follow a draft workflow: DRAFT -> PUBLISHED (requires inventory number + title) ->
 * ARCHIVED (and back to DRAFT from PUBLISHED/ARCHIVED).
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtEntitlement.php');

class CtMuseum
{
    const STATUSES = array('DRAFT', 'PUBLISHED', 'ARCHIVED');

    /**
     * @param  int $orgId
     * @return bool
     */
    public static function isEnabled($orgId)
    {
        return CtEntitlement::has((int) $orgId, 'MUSEO');
    }

    /**
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createCollection($orgId, array $data)
    {
        $orgId = (int) $orgId;
        if (!self::isEnabled($orgId)) {
            return self::err('not_entitled');
        }
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ($name === '') {
            return self::err('missing_name');
        }
        $desc = isset($data['description']) && $data['description'] !== '' ? (string) $data['description'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_collections` (`org_id`,`name`,`description`,`created_at`) VALUES (?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iss', $orgId, $name, $desc);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Add a catalog record (starts DRAFT).
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function addRecord($orgId, $collectionId, array $data)
    {
        $orgId = (int) $orgId;
        $collectionId = (int) $collectionId;
        if (!self::isEnabled($orgId)) {
            return self::err('not_entitled');
        }
        if (!self::collectionExists($orgId, $collectionId)) {
            return self::err('collection_not_found');
        }
        $inv = self::s($data, 'inventory_no');
        $title = self::s($data, 'title');
        $type = self::s($data, 'object_type');
        $desc = self::s($data, 'description');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_catalog_records` (`org_id`,`collection_id`,`inventory_no`,`title`,`object_type`,`description`,`status`,`created_at`) VALUES (?,?,?,?,?,?, 'DRAFT', NOW())");
        mysqli_stmt_bind_param($stmt, 'iissss', $orgId, $collectionId, $inv, $title, $type, $desc);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Update record fields (allowed while DRAFT or PUBLISHED).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function updateRecord($orgId, $id, array $data)
    {
        $cur = self::findRecord($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $inv = array_key_exists('inventory_no', $data) ? self::s($data, 'inventory_no') : $cur['inventory_no'];
        $title = array_key_exists('title', $data) ? self::s($data, 'title') : $cur['title'];
        $type = array_key_exists('object_type', $data) ? self::s($data, 'object_type') : $cur['object_type'];
        $desc = array_key_exists('description', $data) ? self::s($data, 'description') : $cur['description'];
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE `ct_catalog_records` SET inventory_no=?, title=?, object_type=?, description=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ssssii', $inv, $title, $type, $desc, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Publish a record (requires inventory number + title).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function publish($orgId, $id)
    {
        $cur = self::findRecord($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if (trim((string) $cur['inventory_no']) === '' || trim((string) $cur['title']) === '') {
            return array('ok' => false, 'error' => 'incomplete_record'); // draft workflow gate
        }
        return self::setStatus($orgId, $id, 'PUBLISHED');
    }

    /**
     * @return array{ok:bool,error:?string}
     */
    public static function archive($orgId, $id)
    {
        return self::setStatus($orgId, $id, 'ARCHIVED');
    }

    /**
     * @return array{ok:bool,error:?string}
     */
    public static function setStatus($orgId, $id, $status)
    {
        $status = strtoupper((string) $status);
        if (!in_array($status, self::STATUSES, true)) {
            return array('ok' => false, 'error' => 'invalid_status');
        }
        $cur = self::findRecord($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $allowed = array(
            'DRAFT' => array('PUBLISHED', 'ARCHIVED'),
            'PUBLISHED' => array('ARCHIVED', 'DRAFT'),
            'ARCHIVED' => array('DRAFT'),
        );
        if ($status !== $cur['status'] && !in_array($status, $allowed[$cur['status']], true)) {
            return array('ok' => false, 'error' => 'invalid_transition');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE `ct_catalog_records` SET status=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $status, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * @return array|null
     */
    public static function findRecord($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, collection_id, inventory_no, title, object_type, description, status FROM `ct_catalog_records` WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Records in a collection, optionally filtered by status.
     *
     * @return array<int,array>
     */
    public static function records($orgId, $collectionId, $status = null)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $collectionId = (int) $collectionId;
        $where = "org_id=$orgId AND collection_id=$collectionId";
        if ($status !== null) {
            $where .= " AND status='" . mysqli_real_escape_string($db, strtoupper($status)) . "'";
        }
        $res = mysqli_query($db, "SELECT id, inventory_no, title, object_type, status FROM `ct_catalog_records` WHERE $where ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return array<int,array>
     */
    public static function collections($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, name FROM `ct_collections` WHERE org_id=$orgId ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    private static function collectionExists($orgId, $id)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_collections WHERE org_id=" . (int) $orgId . " AND id=" . (int) $id . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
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
