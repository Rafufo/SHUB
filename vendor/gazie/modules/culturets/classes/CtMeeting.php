<?php
/*
 * CulturaETS — governance meetings, attendance, proxies, resolutions and minutes (ETS_SPEC.md).
 * Workflow: schedule a meeting for a body -> record attendance/proxies -> register resolutions
 * with votes (outcome computed) -> close the meeting attaching a minutes document. Mutations
 * require the governance.manage permission (tenant-scoped); reads require governance.view.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtPermission.php');
require_once(__DIR__ . '/CtAudit.php');

class CtMeeting
{
    const STATUSES = array('SCHEDULED', 'HELD', 'CLOSED');

    /**
     * Schedule a meeting for a governance body. Requires governance.manage.
     *
     * @param  int    $orgId
     * @param  string $user
     * @param  array  $data  body_id(required), title(required), meeting_date(required)
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function schedule($orgId, $user, array $data)
    {
        $orgId = (int) $orgId;
        if (!self::canManage($orgId, $user)) {
            return self::err('forbidden');
        }
        $bodyId = isset($data['body_id']) ? (int) $data['body_id'] : 0;
        if (!self::bodyExists($orgId, $bodyId)) {
            return self::err('body_not_found');
        }
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return self::err('missing_title');
        }
        $date = self::date($data, 'meeting_date');
        if ($date === false || $date === null) {
            return self::err('invalid_date');
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_gov_meetings` (`org_id`,`body_id`,`title`,`meeting_date`,`status`,`created_at`) VALUES (?,?,?,?, 'SCHEDULED', NOW())");
        mysqli_stmt_bind_param($stmt, 'iiss', $orgId, $bodyId, $title, $date);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        $id = (int) mysqli_insert_id($db);
        CtAudit::log($orgId, $user, 'governance.meeting_schedule', 'gov_meeting', $id, null, array('body_id' => $bodyId, 'date' => $date), 'governance');
        return array('ok' => true, 'error' => null, 'id' => $id);
    }

    /**
     * Record attendance (optionally a proxy to another person). Requires governance.manage.
     *
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function recordAttendance($orgId, $user, $meetingId, array $data)
    {
        $orgId = (int) $orgId;
        if (!self::canManage($orgId, $user)) {
            return self::err('forbidden');
        }
        if (!self::meetingOpen($orgId, $meetingId)) {
            return self::err('meeting_not_open');
        }
        $person = isset($data['person_name']) ? trim((string) $data['person_name']) : '';
        if ($person === '') {
            return self::err('missing_person');
        }
        $present = array_key_exists('present', $data) ? (int) (bool) $data['present'] : 1;
        $proxyTo = isset($data['proxy_to']) && $data['proxy_to'] !== '' ? (string) $data['proxy_to'] : null;
        if ($proxyTo !== null && $present === 1) {
            return self::err('present_cannot_delegate'); // a present member does not delegate a proxy
        }
        $db = CtDb::conn();
        $meetingId = (int) $meetingId;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_gov_attendance` (`org_id`,`meeting_id`,`person_name`,`present`,`proxy_to`,`created_at`) VALUES (?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iisis', $orgId, $meetingId, $person, $present, $proxyTo);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Register a resolution with vote counts; outcome is computed (simple majority). Manage perm.
     *
     * @return array{ok:bool,error:?string,id:int,outcome:?string}
     */
    public static function addResolution($orgId, $user, $meetingId, array $data)
    {
        $orgId = (int) $orgId;
        if (!self::canManage($orgId, $user)) {
            return array('ok' => false, 'error' => 'forbidden', 'id' => 0, 'outcome' => null);
        }
        if (!self::meetingOpen($orgId, $meetingId)) {
            return array('ok' => false, 'error' => 'meeting_not_open', 'id' => 0, 'outcome' => null);
        }
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return array('ok' => false, 'error' => 'missing_title', 'id' => 0, 'outcome' => null);
        }
        foreach (array('votes_for', 'votes_against', 'votes_abstain') as $k) {
            if (isset($data[$k]) && (!is_numeric($data[$k]) || (int) $data[$k] < 0)) {
                return array('ok' => false, 'error' => 'invalid_votes', 'id' => 0, 'outcome' => null);
            }
        }
        $for = isset($data['votes_for']) ? (int) $data['votes_for'] : 0;
        $against = isset($data['votes_against']) ? (int) $data['votes_against'] : 0;
        $abstain = isset($data['votes_abstain']) ? (int) $data['votes_abstain'] : 0;
        $outcome = $for > $against ? 'APPROVED' : 'REJECTED';
        $text = isset($data['text']) && $data['text'] !== '' ? (string) $data['text'] : null;
        $db = CtDb::conn();
        $meetingId = (int) $meetingId;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_gov_resolutions` (`org_id`,`meeting_id`,`title`,`text`,`votes_for`,`votes_against`,`votes_abstain`,`outcome`,`created_at`) VALUES (?,?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iissiiis', $orgId, $meetingId, $title, $text, $for, $against, $abstain, $outcome);
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed', 'id' => 0, 'outcome' => null);
        }
        $id = (int) mysqli_insert_id($db);
        CtAudit::log($orgId, $user, 'governance.resolution', 'gov_resolution', $id, null, array('outcome' => $outcome, 'for' => $for, 'against' => $against), 'governance');
        return array('ok' => true, 'error' => null, 'id' => $id, 'outcome' => $outcome);
    }

    /**
     * Close a meeting, attaching the minutes document (required). Requires governance.manage.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function close($orgId, $user, $meetingId, $minutesDocumentVersionId)
    {
        $orgId = (int) $orgId;
        if (!self::canManage($orgId, $user)) {
            return array('ok' => false, 'error' => 'forbidden');
        }
        $m = self::find($orgId, $meetingId);
        if (!$m) {
            return array('ok' => false, 'error' => 'not_found');
        }
        if ($m['status'] === 'CLOSED') {
            return array('ok' => false, 'error' => 'already_closed');
        }
        $doc = (int) $minutesDocumentVersionId;
        if ($doc <= 0) {
            return array('ok' => false, 'error' => 'minutes_required'); // closing needs the minutes document
        }
        $db = CtDb::conn();
        $meetingId = (int) $meetingId;
        $stmt = mysqli_prepare($db, "UPDATE `ct_gov_meetings` SET status = 'CLOSED', minutes_document_version_id = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'iii', $doc, $orgId, $meetingId);
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed');
        }
        CtAudit::log($orgId, $user, 'governance.meeting_close', 'gov_meeting', $meetingId, null, array('minutes_document_version_id' => $doc), 'governance');
        return array('ok' => true, 'error' => null);
    }

    /**
     * @return array|null
     */
    public static function find($orgId, $meetingId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $meetingId = (int) $meetingId;
        $stmt = mysqli_prepare($db, "SELECT id, body_id, title, meeting_date, status, minutes_document_version_id FROM `ct_gov_meetings` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $meetingId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * @return array<int,array>
     */
    public static function attendance($orgId, $user, $meetingId)
    {
        if (!CtPermission::can((int) $orgId, $user, 'governance.view') && !self::canManage($orgId, $user)) {
            return array();
        }
        return self::rows('ct_gov_attendance', "org_id = " . (int) $orgId . " AND meeting_id = " . (int) $meetingId, 'id, person_name, present, proxy_to');
    }

    /**
     * @return array<int,array>
     */
    public static function resolutions($orgId, $user, $meetingId)
    {
        if (!CtPermission::can((int) $orgId, $user, 'governance.view') && !self::canManage($orgId, $user)) {
            return array();
        }
        return self::rows('ct_gov_resolutions', "org_id = " . (int) $orgId . " AND meeting_id = " . (int) $meetingId, 'id, title, votes_for, votes_against, votes_abstain, outcome');
    }

    /**
     * Count of effective voters present: physically present + valid proxies received.
     *
     * @return int
     */
    public static function effectiveVoters($orgId, $meetingId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $meetingId = (int) $meetingId;
        $present = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_gov_attendance WHERE org_id=$orgId AND meeting_id=$meetingId AND present=1"))[0];
        $proxies = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_gov_attendance WHERE org_id=$orgId AND meeting_id=$meetingId AND present=0 AND proxy_to IS NOT NULL"))[0];
        return (int) $present + (int) $proxies;
    }

    // ---- helpers ------------------------------------------------------

    private static function canManage($orgId, $user)
    {
        return CtPermission::can((int) $orgId, $user, 'governance.manage');
    }

    private static function bodyExists($orgId, $bodyId)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT 1 FROM ct_gov_bodies WHERE org_id=" . (int) $orgId . " AND id=" . (int) $bodyId . " LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }

    private static function meetingOpen($orgId, $meetingId)
    {
        $m = self::find($orgId, $meetingId);
        return $m && $m['status'] !== 'CLOSED';
    }

    private static function rows($table, $where, $cols)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT $cols FROM `$table` WHERE $where ORDER BY id");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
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
