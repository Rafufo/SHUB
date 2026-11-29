<?php
/*
 * CulturaETS — transparency / social-reporting data foundation (ETS_SPEC.md).
 * Curates a set of data items the organization can selectively mark as publishable. Privacy is
 * enforced: an item flagged as containing personal data can never be published, and the publishable
 * projection excludes such items. An optional AI draft narrative is stored ONLY when it was actually
 * generated/used (ai_generated flag) and is never fabricated automatically. Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');

class CtTransparency
{
    /**
     * Create/update a transparency item.
     *
     * @param  int    $orgId
     * @param  string $section
     * @param  string $itemKey
     * @param  array  $data  label, value, publishable(bool), contains_pii(bool), updated_by
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function upsertItem($orgId, $section, $itemKey, array $data)
    {
        $orgId = (int) $orgId;
        $section = trim((string) $section);
        $itemKey = trim((string) $itemKey);
        if ($section === '' || $itemKey === '') {
            return self::err('missing_key');
        }
        $containsPii = array_key_exists('contains_pii', $data) ? (int) (bool) $data['contains_pii'] : 0;
        $publishable = array_key_exists('publishable', $data) ? (int) (bool) $data['publishable'] : 0;
        if ($publishable === 1 && $containsPii === 1) {
            return self::err('pii_not_publishable'); // privacy: cannot publish personal data
        }
        $label = isset($data['label']) && $data['label'] !== '' ? (string) $data['label'] : null;
        $value = array_key_exists('value', $data) ? json_encode($data['value']) : null;
        $by = isset($data['updated_by']) && $data['updated_by'] !== '' ? (string) $data['updated_by'] : null;

        $db = CtDb::conn();
        // types: org_id(i) section(s) item_key(s) label(s) value_json(s) publishable(i) contains_pii(i) updated_by(s)
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_transparency_items` (`org_id`,`section`,`item_key`,`label`,`value_json`,`publishable`,`contains_pii`,`updated_by`,`created_at`)
            VALUES (?,?,?,?,?,?,?,?,NOW())
            ON DUPLICATE KEY UPDATE label=VALUES(label), value_json=VALUES(value_json), publishable=VALUES(publishable), contains_pii=VALUES(contains_pii), updated_by=VALUES(updated_by)");
        mysqli_stmt_bind_param($stmt, 'issssiis', $orgId, $section, $itemKey, $label, $value, $publishable, $containsPii, $by);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed');
        }
        $id = (int) mysqli_insert_id($db);
        if ($id === 0) {
            $id = (int) self::itemId($orgId, $section, $itemKey);
        }
        return array('ok' => true, 'error' => null, 'id' => $id);
    }

    /**
     * Toggle publishability of an item (blocked for PII items).
     *
     * @return array{ok:bool,error:?string}
     */
    public static function setPublishable($orgId, $id, $publishable)
    {
        $item = self::find($orgId, $id);
        if (!$item) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $flag = (int) (bool) $publishable;
        if ($flag === 1 && (int) $item['contains_pii'] === 1) {
            return array('ok' => false, 'error' => 'pii_not_publishable');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        $stmt = mysqli_prepare($db, "UPDATE ct_transparency_items SET publishable = ? WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'iii', $flag, $orgId, $id);
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Store an AI draft narrative for an item — only when actually generated/used.
     * Passing an empty text (or $used=false) clears the draft. Never fabricated automatically.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function setAiDraft($orgId, $id, $text, $used = true)
    {
        if (!self::find($orgId, $id)) {
            return array('ok' => false, 'error' => 'not_found');
        }
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $id = (int) $id;
        if (!$used || $text === null || trim((string) $text) === '') {
            $stmt = mysqli_prepare($db, "UPDATE ct_transparency_items SET ai_draft = NULL, ai_generated = 0 WHERE org_id = ? AND id = ?");
            mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        } else {
            $t = (string) $text;
            $stmt = mysqli_prepare($db, "UPDATE ct_transparency_items SET ai_draft = ?, ai_generated = 1 WHERE org_id = ? AND id = ?");
            mysqli_stmt_bind_param($stmt, 'sii', $t, $orgId, $id);
        }
        return mysqli_stmt_execute($stmt) ? array('ok' => true, 'error' => null) : array('ok' => false, 'error' => 'db_failed');
    }

    /**
     * Publishable projection: only items marked publishable AND not containing PII.
     * ai_draft is included only when it was generated (ai_generated=1).
     *
     * @return array<int,array>
     */
    public static function publishableData($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, section, item_key, label, value_json, ai_draft, ai_generated FROM ct_transparency_items WHERE org_id = $orgId AND publishable = 1 AND contains_pii = 0 ORDER BY section, item_key");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = array(
                'section' => $r['section'],
                'item_key' => $r['item_key'],
                'label' => $r['label'],
                'value' => $r['value_json'] !== null ? json_decode($r['value_json'], true) : null,
                'ai_draft' => ((int) $r['ai_generated'] === 1) ? $r['ai_draft'] : null,
            );
        }
        return $out;
    }

    /**
     * @return array<int,array>
     */
    public static function items($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, section, item_key, label, publishable, contains_pii, ai_generated FROM ct_transparency_items WHERE org_id = $orgId ORDER BY section, item_key");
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
        $stmt = mysqli_prepare($db, "SELECT id, section, item_key, label, value_json, publishable, contains_pii, ai_draft, ai_generated FROM ct_transparency_items WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    private static function itemId($orgId, $section, $itemKey)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $section = mysqli_real_escape_string($db, (string) $section);
        $itemKey = mysqli_real_escape_string($db, (string) $itemKey);
        $res = mysqli_query($db, "SELECT id FROM ct_transparency_items WHERE org_id=$orgId AND section='$section' AND item_key='$itemKey' LIMIT 1");
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'id' => 0);
    }
}
