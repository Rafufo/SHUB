<?php
/*
 * CulturaETS — visura camerale extraction + versioned snapshots.
 * Each uploaded visura produces a versioned snapshot of the extracted fields, linked to the
 * source document version (raw file retained). The latest CONFIRMED snapshot is the default
 * view. Missing fields stay null (never invented).
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtDocument.php');
require_once(__DIR__ . '/CtTextExtraction.php');
require_once(__DIR__ . '/CtExtraction.php');
require_once(__DIR__ . '/CtOllamaClient.php');

class CtVisura
{
    const DOC_KEY = 'visura_camerale';
    const TYPE = 'VISURA_CAMERALE';

    /**
     * Ingest a visura: upload (raw retained), extract fields, create a snapshot.
     *
     * @param  int           $orgId
     * @param  string        $srcPath
     * @param  string        $filename
     * @param  string        $uploadedBy
     * @param  CtOllamaClient $ollama
     * @param  string|null   $textOverride Text to extract from (else extracted from the PDF)
     * @return array{ok:bool,error:?string,version_id:int,snapshot_id:int,data:?array}
     */
    public static function ingest($orgId, $srcPath, $filename, $uploadedBy, CtOllamaClient $ollama, $textOverride = null)
    {
        $up = CtDocument::upload($orgId, self::DOC_KEY, $srcPath, $filename, $uploadedBy, self::TYPE);
        if (!$up['ok']) {
            return array('ok' => false, 'error' => 'upload:' . $up['error'], 'version_id' => 0, 'snapshot_id' => 0, 'data' => null);
        }
        $versionId = (int) $up['version_id'];

        if ($textOverride !== null) {
            $text = $textOverride;
        } else {
            CtTextExtraction::process($orgId, $versionId);
            $text = self::versionText($versionId);
        }

        $ex = CtExtraction::extract(self::TYPE, $text, $ollama);
        if (!$ex['ok']) {
            return array('ok' => false, 'error' => 'extract:' . $ex['error'], 'version_id' => $versionId, 'snapshot_id' => 0, 'data' => null);
        }

        $snapId = self::createSnapshot($orgId, $versionId, $ex['data'], null, 0);
        return array('ok' => true, 'error' => null, 'version_id' => $versionId, 'snapshot_id' => $snapId, 'data' => $ex['data']);
    }

    /**
     * Create a versioned snapshot.
     *
     * @return int snapshot id
     */
    public static function createSnapshot($orgId, $versionId, $data, $confidence = null, $confirmed = 0)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $no = self::nextSnapshotNo($orgId);
        $json = json_encode($data);
        $confirmed = $confirmed ? 1 : 0;
        $svid = $versionId !== null ? (int) $versionId : null;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_visura_snapshots` (`org_id`,`source_document_version_id`,`snapshot_no`,`data`,`confidence`,`confirmed`,`created_at`) VALUES (?,?,?,?,?,?,NOW())");
        mysqli_stmt_bind_param($stmt, 'iiisdi', $orgId, $svid, $no, $json, $confidence, $confirmed);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
    }

    /**
     * Confirm a snapshot.
     *
     * @return bool
     */
    public static function confirm($snapshotId)
    {
        $db = CtDb::conn();
        $snapshotId = (int) $snapshotId;
        $stmt = mysqli_prepare($db, "UPDATE `ct_visura_snapshots` SET confirmed = 1 WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $snapshotId);
        return (bool) mysqli_stmt_execute($stmt);
    }

    /**
     * Latest confirmed snapshot (the default view), or null.
     *
     * @param  int $orgId
     * @return array|null
     */
    public static function latestConfirmed($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, snapshot_no, data, source_document_version_id, confirmed, created_at FROM `ct_visura_snapshots` WHERE org_id = ? AND confirmed = 1 ORDER BY snapshot_no DESC LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if ($row) {
            $row['data'] = $row['data'] ? json_decode($row['data'], true) : null;
        }
        return $row ?: null;
    }

    /**
     * All snapshots (versioned history), newest first.
     *
     * @param  int $orgId
     * @return array<int,array>
     */
    public static function snapshots($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, snapshot_no, confirmed, source_document_version_id, created_at FROM `ct_visura_snapshots` WHERE org_id = ? ORDER BY snapshot_no DESC");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @return int
     */
    private static function nextSnapshotNo($orgId)
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT COALESCE(MAX(snapshot_no),0)+1 FROM ct_visura_snapshots WHERE org_id = " . (int) $orgId);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 1;
    }

    /**
     * Concatenate extracted page text for a version.
     *
     * @return string
     */
    private static function versionText($versionId)
    {
        $db = CtDb::conn();
        $versionId = (int) $versionId;
        $res = mysqli_query($db, "SELECT text FROM ct_document_text WHERE version_id = $versionId ORDER BY page_no");
        $parts = array();
        while ($res && ($r = mysqli_fetch_row($res))) {
            $parts[] = $r[0];
        }
        return implode("\n", $parts);
    }
}
