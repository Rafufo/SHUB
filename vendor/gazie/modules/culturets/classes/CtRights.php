<?php
/*
 * CulturaETS — rights / licensing (MUSEUM_SPEC.md).
 * Records rights holder, license, validity dates, restrictions and a source document for an asset
 * or catalog record. Enforces a PUBLICATION GATE: an item may be published only if a rights record
 * valid on the date exists AND publication is not restricted (default-closed: no rights => no
 * publication). Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtRights
{
    const SUBJECT_TYPES = array('ASSET', 'RECORD');

    /**
     * Grant/record rights for a subject.
     *
     * @param  array $data  subject_type(required), subject_id(required), rights_holder(required),
     *                       license, valid_from, valid_to, restrictions(array), source_document_version_id
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function grant($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $type = isset($data['subject_type']) ? strtoupper((string) $data['subject_type']) : '';
        if (!in_array($type, self::SUBJECT_TYPES, true)) {
            return self::err('invalid_subject_type');
        }
        $subjectId = isset($data['subject_id']) ? (int) $data['subject_id'] : 0;
        if ($subjectId <= 0) {
            return self::err('invalid_subject_id');
        }
        $holder = isset($data['rights_holder']) ? trim((string) $data['rights_holder']) : '';
        if ($holder === '') {
            return self::err('missing_rights_holder');
        }
        $from = self::date($data, 'valid_from');
        $to = self::date($data, 'valid_to');
        if ($from === false || $to === false) {
            return self::err('invalid_date');
        }
        if ($from !== null && $to !== null && $to < $from) {
            return self::err('invalid_period');
        }
        $license = self::s($data, 'license');
        $restrictions = isset($data['restrictions']) && is_array($data['restrictions']) ? json_encode($data['restrictions']) : null;
        $doc = self::intOrNull($data, 'source_document_version_id');
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_rights` (`org_id`,`subject_type`,`subject_id`,`rights_holder`,`license`,`valid_from`,`valid_to`,`restrictions`,`source_document_version_id`,`created_at`) VALUES (?,?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'isisssssi', $orgId, $type, $subjectId, $holder, $license, $from, $to, $restrictions, $doc);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Publication gate: can the subject be published on the given date?
     * Default-closed: needs at least one rights record valid on the date, and no record that
     * explicitly restricts publication.
     *
     * @return array{allowed:bool,reason:string}
     */
    public static function canPublish($orgId, $subjectType, $subjectId, $onDate)
    {
        $records = self::validOn($orgId, $subjectType, $subjectId, $onDate);
        if (empty($records)) {
            return array('allowed' => false, 'reason' => 'no_valid_rights');
        }
        foreach ($records as $r) {
            $restr = $r['restrictions'] !== null ? json_decode($r['restrictions'], true) : array();
            if (is_array($restr) && array_key_exists('publication', $restr) && $restr['publication'] === false) {
                return array('allowed' => false, 'reason' => 'publication_restricted');
            }
        }
        return array('allowed' => true, 'reason' => 'ok');
    }

    /**
     * Rights records for a subject.
     *
     * @return array<int,array>
     */
    public static function rightsFor($orgId, $subjectType, $subjectId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $subjectType = mysqli_real_escape_string($db, strtoupper((string) $subjectType));
        $subjectId = (int) $subjectId;
        $res = mysqli_query($db, "SELECT id, rights_holder, license, valid_from, valid_to, restrictions, source_document_version_id FROM ct_rights WHERE org_id=$orgId AND subject_type='$subjectType' AND subject_id=$subjectId ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Rights records valid on a date for a subject.
     *
     * @return array<int,array>
     */
    private static function validOn($orgId, $subjectType, $subjectId, $onDate)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $subjectType = mysqli_real_escape_string($db, strtoupper((string) $subjectType));
        $subjectId = (int) $subjectId;
        $onDate = mysqli_real_escape_string($db, (string) $onDate);
        $res = mysqli_query($db, "SELECT id, restrictions FROM ct_rights WHERE org_id=$orgId AND subject_type='$subjectType' AND subject_id=$subjectId AND (valid_from IS NULL OR valid_from <= '$onDate') AND (valid_to IS NULL OR valid_to >= '$onDate')");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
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
