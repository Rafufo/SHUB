<?php
/*
 * CulturaETS — archival authorities/producers + producer relationships (ARCHIVE_SPEC.md).
 * An authority reuses an existing anagrafica (entity_ref) when available — no organization/contact
 * duplication — or holds a standalone name for a historical producer not in the contact DB.
 * Producer links tie an authority to an archival node with an effective-dated relationship (history).
 * Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtArchiveAuthority
{
    const TYPES = array('PERSON', 'FAMILY', 'CORPORATE');
    const RELATIONS = array('PRODUCER', 'COLLECTOR', 'CUSTODIAN');

    /**
     * Create an authority. Provide entity_ref (reuse anagrafica) OR name (standalone).
     *
     * @param  array $data  entity_ref, name, authority_type
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createAuthority($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $entityRef = self::intOrNull($data, 'entity_ref');
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ($entityRef === null && $name === '') {
            return self::err('need_entity_or_name');
        }
        $type = isset($data['authority_type']) ? strtoupper((string) $data['authority_type']) : 'CORPORATE';
        if (!in_array($type, self::TYPES, true)) {
            return self::err('invalid_authority_type');
        }
        // Reuse the contact when linked: do NOT store a duplicate name.
        $storeName = ($entityRef !== null) ? null : $name;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_archival_authorities` (`org_id`,`entity_ref`,`name`,`authority_type`,`created_at`) VALUES (?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiss', $orgId, $entityRef, $storeName, $type);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Link an authority to an archival node as a producer (effective-dated).
     *
     * @param  array $data  relation_type, effective_from(required), effective_to
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function linkProducer($orgId, $nodeId, $authorityId, array $data)
    {
        $orgId = (int) $orgId;
        $nodeId = (int) $nodeId;
        $authorityId = (int) $authorityId;
        if (!self::exists($orgId, 'ct_archival_nodes', $nodeId)) {
            return self::err('node_not_found');
        }
        if (!self::exists($orgId, 'ct_archival_authorities', $authorityId)) {
            return self::err('authority_not_found');
        }
        $relation = isset($data['relation_type']) ? strtoupper((string) $data['relation_type']) : 'PRODUCER';
        if (!in_array($relation, self::RELATIONS, true)) {
            return self::err('invalid_relation_type');
        }
        $from = self::date($data, 'effective_from');
        $to = self::date($data, 'effective_to');
        if ($from === false) {
            return self::err('invalid_effective_from');
        }
        if ($from === null) {
            $from = date('Y-m-d');
        }
        if ($to === false) {
            return self::err('invalid_effective_to');
        }
        if ($to !== null && $to < $from) {
            return self::err('invalid_period');
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_archival_producer_links` (`org_id`,`node_id`,`authority_id`,`relation_type`,`effective_from`,`effective_to`,`created_at`) VALUES (?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiisss', $orgId, $nodeId, $authorityId, $relation, $from, $to);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Close a producer link on a date.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function endLink($orgId, $linkId, $endDate)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $linkId = (int) $linkId;
        $row = mysqli_fetch_assoc(mysqli_query($db, "SELECT effective_from FROM ct_archival_producer_links WHERE org_id=$orgId AND id=$linkId"));
        if (!$row) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $end = self::date(array('d' => $endDate), 'd');
        if ($end === false || $end === null) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        if ($end < $row['effective_from']) {
            return array('ok' => false, 'error' => 'invalid_period');
        }
        $stmt = mysqli_prepare($db, "UPDATE ct_archival_producer_links SET effective_to=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $end, $orgId, $linkId);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Producers of a node active on a date.
     *
     * @return array<int,array>
     */
    public static function producersAt($orgId, $nodeId, $date)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $nodeId = (int) $nodeId;
        $date = mysqli_real_escape_string($db, (string) $date);
        $res = mysqli_query($db, "SELECT id, authority_id, relation_type, effective_from, effective_to FROM ct_archival_producer_links WHERE org_id=$orgId AND node_id=$nodeId AND effective_from <= '$date' AND (effective_to IS NULL OR effective_to >= '$date') ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Full producer-relationship history for a node.
     *
     * @return array<int,array>
     */
    public static function history($orgId, $nodeId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $nodeId = (int) $nodeId;
        $res = mysqli_query($db, "SELECT id, authority_id, relation_type, effective_from, effective_to FROM ct_archival_producer_links WHERE org_id=$orgId AND node_id=$nodeId ORDER BY effective_from DESC, id DESC");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return array|null
     */
    public static function findAuthority($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, entity_ref, name, authority_type FROM ct_archival_authorities WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    private static function exists($orgId, $table, $id)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM `$table` WHERE org_id=" . (int) $orgId . " AND id=" . (int) $id . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }

    private static function intOrNull(array $data, $key)
    {
        return (isset($data[$key]) && $data[$key] !== '' && $data[$key] !== null) ? (int) $data[$key] : null;
    }

    private static function date(array $data, $key)
    {
        if (!isset($data[$key]) || trim((string) $data[$key]) === '') {
            return null;
        }
        $v = trim((string) $data[$key]);
        $d = DateTime::createFromFormat('Y-m-d', $v);
        return ($d && $d->format('Y-m-d') === $v) ? $v : false;
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
