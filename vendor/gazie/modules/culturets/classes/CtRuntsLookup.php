<?php
/*
 * CulturaETS — RUNTS lookup by codice fiscale (AI_OCR_RUNTS.md, PRODUCT_SPEC.md).
 * Used by onboarding and the organization profile. Normalizes the CF, searches the CURRENT
 * RUNTS registry and reports:
 *   - not_found  -> "non trovato nel dataset corrente"
 *   - unique     -> proposes the ente data (proposal is NOT committed; the user confirms)
 *   - ambiguous  -> multiple matches, requires review
 * The dataset source publication date / retrieved_at is always returned so the UI can show it.
 * This class only READS; it never writes to profile/facts (no silent commit).
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtRuntsRegistry.php');
require_once(__DIR__ . '/CtRuntsDownloader.php');

class CtRuntsLookup
{
    /**
     * Look up an organization in the current RUNTS registry by codice fiscale.
     *
     * @param  string $cf
     * @return array{
     *   status:string, cf:string, count:int,
     *   matches:array<int,array>, proposal:?array, source:?array
     * }
     */
    public static function byCf($cf)
    {
        $norm = self::normalize($cf);
        if ($norm === '') {
            return self::result('invalid_cf', '', array());
        }
        $matches = CtRuntsRegistry::lookup($norm);
        if (empty($matches)) {
            return self::result('not_found', $norm, array());
        }
        if (count($matches) > 1) {
            // Ambiguous: requires human review; nothing is proposed automatically.
            return self::result('ambiguous', $norm, $matches);
        }
        return self::result('unique', $norm, $matches);
    }

    /**
     * Normalize a codice fiscale (strip separators/whitespace, uppercase).
     *
     * @param  string $cf
     * @return string
     */
    public static function normalize($cf)
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $cf));
    }

    /**
     * Build a proposal payload from a single registry row (fields to prefill, not committed).
     *
     * @param  array $row
     * @return array
     */
    private static function proposalFrom(array $row)
    {
        return array(
            'codice_fiscale' => isset($row['codice_fiscale']) ? $row['codice_fiscale'] : null,
            'denominazione' => isset($row['denominazione']) ? $row['denominazione'] : null,
            'sezione' => isset($row['sezione']) ? $row['sezione'] : null,
            'numero_repertorio' => isset($row['numero_repertorio']) ? $row['numero_repertorio'] : null,
            'data_iscrizione' => isset($row['data_iscrizione']) ? $row['data_iscrizione'] : null,
        );
    }

    /**
     * Source metadata of the current dataset (publication date / retrieved_at / checksum),
     * so the UI can show how fresh the RUNTS data is.
     *
     * @param  array<int,array> $matches
     * @return array|null
     */
    private static function source(array $matches)
    {
        $checksum = null;
        foreach ($matches as $m) {
            if (!empty($m['dataset_checksum'])) {
                $checksum = $m['dataset_checksum'];
                break;
            }
        }
        $db = CtDb::conn();
        if ($checksum !== null) {
            $stmt = mysqli_prepare($db, "SELECT publication_date, retrieved_at, checksum FROM `ct_runts_datasets` WHERE checksum = ? ORDER BY id DESC LIMIT 1");
            mysqli_stmt_bind_param($stmt, 's', $checksum);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            $row = $res ? mysqli_fetch_assoc($res) : null;
            if ($row) {
                return $row;
            }
        }
        // Fallback: current dataset metadata.
        $cur = CtRuntsDownloader::current();
        if ($cur) {
            return array(
                'publication_date' => isset($cur['publication_date']) ? $cur['publication_date'] : null,
                'retrieved_at' => isset($cur['retrieved_at']) ? $cur['retrieved_at'] : null,
                'checksum' => isset($cur['checksum']) ? $cur['checksum'] : null,
            );
        }
        return null;
    }

    /**
     * @param  string           $status
     * @param  string           $cf
     * @param  array<int,array> $matches
     * @return array
     */
    private static function result($status, $cf, array $matches)
    {
        return array(
            'status' => $status,
            'cf' => $cf,
            'count' => count($matches),
            'matches' => $matches,
            'proposal' => ($status === 'unique' && isset($matches[0])) ? self::proposalFrom($matches[0]) : null,
            'source' => empty($matches) ? null : self::source($matches),
        );
    }
}
