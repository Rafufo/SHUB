<?php
/*
 * CulturaETS — library bibliographic core (LIBRARY_SPEC.md).
 * Gated by the BIBLIOTECA entitlement. Bibliographic records carry identifiers (ISBN/ISSN, format
 * validated) and authors; authors reuse an existing anagrafica (author_ref) where available or hold
 * a standalone name (authority foundation). Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtEntitlement.php');

class CtLibrary
{
    const RECORD_TYPES = array('BOOK', 'PERIODICAL', 'MANUSCRIPT', 'AUDIOVISUAL', 'MAP', 'OTHER');
    const AUTHOR_ROLES = array('AUTHOR', 'EDITOR', 'TRANSLATOR', 'CONTRIBUTOR');

    /**
     * @param  int $orgId
     * @return bool
     */
    public static function isEnabled($orgId)
    {
        return CtEntitlement::has((int) $orgId, 'BIBLIOTECA');
    }

    /**
     * @param  array $data  title(required), subtitle, record_type, language, publisher, pub_year, isbn, issn
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createRecord($orgId, array $data)
    {
        $orgId = (int) $orgId;
        if (!self::isEnabled($orgId)) {
            return self::err('not_entitled');
        }
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return self::err('missing_title');
        }
        $type = isset($data['record_type']) ? strtoupper((string) $data['record_type']) : 'BOOK';
        if (!in_array($type, self::RECORD_TYPES, true)) {
            return self::err('invalid_record_type');
        }
        $isbn = self::normalizeIsbn($data);
        if ($isbn === false) {
            return self::err('invalid_isbn');
        }
        $issn = self::normalizeIssn($data);
        if ($issn === false) {
            return self::err('invalid_issn');
        }
        $year = null;
        if (isset($data['pub_year']) && $data['pub_year'] !== '') {
            if (!is_numeric($data['pub_year']) || (int) $data['pub_year'] < 0 || (int) $data['pub_year'] > 2100) {
                return self::err('invalid_year');
            }
            $year = (int) $data['pub_year'];
        }
        $subtitle = self::s($data, 'subtitle');
        $language = self::s($data, 'language');
        $publisher = self::s($data, 'publisher');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_biblio_records` (`org_id`,`title`,`subtitle`,`record_type`,`language`,`publisher`,`pub_year`,`isbn`,`issn`,`created_at`) VALUES (?,?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'isssssiss', $orgId, $title, $subtitle, $type, $language, $publisher, $year, $isbn, $issn);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Add an author to a record (reuse anagrafica via author_ref, or standalone name).
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function addAuthor($orgId, $recordId, array $data)
    {
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        if (!self::recordExists($orgId, $recordId)) {
            return self::err('record_not_found');
        }
        $ref = self::intOrNull($data, 'author_ref');
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ($ref === null && $name === '') {
            return self::err('need_ref_or_name');
        }
        $role = isset($data['role']) ? strtoupper((string) $data['role']) : 'AUTHOR';
        if (!in_array($role, self::AUTHOR_ROLES, true)) {
            return self::err('invalid_role');
        }
        $storeName = ($ref !== null) ? null : $name; // reuse contact: no duplicate name
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_biblio_authors` (`org_id`,`record_id`,`author_ref`,`name`,`role`,`created_at`) VALUES (?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiiss', $orgId, $recordId, $ref, $storeName, $role);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * @return array<int,array>
     */
    public static function authors($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $res = mysqli_query($db, "SELECT id, author_ref, name, role FROM ct_biblio_authors WHERE org_id=$orgId AND record_id=$recordId ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return array|null
     */
    public static function listForOrg($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, title, record_type, publisher, pub_year, isbn FROM ct_biblio_records WHERE org_id=" . $orgId . " ORDER BY id DESC");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    public static function findRecord($orgId, $id)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "SELECT id, title, subtitle, record_type, language, publisher, pub_year, isbn, issn FROM ct_biblio_records WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Find a record by ISBN (normalized).
     *
     * @return array|null
     */
    public static function findByIsbn($orgId, $isbn)
    {
        $norm = self::normalizeIsbn(array('isbn' => $isbn));
        if ($norm === false || $norm === null) {
            return null;
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $norm = mysqli_real_escape_string($db, $norm);
        $res = mysqli_query($db, "SELECT id, title, isbn FROM ct_biblio_records WHERE org_id=$orgId AND isbn='$norm' LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    // ---- helpers ------------------------------------------------------

    /**
     * @return string|null|false  normalized ISBN (digits, X allowed as last of ISBN-10), null if absent, false invalid
     */
    private static function normalizeIsbn(array $data)
    {
        if (!isset($data['isbn']) || trim((string) $data['isbn']) === '') {
            return null;
        }
        $raw = strtoupper(preg_replace('/[\s-]/', '', (string) $data['isbn']));
        if (strlen($raw) === 13 && ctype_digit($raw)) {
            return $raw;
        }
        if (strlen($raw) === 10 && preg_match('/^\d{9}[\dX]$/', $raw)) {
            return $raw;
        }
        return false;
    }

    /**
     * @return string|null|false  normalized ISSN 'NNNN-NNNC'
     */
    private static function normalizeIssn(array $data)
    {
        if (!isset($data['issn']) || trim((string) $data['issn']) === '') {
            return null;
        }
        $raw = strtoupper(preg_replace('/[\s-]/', '', (string) $data['issn']));
        if (preg_match('/^\d{7}[\dX]$/', $raw)) {
            return substr($raw, 0, 4) . '-' . substr($raw, 4);
        }
        return false;
    }

    private static function recordExists($orgId, $recordId)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_biblio_records WHERE org_id=" . (int) $orgId . " AND id=" . (int) $recordId . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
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
