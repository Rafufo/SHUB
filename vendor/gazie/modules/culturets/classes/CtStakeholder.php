<?php
/*
 * CulturaETS — cultural stakeholder roles/relations (CULTURA_SPEC.md).
 * Roles/relations are attached to an EXISTING anagrafica (entity_ref) — no master data is
 * duplicated. An entity can hold multiple roles at once (multi-role), and every role is
 * effective-dated so the relationship history can be reconstructed for any date. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtStakeholder
{
    /**
     * Assign a role to an entity (effective-dated). Multiple roles per entity are allowed.
     *
     * @param  int    $orgId
     * @param  int    $entityRef  existing anagrafica id
     * @param  string $role
     * @param  array  $data  effective_from(required), effective_to, relation_note
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function assignRole($orgId, $entityRef, $role, array $data = array())
    {
        $orgId = (int) $orgId;
        $entityRef = (int) $entityRef;
        if ($entityRef <= 0) {
            return self::err('invalid_entity_ref');
        }
        $role = trim((string) $role);
        if ($role === '') {
            return self::err('missing_role');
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
        $note = isset($data['relation_note']) && $data['relation_note'] !== '' ? (string) $data['relation_note'] : null;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_stakeholder_roles` (`org_id`,`entity_ref`,`role`,`relation_note`,`effective_from`,`effective_to`,`created_at`) VALUES (?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iissss', $orgId, $entityRef, $role, $note, $from, $to);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Close a role relationship on a date.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function endRole($orgId, $id, $endDate)
    {
        $cur = self::find($orgId, $id);
        if (!$cur) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $end = self::date(array('d' => $endDate), 'd');
        if ($end === false || $end === null) {
            return array('ok' => false, 'error' => 'invalid_date');
        }
        if ($end < $cur['effective_from']) {
            return array('ok' => false, 'error' => 'invalid_period');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE `ct_stakeholder_roles` SET effective_to = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'sii', $end, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Roles an entity holds on a given date.
     *
     * @return array<int,string>
     */
    public static function rolesAt($orgId, $entityRef, $date)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $entityRef = (int) $entityRef;
        $date = mysqli_real_escape_string($db, (string) $date);
        $res = mysqli_query($db, "SELECT DISTINCT role FROM ct_stakeholder_roles WHERE org_id=$orgId AND entity_ref=$entityRef AND effective_from <= '$date' AND (effective_to IS NULL OR effective_to >= '$date') ORDER BY role");
        $out = array();
        while ($res && ($r = mysqli_fetch_row($res))) {
            $out[] = (string) $r[0];
        }
        return $out;
    }

    /**
     * Entities holding a given role on a date.
     *
     * @return array<int,int> entity refs
     */
    public static function entitiesWithRole($orgId, $role, $date)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $role = mysqli_real_escape_string($db, (string) $role);
        $date = mysqli_real_escape_string($db, (string) $date);
        $res = mysqli_query($db, "SELECT DISTINCT entity_ref FROM ct_stakeholder_roles WHERE org_id=$orgId AND role='$role' AND effective_from <= '$date' AND (effective_to IS NULL OR effective_to >= '$date') ORDER BY entity_ref");
        $out = array();
        while ($res && ($r = mysqli_fetch_row($res))) {
            $out[] = (int) $r[0];
        }
        return $out;
    }

    /**
     * Full relationship history for an entity (newest first).
     *
     * @return array<int,array>
     */
    public static function historyForEntity($orgId, $entityRef)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $entityRef = (int) $entityRef;
        $res = mysqli_query($db, "SELECT id, role, relation_note, effective_from, effective_to FROM ct_stakeholder_roles WHERE org_id=$orgId AND entity_ref=$entityRef ORDER BY effective_from DESC, id DESC");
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
        $stmt = mysqli_prepare($db, "SELECT id, entity_ref, role, relation_note, effective_from, effective_to FROM ct_stakeholder_roles WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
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
