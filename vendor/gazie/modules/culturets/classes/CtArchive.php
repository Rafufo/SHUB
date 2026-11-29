<?php
/*
 * CulturaETS — archival hierarchy (ARCHIVE_SPEC.md): fonds -> series -> subseries -> file -> item.
 * Self-referential, tenant-scoped. A node's parent must be a strictly higher level; fonds are roots.
 * Re-parenting prevents cycles. Each node carries a visibility field.
 */
require_once(__DIR__ . '/CtDb.php');

class CtArchive
{
    /** Level ranks (lower = higher in the hierarchy). */
    const LEVELS = array('FONDS' => 1, 'SERIES' => 2, 'SUBSERIES' => 3, 'FILE' => 4, 'ITEM' => 5);
    const VISIBILITIES = array('PUBLIC', 'INTERNAL', 'RESTRICTED');

    /**
     * @param  array $data  level(required), title(required), code, parent_id, visibility
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createNode($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $level = isset($data['level']) ? strtoupper((string) $data['level']) : '';
        if (!isset(self::LEVELS[$level])) {
            return self::err('invalid_level');
        }
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return self::err('missing_title');
        }
        $visibility = isset($data['visibility']) ? strtoupper((string) $data['visibility']) : 'INTERNAL';
        if (!in_array($visibility, self::VISIBILITIES, true)) {
            return self::err('invalid_visibility');
        }
        $parentId = self::intOrNull($data, 'parent_id');
        if ($level === 'FONDS') {
            if ($parentId !== null) {
                return self::err('fonds_must_be_root');
            }
        } else {
            if ($parentId === null) {
                return self::err('parent_required');
            }
            $parent = self::find($orgId, $parentId);
            if (!$parent) {
                return self::err('parent_not_found');
            }
            if (self::LEVELS[$parent['level']] >= self::LEVELS[$level]) {
                return self::err('invalid_parent_level'); // parent must be strictly higher
            }
        }
        $code = self::s($data, 'code');
        $dateStart = self::date($data, 'date_start');
        $dateEnd = self::date($data, 'date_end');
        if ($dateStart === false || $dateEnd === false) {
            return self::err('invalid_date');
        }
        if ($dateStart !== null && $dateEnd !== null && $dateEnd < $dateStart) {
            return self::err('invalid_period');
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_archival_nodes` (`org_id`,`parent_id`,`level`,`code`,`title`,`date_start`,`date_end`,`visibility`,`created_at`) VALUES (?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iissssss', $orgId, $parentId, $level, $code, $title, $dateStart, $dateEnd, $visibility);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Re-parent a node (cycle-safe + level-consistent).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function moveNode($orgId, $id, $newParentId)
    {
        $node = self::find($orgId, $id);
        if (!$node) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $newParentId = ($newParentId === null || $newParentId === '') ? null : (int) $newParentId;
        if ($node['level'] === 'FONDS') {
            return array('ok' => false, 'error' => 'fonds_must_be_root');
        }
        if ($newParentId === null) {
            return array('ok' => false, 'error' => 'parent_required');
        }
        if ($newParentId === (int) $id) {
            return array('ok' => false, 'error' => 'cycle');
        }
        $parent = self::find($orgId, $newParentId);
        if (!$parent) {
            return array('ok' => false, 'error' => 'parent_not_found');
        }
        if (self::LEVELS[$parent['level']] >= self::LEVELS[$node['level']]) {
            return array('ok' => false, 'error' => 'invalid_parent_level');
        }
        // Cycle prevention: the new parent must not be a descendant of $id.
        if (self::isDescendant($orgId, (int) $id, $newParentId)) {
            return array('ok' => false, 'error' => 'cycle');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE ct_archival_nodes SET parent_id=? WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'iii', $newParentId, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * @return array<int,array>
     */
    public static function children($orgId, $parentId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $pid = ($parentId === null) ? 'IS NULL' : '= ' . (int) $parentId;
        $res = mysqli_query($db, "SELECT id, level, code, title, visibility FROM ct_archival_nodes WHERE org_id=$orgId AND parent_id $pid ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Ancestor path (root first) of a node.
     *
     * @return array<int,array>
     */
    public static function path($orgId, $id)
    {
        $chain = array();
        $cur = self::find($orgId, $id);
        $guard = 0;
        while ($cur && $guard++ < 100) {
            array_unshift($chain, $cur);
            if ($cur['parent_id'] === null) {
                break;
            }
            $cur = self::find($orgId, (int) $cur['parent_id']);
        }
        return $chain;
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, parent_id, level, code, title, visibility FROM ct_archival_nodes WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Is $candidate a descendant of $ancestorId (or equal)?
     *
     * @return bool
     */
    private static function isDescendant($orgId, $ancestorId, $candidateId)
    {
        $cur = self::find($orgId, $candidateId);
        $guard = 0;
        while ($cur && $guard++ < 1000) {
            if ((int) $cur['id'] === (int) $ancestorId) {
                return true;
            }
            if ($cur['parent_id'] === null) {
                return false;
            }
            $cur = self::find($orgId, (int) $cur['parent_id']);
        }
        return false;
    }

    private static function intOrNull(array $data, $key)
    {
        return (isset($data[$key]) && $data[$key] !== '' && $data[$key] !== null) ? (int) $data[$key] : null;
    }

    private static function s(array $data, $key)
    {
        return (isset($data[$key]) && $data[$key] !== '') ? (string) $data[$key] : null;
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
