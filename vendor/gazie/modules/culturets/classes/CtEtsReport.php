<?php
/*
 * CulturaETS — ETS report wizard/calculation/freeze/export foundation (ETS_SPEC.md).
 * Calculates an ETS report by aggregating the GAzie ledger (read-only) per report line using the
 * validated account mapping; applicability is decided from rules/config; review issues (e.g.
 * unmapped accounts with activity) are surfaced; a computed report can be FROZEN into an immutable
 * snapshot. The ledger is never mutated (no writes to accounting tables).
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtEtsReporting.php');
require_once(__DIR__ . '/CtRegulatoryRule.php');

class CtEtsReport
{
    /**
     * Is a report schema applicable to the org context? Driven by a regulatory rule (if given)
     * or by explicit config (applicable flag). Never hardcoded thresholds.
     *
     * @param  array $config  ['rule_code'=>?, 'on_date'=>?, 'context'=>[], 'applicable'=>?bool]
     * @return array{applicable:bool,reason:?string,rule_version:?int}
     */
    public static function applicability(array $config)
    {
        if (isset($config['rule_code']) && $config['rule_code'] !== '') {
            $eval = CtRegulatoryRule::evaluate($config['rule_code'], isset($config['on_date']) ? $config['on_date'] : date('Y-m-d'), isset($config['context']) ? (array) $config['context'] : array());
            return array('applicable' => (bool) $eval['applies'], 'reason' => $eval['reason'], 'rule_version' => $eval['rule_version']);
        }
        if (array_key_exists('applicable', $config)) {
            return array('applicable' => (bool) $config['applicable'], 'reason' => 'config', 'rule_version' => null);
        }
        return array('applicable' => false, 'reason' => 'undetermined', 'rule_version' => null);
    }

    /**
     * Calculate the report from the ledger (read-only) + account mapping.
     *
     * @param  int           $orgId
     * @param  string        $schemaCode
     * @param  int           $schemaVersion
     * @param  string        $from      'Y-m-d'
     * @param  string        $to        'Y-m-d'
     * @param  callable      $ledgerRowSource  fn(int $orgId): array of [codcon,datreg,darave,import]
     * @return array{ok:bool,error:?string,lines:array,review_issues:array,unmapped_accounts:array}
     */
    public static function calculate($orgId, $schemaCode, $schemaVersion, $from, $to, callable $ledgerRowSource)
    {
        $orgId = (int) $orgId;
        $schema = CtEtsReporting::schema($schemaCode, $schemaVersion);
        if (!$schema) {
            return array('ok' => false, 'error' => 'schema_not_found', 'lines' => array(), 'review_issues' => array(), 'unmapped_accounts' => array());
        }
        $rows = (array) call_user_func($ledgerRowSource, $orgId);

        // Net movement per account within the period (read-only; ledger untouched).
        $netByAccount = array();
        foreach ($rows as $r) {
            $d = (string) $r['datreg'];
            if ($d < $from || $d > $to) {
                continue;
            }
            $acc = (int) $r['codcon'];
            $signed = (strtoupper(substr((string) $r['darave'], 0, 1)) === 'D' ? 1 : -1) * (float) $r['import'];
            if (!isset($netByAccount[$acc])) {
                $netByAccount[$acc] = 0.0;
            }
            $netByAccount[$acc] += $signed;
        }

        // Aggregate per report line via the mapping; flag unmapped accounts with activity.
        $lineSums = array();
        $unmapped = array();
        foreach ($netByAccount as $acc => $net) {
            $line = CtEtsReporting::lineFor($orgId, $schemaCode, $schemaVersion, $acc);
            if ($line === null) {
                if (abs($net) > 0.00001) {
                    $unmapped[] = $acc; // has activity but no mapping
                }
                continue;
            }
            if (!isset($lineSums[$line])) {
                $lineSums[$line] = 0.0;
            }
            $lineSums[$line] += $net;
        }

        $lines = array();
        foreach ($schema['lines'] as $l) {
            $lc = (string) $l['line_code'];
            $lines[] = array(
                'line_code' => $lc,
                'label' => isset($l['label']) ? $l['label'] : $lc,
                'section' => isset($l['section']) ? $l['section'] : null,
                'amount' => isset($lineSums[$lc]) ? round($lineSums[$lc], 2) : 0.0,
            );
        }

        $issues = array();
        sort($unmapped);
        if (!empty($unmapped)) {
            $issues[] = array('type' => 'unmapped_accounts', 'accounts' => $unmapped, 'message' => 'Conti con movimenti ma senza mappatura di bilancio');
        }
        return array('ok' => true, 'error' => null, 'lines' => $lines, 'review_issues' => $issues, 'unmapped_accounts' => $unmapped);
    }

    /**
     * Freeze a computed report into an immutable snapshot. No ledger write.
     *
     * @param  int    $orgId
     * @param  string $schemaCode
     * @param  int    $schemaVersion
     * @param  string $from
     * @param  string $to
     * @param  array  $computed  the result of calculate()
     * @return array{ok:bool,error:?string,id:int,checksum:?string}
     */
    public static function freeze($orgId, $schemaCode, $schemaVersion, $from, $to, array $computed)
    {
        if (empty($computed['ok'])) {
            return array('ok' => false, 'error' => 'not_calculable', 'id' => 0, 'checksum' => null);
        }
        if (!empty($computed['review_issues'])) {
            return array('ok' => false, 'error' => 'unresolved_review_issues', 'id' => 0, 'checksum' => null);
        }
        $payload = json_encode(array(
            'schema_code' => $schemaCode,
            'schema_version' => (int) $schemaVersion,
            'period' => array('from' => $from, 'to' => $to),
            'lines' => $computed['lines'],
            'generated_at' => date('c'),
        ));
        $checksum = hash('sha256', $payload);
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $schemaVersion = (int) $schemaVersion;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_ets_report_snapshots` (`org_id`,`schema_code`,`schema_version`,`period_from`,`period_to`,`computed_json`,`checksum`,`frozen_at`,`created_at`) VALUES (?,?,?,?,?,?,?,NOW(),NOW())");
        mysqli_stmt_bind_param($stmt, 'isissss', $orgId, $schemaCode, $schemaVersion, $from, $to, $payload, $checksum);
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed', 'id' => 0, 'checksum' => null);
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db), 'checksum' => $checksum);
    }

    /**
     * Export (read) a frozen snapshot's computed report.
     *
     * @return array|null
     */
    public static function export($orgId, $snapshotId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $snapshotId = (int) $snapshotId;
        $stmt = mysqli_prepare($db, "SELECT id, schema_code, schema_version, period_from, period_to, computed_json, checksum, frozen_at FROM `ct_ets_report_snapshots` WHERE org_id = ? AND id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $snapshotId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return null;
        }
        $row['computed'] = json_decode($row['computed_json'], true);
        return $row;
    }

    /**
     * @return array<int,array>
     */
    public static function snapshots($orgId, $schemaCode)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $schemaCode = mysqli_real_escape_string($db, (string) $schemaCode);
        $res = mysqli_query($db, "SELECT id, schema_version, period_from, period_to, checksum, frozen_at FROM ct_ets_report_snapshots WHERE org_id=$orgId AND schema_code='$schemaCode' ORDER BY id DESC");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }
}
