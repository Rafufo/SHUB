<?php
/*
 * CulturaETS — cultural places (CULTURA_SPEC.md).
 * A place belongs to an organization (org_id relationship + relationship type), carries a basic
 * accessibility profile (structured flags) and can have linked documents. Tenant-scoped CRUD.
 */
require_once(__DIR__ . '/CtDb.php');

class CtCulturalPlace
{
    const RELATIONSHIPS = array('OWNED', 'MANAGED', 'PARTNER', 'HOSTED');

    /**
     * @param  int   $orgId
     * @param  array $data  name(required), place_type, relationship, address, city, description, accessibility(array)
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function create($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ($name === '') {
            return self::err('missing_name');
        }
        $rel = isset($data['relationship']) ? strtoupper((string) $data['relationship']) : 'OWNED';
        if (!in_array($rel, self::RELATIONSHIPS, true)) {
            return self::err('invalid_relationship');
        }
        $acc = self::encodeAccessibility($data);
        if ($acc === false) {
            return self::err('invalid_accessibility');
        }
        $type = self::s($data, 'place_type');
        $address = self::s($data, 'address');
        $city = self::s($data, 'city');
        $desc = self::s($data, 'description');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_cultural_places` (`org_id`,`name`,`place_type`,`relationship`,`address`,`city`,`description`,`accessibility`,`created_at`) VALUES (?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'isssssss', $orgId, $name, $type, $rel, $address, $city, $desc, $acc);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * @return array{ok:bool,error:?string}
     */
    public static function update($orgId, $id, array $data)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $name = array_key_exists('name', $data) ? trim((string) $data['name']) : $cur['name'];
        if ($name === '') {
            return array('ok' => false, 'error' => 'missing_name');
        }
        $rel = array_key_exists('relationship', $data) ? strtoupper((string) $data['relationship']) : $cur['relationship'];
        if (!in_array($rel, self::RELATIONSHIPS, true)) {
            return array('ok' => false, 'error' => 'invalid_relationship');
        }
        $acc = array_key_exists('accessibility', $data) ? self::encodeAccessibility($data) : $cur['accessibility'];
        if ($acc === false) {
            return array('ok' => false, 'error' => 'invalid_accessibility');
        }
        $type = array_key_exists('place_type', $data) ? self::s($data, 'place_type') : $cur['place_type'];
        $address = array_key_exists('address', $data) ? self::s($data, 'address') : $cur['address'];
        $city = array_key_exists('city', $data) ? self::s($data, 'city') : $cur['city'];
        $desc = array_key_exists('description', $data) ? self::s($data, 'description') : $cur['description'];
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE `ct_cultural_places` SET name=?, place_type=?, relationship=?, address=?, city=?, description=?, accessibility=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sssssssii', $name, $type, $rel, $address, $city, $desc, $acc, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, org_id, name, place_type, relationship, address, city, description, accessibility FROM `ct_cultural_places` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Decoded accessibility profile for a place.
     *
     * @return array<string,bool>
     */
    public static function accessibility($orgId, $id)
    {
        $p = self::find($orgId, $id);
        if (!$p || $p['accessibility'] === null) {
            return array();
        }
        $a = json_decode($p['accessibility'], true);
        return is_array($a) ? $a : array();
    }

    /**
     * @return array<int,array>
     */
    public static function listForOrg($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, name, place_type, relationship, city FROM `ct_cultural_places` WHERE org_id = $orgId ORDER BY name, id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return bool
     */
    public static function delete($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        mysqli_query($db, "DELETE FROM ct_place_documents WHERE org_id=$orgId AND place_id=$id");
        $stmt = mysqli_prepare($db, "DELETE FROM `ct_cultural_places` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        return mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0;
    }

    // ---- Documents ----------------------------------------------------

    /**
     * Attach a document (version) to a place.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function attachDocument($orgId, $placeId, $documentVersionId, $kind = null)
    {
        if (!self::find($orgId, $placeId)) {
            return self::err('place_not_found');
        }
        $doc = (int) $documentVersionId;
        if ($doc <= 0) {
            return self::err('invalid_document');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $placeId = (int) $placeId;
        $k = ($kind !== null && $kind !== '') ? (string) $kind : null;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_place_documents` (`org_id`,`place_id`,`document_version_id`,`kind`,`created_at`) VALUES (?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiis', $orgId, $placeId, $doc, $k);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * @return array<int,array>
     */
    public static function documents($orgId, $placeId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $placeId = (int) $placeId;
        $res = mysqli_query($db, "SELECT id, document_version_id, kind FROM `ct_place_documents` WHERE org_id=$orgId AND place_id=$placeId ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    // ---- helpers ------------------------------------------------------

    /**
     * @return string|null|false  JSON string, null when absent, false when invalid
     */
    private static function encodeAccessibility(array $data)
    {
        if (!array_key_exists('accessibility', $data) || $data['accessibility'] === null || $data['accessibility'] === '') {
            return null;
        }
        $a = $data['accessibility'];
        if (!is_array($a)) {
            return false;
        }
        $clean = array();
        foreach ($a as $k => $v) {
            $clean[(string) $k] = (bool) $v; // basic accessibility = boolean flags
        }
        return json_encode($clean);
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
