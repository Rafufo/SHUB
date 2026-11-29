<?php
/*
 * CulturaETS — per-organization RUNTS snapshots + change timeline (AI_OCR_RUNTS.md).
 * observe() reads the current RUNTS registry for the org's CF, records a snapshot
 * (status, section, repertoire, denomination, source publication date, retrieved_at,
 * raw row hash). Snapshots are retained by observation; the latest is current. When the
 * snapshot differs from the previous current one, per-field timeline events are generated
 * and the observation is audited.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtRuntsLookup.php');
require_once(__DIR__ . '/CtTimeline.php');
require_once(__DIR__ . '/CtAudit.php');

class CtRuntsSnapshot
{
    /** Fields compared to detect changes (snapshot column => timeline field name). */
    private static $tracked = array(
        'denomination' => 'runts_denomination',
        'section' => 'runts_section',
        'repertoire' => 'runts_repertoire',
        'status' => 'runts_status',
    );

    /**
     * Observe the current RUNTS registry for an organization and record a snapshot.
     *
     * @param  int         $orgId
     * @param  string      $cf
     * @param  string|null $actor
     * @return array{ok:bool,error:?string,snapshot_id:int,changed:array<int,string>,status:string}
     */
    public static function observe($orgId, $cf, $actor = null)
    {
        $orgId = (int) $orgId;
        $lk = CtRuntsLookup::byCf($cf);
        if ($lk['status'] !== 'unique') {
            // Nothing unambiguous to snapshot (not_found/ambiguous/invalid): no fabricated data.
            return array('ok' => false, 'error' => $lk['status'], 'snapshot_id' => 0, 'changed' => array(), 'status' => $lk['status']);
        }
        $p = $lk['proposal'];
        $src = $lk['source'] ?: array();
        $snap = array(
            'codice_fiscale' => $p['codice_fiscale'],
            'status' => null, // RUNTS registration status not present in the dataset columns (kept null, never invented)
            'section' => $p['sezione'],
            'repertoire' => $p['numero_repertorio'],
            'denomination' => $p['denominazione'],
            'source_publication_date' => isset($src['publication_date']) ? $src['publication_date'] : null,
            'retrieved_at' => isset($src['retrieved_at']) ? $src['retrieved_at'] : null,
        );
        $snap['raw_row_hash'] = hash('sha256', json_encode(array(
            $snap['codice_fiscale'], $snap['status'], $snap['section'],
            $snap['repertoire'], $snap['denomination'], $snap['source_publication_date'],
        )));

        $prev = self::current($orgId);
        $changed = self::diff($prev, $snap);

        $db = CtDb::conn();
        mysqli_begin_transaction($db);
        try {
            mysqli_query($db, "UPDATE ct_runts_snapshots SET is_current = 0 WHERE org_id = " . $orgId . " AND is_current = 1");
            $stmt = mysqli_prepare($db, "INSERT INTO `ct_runts_snapshots` (`org_id`,`codice_fiscale`,`status`,`section`,`repertoire`,`denomination`,`source_publication_date`,`retrieved_at`,`raw_row_hash`,`is_current`,`observed_at`) VALUES (?,?,?,?,?,?,?,?,?,1,NOW())");
            mysqli_stmt_bind_param(
                $stmt,
                'issssssss',
                $orgId,
                $snap['codice_fiscale'],
                $snap['status'],
                $snap['section'],
                $snap['repertoire'],
                $snap['denomination'],
                $snap['source_publication_date'],
                $snap['retrieved_at'],
                $snap['raw_row_hash']
            );
            if (!mysqli_stmt_execute($stmt)) {
                throw new \RuntimeException('insert_failed');
            }
            $id = (int) mysqli_insert_id($db);
            mysqli_commit($db);
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return array('ok' => false, 'error' => 'db_failed', 'snapshot_id' => 0, 'changed' => array(), 'status' => 'error');
        }

        // Timeline events only for actual changes (first observation counts every present field).
        foreach ($changed as $field) {
            $old = $prev ? $prev[$field] : null;
            CtTimeline::recordFactChange($orgId, self::$tracked[$field], $old, $snap[$field], 'runts', null, $actor);
        }
        // Every observation is audited; the payload records what changed.
        CtAudit::log($orgId, $actor, 'runts.snapshot', 'runts_snapshot', $id, $prev ? self::pick($prev) : null, self::pick($snap), 'runts');

        return array('ok' => true, 'error' => null, 'snapshot_id' => $id, 'changed' => $changed, 'status' => empty($changed) ? 'unchanged' : 'changed');
    }

    /**
     * Current (latest) snapshot for an organization, or null.
     *
     * @param  int $orgId
     * @return array|null
     */
    public static function current($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, codice_fiscale, status, section, repertoire, denomination, source_publication_date, retrieved_at, raw_row_hash, observed_at FROM ct_runts_snapshots WHERE org_id = " . $orgId . " AND is_current = 1 ORDER BY id DESC LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Snapshot history for an organization, newest first.
     *
     * @param  int $orgId
     * @return array<int,array>
     */
    public static function history($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT id, codice_fiscale, status, section, repertoire, denomination, source_publication_date, retrieved_at, raw_row_hash, is_current, observed_at FROM ct_runts_snapshots WHERE org_id = " . $orgId . " ORDER BY id DESC");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @param  int $orgId
     * @return int
     */
    public static function count($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $res = mysqli_query($db, "SELECT COUNT(*) FROM ct_runts_snapshots WHERE org_id = " . $orgId);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }

    /**
     * Tracked fields that differ between the previous current snapshot and the new one.
     *
     * @param  array|null $prev
     * @param  array      $new
     * @return array<int,string>
     */
    private static function diff($prev, array $new)
    {
        $changed = array();
        foreach (self::$tracked as $field => $_tlField) {
            $old = $prev !== null ? (isset($prev[$field]) ? $prev[$field] : null) : null;
            $newV = isset($new[$field]) ? $new[$field] : null;
            if ($prev === null) {
                // First observation: record fields that carry a value.
                if ($newV !== null && $newV !== '') {
                    $changed[] = $field;
                }
            } elseif ((string) $old !== (string) $newV) {
                $changed[] = $field;
            }
        }
        return $changed;
    }

    /**
     * @param  array $s
     * @return array
     */
    private static function pick(array $s)
    {
        return array(
            'status' => isset($s['status']) ? $s['status'] : null,
            'section' => isset($s['section']) ? $s['section'] : null,
            'repertoire' => isset($s['repertoire']) ? $s['repertoire'] : null,
            'denomination' => isset($s['denomination']) ? $s['denomination'] : null,
            'source_publication_date' => isset($s['source_publication_date']) ? $s['source_publication_date'] : null,
        );
    }
}
