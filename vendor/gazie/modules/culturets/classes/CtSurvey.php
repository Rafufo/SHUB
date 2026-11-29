<?php
/*
 * CulturaETS — surveys (PROJECT_IMPACT.md, SECURITY_PRIVACY.md).
 * Survey templates with typed questions; responses captured at a measurement MOMENT
 * (T0 baseline/pre, T1 immediate post, T2 follow-up) and optionally linked to a project/event.
 * Privacy-by-design: no identity fields are stored. A respondent may be linked across T0/T1/T2
 * only through an OPAQUE pseudonym (respondent_ref) which is always hashed here — the raw value
 * never reaches the database — so responses stay non-identifying.
 */
require_once(__DIR__ . '/CtDb.php');

class CtSurvey
{
    const QTYPES = array('LIKERT', 'NUMERIC', 'BOOLEAN', 'SINGLE_CHOICE', 'MULTI_CHOICE', 'TEXT');
    const MOMENTS = array('T0', 'T1', 'T2');

    /**
     * Create a survey template. Returns [ok,error,id].
     *
     * @param  int   $orgId
     * @param  array $data  title(required), description, anonymous(bool)
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function createTemplate($orgId, array $data)
    {
        $orgId = (int) $orgId;
        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        if ($title === '') {
            return self::err('missing_title');
        }
        $desc = isset($data['description']) && $data['description'] !== '' ? (string) $data['description'] : null;
        $anon = array_key_exists('anonymous', $data) ? ((int) (bool) $data['anonymous']) : 1;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_survey_templates` (`org_id`,`title`,`description`,`anonymous`,`created_at`) VALUES (?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'issi', $orgId, $title, $desc, $anon);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * Add a typed question to a template.
     *
     * @param  int   $orgId
     * @param  int   $templateId
     * @param  array $q  text(required), qtype(required), code, options(array for choice types), position
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function addQuestion($orgId, $templateId, array $q)
    {
        $orgId = (int) $orgId;
        $templateId = (int) $templateId;
        if (!self::templateExists($orgId, $templateId)) {
            return self::err('template_not_found');
        }
        $text = isset($q['text']) ? trim((string) $q['text']) : '';
        if ($text === '') {
            return self::err('missing_text');
        }
        $qtype = isset($q['qtype']) ? strtoupper((string) $q['qtype']) : '';
        if (!in_array($qtype, self::QTYPES, true)) {
            return self::err('invalid_qtype');
        }
        $options = null;
        if ($qtype === 'SINGLE_CHOICE' || $qtype === 'MULTI_CHOICE') {
            if (empty($q['options']) || !is_array($q['options'])) {
                return self::err('options_required');
            }
            $options = json_encode(array_values($q['options']));
        }
        $code = isset($q['code']) && $q['code'] !== '' ? (string) $q['code'] : null;
        $position = isset($q['position']) ? (int) $q['position'] : 0;
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_survey_questions` (`org_id`,`template_id`,`code`,`text`,`qtype`,`options`,`position`,`created_at`) VALUES (?,?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iissssi', $orgId, $templateId, $code, $text, $qtype, $options, $position);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * @return array<int,array>
     */
    public static function questions($orgId, $templateId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $templateId = (int) $templateId;
        $stmt = mysqli_prepare($db, "SELECT id, code, text, qtype, options, position FROM `ct_survey_questions` WHERE org_id = ? AND template_id = ? ORDER BY position, id");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $templateId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Submit a response at a given moment. Answers are validated per question type.
     *
     * @param  int   $orgId
     * @param  int   $templateId
     * @param  array $data   moment(required T0/T1/T2), project_id, event_id, respondent_ref(raw; hashed here),
     *                        answers => [question_id => value]
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function submitResponse($orgId, $templateId, array $data)
    {
        $orgId = (int) $orgId;
        $templateId = (int) $templateId;
        if (!self::templateExists($orgId, $templateId)) {
            return self::err('template_not_found');
        }
        $moment = isset($data['moment']) ? strtoupper((string) $data['moment']) : '';
        if (!in_array($moment, self::MOMENTS, true)) {
            return self::err('invalid_moment');
        }
        $questions = self::questions($orgId, $templateId);
        if (empty($questions)) {
            return self::err('no_questions');
        }
        $byId = array();
        foreach ($questions as $q) {
            $byId[(int) $q['id']] = $q;
        }
        $answers = isset($data['answers']) && is_array($data['answers']) ? $data['answers'] : array();
        // Validate every provided answer against its question type.
        $normalized = array();
        foreach ($answers as $qid => $val) {
            $qid = (int) $qid;
            if (!isset($byId[$qid])) {
                return self::err('unknown_question');
            }
            $n = self::normalizeAnswer($byId[$qid], $val);
            if ($n === false) {
                return self::err('invalid_answer');
            }
            $normalized[$qid] = $n;
        }

        // Privacy: never store a raw identifier — hash any respondent ref into an opaque token.
        $ref = null;
        if (isset($data['respondent_ref']) && $data['respondent_ref'] !== '') {
            $ref = hash('sha256', (string) $data['respondent_ref']);
        }
        $projectId = isset($data['project_id']) && $data['project_id'] !== '' ? (int) $data['project_id'] : null;
        $eventId = isset($data['event_id']) && $data['event_id'] !== '' ? (int) $data['event_id'] : null;

        $db = CtDb::conn();
        mysqli_begin_transaction($db);
        try {
            $stmt = mysqli_prepare($db, "INSERT INTO `ct_survey_responses` (`org_id`,`template_id`,`project_id`,`event_id`,`moment`,`respondent_ref`,`submitted_at`,`created_at`) VALUES (?,?,?,?,?,?,NOW(),NOW())");
            mysqli_stmt_bind_param($stmt, 'iiiiss', $orgId, $templateId, $projectId, $eventId, $moment, $ref);
            mysqli_stmt_execute($stmt);
            $respId = (int) mysqli_insert_id($db);
            $ins = mysqli_prepare($db, "INSERT INTO `ct_survey_answers` (`org_id`,`response_id`,`question_id`,`value_num`,`value_text`) VALUES (?,?,?,?,?)");
            foreach ($normalized as $qid => $n) {
                mysqli_stmt_bind_param($ins, 'iiids', $orgId, $respId, $qid, $n['num'], $n['text']);
                if (!mysqli_stmt_execute($ins)) {
                    throw new \RuntimeException('answer_failed');
                }
            }
            mysqli_commit($db);
            return array('ok' => true, 'error' => null, 'id' => $respId);
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return self::err('db_failed');
        }
    }

    /**
     * Responses for a template, optionally filtered by moment.
     *
     * @return array<int,array>
     */
    public static function responses($orgId, $templateId, $moment = null)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $templateId = (int) $templateId;
        if ($moment !== null) {
            $moment = strtoupper($moment);
            $stmt = mysqli_prepare($db, "SELECT id, moment, project_id, event_id, respondent_ref, submitted_at FROM `ct_survey_responses` WHERE org_id = ? AND template_id = ? AND moment = ? ORDER BY id");
            mysqli_stmt_bind_param($stmt, 'iis', $orgId, $templateId, $moment);
        } else {
            $stmt = mysqli_prepare($db, "SELECT id, moment, project_id, event_id, respondent_ref, submitted_at FROM `ct_survey_responses` WHERE org_id = ? AND template_id = ? ORDER BY id");
            mysqli_stmt_bind_param($stmt, 'ii', $orgId, $templateId);
        }
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Answers of a response (tenant-scoped).
     *
     * @return array<int,array>
     */
    public static function answers($orgId, $responseId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $responseId = (int) $responseId;
        $stmt = mysqli_prepare($db, "SELECT question_id, value_num, value_text FROM `ct_survey_answers` WHERE org_id = ? AND response_id = ? ORDER BY id");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $responseId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Validate + normalize an answer to {num:?float,text:?string} by question type.
     *
     * @param  array $q
     * @param  mixed $val
     * @return array|false
     */
    private static function normalizeAnswer(array $q, $val)
    {
        switch ($q['qtype']) {
            case 'LIKERT':
                if (!is_numeric($val)) {
                    return false;
                }
                $i = (int) $val;
                if ((string) $i !== (string) $val && !is_int($val) || $i < 1 || $i > 5) {
                    return false;
                }
                return array('num' => (float) $i, 'text' => null);
            case 'NUMERIC':
                if (!is_numeric($val)) {
                    return false;
                }
                return array('num' => (float) $val, 'text' => null);
            case 'BOOLEAN':
                if (is_bool($val)) {
                    return array('num' => $val ? 1.0 : 0.0, 'text' => null);
                }
                if ($val === 0 || $val === 1 || $val === '0' || $val === '1') {
                    return array('num' => (float) ((int) $val), 'text' => null);
                }
                return false;
            case 'SINGLE_CHOICE':
                $opts = self::opts($q);
                if (!in_array((string) $val, $opts, true)) {
                    return false;
                }
                return array('num' => null, 'text' => (string) $val);
            case 'MULTI_CHOICE':
                if (!is_array($val)) {
                    return false;
                }
                $opts = self::opts($q);
                foreach ($val as $v) {
                    if (!in_array((string) $v, $opts, true)) {
                        return false;
                    }
                }
                return array('num' => null, 'text' => json_encode(array_values($val)));
            case 'TEXT':
                return array('num' => null, 'text' => (string) $val);
        }
        return false;
    }

    /**
     * @return array<int,string>
     */
    private static function opts(array $q)
    {
        $o = isset($q['options']) && $q['options'] !== null ? json_decode($q['options'], true) : array();
        return is_array($o) ? array_map('strval', $o) : array();
    }

    /**
     * @return bool
     */
    private static function templateExists($orgId, $templateId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $templateId = (int) $templateId;
        $res = mysqli_query($db, "SELECT 1 FROM ct_survey_templates WHERE org_id = $orgId AND id = $templateId LIMIT 1");
        return (bool) ($res && mysqli_num_rows($res) > 0);
    }

    /**
     * @param  string $code
     * @return array
     */
    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
