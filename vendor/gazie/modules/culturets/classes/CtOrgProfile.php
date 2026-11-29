<?php
/*
 * CulturaETS — organization profile (onboarding Step A "Ente"), tenant-scoped.
 * Server-side validation of CF/PIVA/email. Saving advances the onboarding ENTE step.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtValidation.php');
require_once(__DIR__ . '/CtOnboarding.php');

class CtOrgProfile
{
    /** Persisted profile fields. */
    const FIELDS = array('denominazione', 'cf', 'piva', 'tipologia', 'natura_giuridica', 'sede', 'pec', 'email', 'telefono', 'sito');

    /**
     * Validate + save the Ente step for an organization (tenant-scoped by org id).
     *
     * @param  int   $orgId
     * @param  array $in
     * @return array{ok:bool,error:?string}
     */
    public static function submitEnteStep($orgId, array $in)
    {
        $orgId = (int) $orgId;
        if ($orgId <= 0) {
            return array('ok' => false, 'error' => 'invalid_organization');
        }
        $f = array();
        foreach (self::FIELDS as $k) {
            $f[$k] = isset($in[$k]) ? trim((string) $in[$k]) : '';
        }
        $f['cf'] = strtoupper($f['cf']);
        $f['piva'] = strtoupper($f['piva']);

        if ($f['denominazione'] === '') {
            return array('ok' => false, 'error' => 'missing_denominazione');
        }
        if ($f['cf'] === '' || !CtValidation::taxCode($f['cf'])) {
            return array('ok' => false, 'error' => 'invalid_cf');
        }
        if ($f['piva'] !== '' && !CtValidation::vat($f['piva'])) {
            return array('ok' => false, 'error' => 'invalid_piva');
        }
        if ($f['email'] !== '' && !CtValidation::email($f['email'])) {
            return array('ok' => false, 'error' => 'invalid_email');
        }
        if ($f['pec'] !== '' && !CtValidation::email($f['pec'])) {
            return array('ok' => false, 'error' => 'invalid_pec');
        }

        if (!self::save($orgId, $f)) {
            return array('ok' => false, 'error' => 'failed');
        }
        CtOnboarding::saveStep($orgId, 'ENTE', $f);
        return array('ok' => true, 'error' => null);
    }

    /**
     * Upsert the profile row (tenant-scoped).
     *
     * @param  int   $orgId
     * @param  array $f
     * @return bool
     */
    public static function save($orgId, array $f)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_org_profile`
            (`org_id`,`denominazione`,`cf`,`piva`,`tipologia`,`natura_giuridica`,`sede`,`pec`,`email`,`telefono`,`sito`)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE
              `denominazione`=VALUES(`denominazione`),`cf`=VALUES(`cf`),`piva`=VALUES(`piva`),
              `tipologia`=VALUES(`tipologia`),`natura_giuridica`=VALUES(`natura_giuridica`),`sede`=VALUES(`sede`),
              `pec`=VALUES(`pec`),`email`=VALUES(`email`),`telefono`=VALUES(`telefono`),`sito`=VALUES(`sito`)");
        mysqli_stmt_bind_param(
            $stmt,
            'issssssssss',
            $orgId,
            $f['denominazione'], $f['cf'], $f['piva'], $f['tipologia'], $f['natura_giuridica'],
            $f['sede'], $f['pec'], $f['email'], $f['telefono'], $f['sito']
        );
        return (bool) mysqli_stmt_execute($stmt);
    }

    /**
     * Get the profile for an organization.
     *
     * @param  int $orgId
     * @return array|null
     */
    public static function get($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT * FROM `ct_org_profile` WHERE org_id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }
}
