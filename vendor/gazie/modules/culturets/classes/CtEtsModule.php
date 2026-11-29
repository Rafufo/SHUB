<?php
/*
 * CulturaETS — ETS module shell + profile fields via facts (ETS_SPEC.md, MODULES.md).
 * The ETS module is available ONLY to organizations entitled to the ETS add-on. ETS profile
 * fields (RUNTS section, iscrizione, forma giuridica, 5x1000, ...) are stored as versioned FACTS
 * (CtFacts) — historical and superseding — rather than as new columns duplicating the organization
 * master. There is no dedicated ETS profile table.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtEntitlement.php');
require_once(__DIR__ . '/CtFacts.php');

class CtEtsModule
{
    /** ETS profile fields, stored as fact keys. */
    const FIELDS = array(
        'ets_sezione_runts',
        'ets_numero_iscrizione',
        'ets_data_iscrizione',
        'ets_forma_giuridica',
        'ets_cinque_per_mille',
    );

    /**
     * Is the ETS module enabled for the organization (entitlement gate)?
     *
     * @param  int $orgId
     * @return bool
     */
    public static function isEnabled($orgId)
    {
        return CtEntitlement::has((int) $orgId, 'ETS');
    }

    /**
     * Set an ETS profile field as a confirmed, historical fact (requires ETS entitlement).
     *
     * @param  int         $orgId
     * @param  string      $field
     * @param  mixed       $value
     * @param  string|null $actor
     * @return array{ok:bool,error:?string,fact_id:int}
     */
    public static function setProfileField($orgId, $field, $value, $actor = null)
    {
        $orgId = (int) $orgId;
        if (!self::isEnabled($orgId)) {
            return array('ok' => false, 'error' => 'not_entitled', 'fact_id' => 0);
        }
        if (!in_array($field, self::FIELDS, true)) {
            return array('ok' => false, 'error' => 'invalid_field', 'fact_id' => 0);
        }
        $normalized = is_scalar($value) ? (string) $value : json_encode($value);
        if (trim($normalized) === '') {
            return array('ok' => false, 'error' => 'empty_value', 'fact_id' => 0);
        }
        // User-entered ETS fact: record then confirm (historical, superseding, current).
        $factId = CtFacts::recordExtracted($orgId, $field, $value, $normalized, 'user_edit', null, null);
        if ($factId <= 0) {
            return array('ok' => false, 'error' => 'record_failed', 'fact_id' => 0);
        }
        if (!CtFacts::confirm($factId, $actor !== null ? (string) $actor : 'system')) {
            return array('ok' => false, 'error' => 'confirm_failed', 'fact_id' => 0);
        }
        return array('ok' => true, 'error' => null, 'fact_id' => $factId);
    }

    /**
     * Current ETS profile (field => current normalized value) from confirmed facts.
     * Requires ETS entitlement; returns [] when not entitled.
     *
     * @param  int $orgId
     * @return array<string,?string>
     */
    public static function profile($orgId)
    {
        $orgId = (int) $orgId;
        if (!self::isEnabled($orgId)) {
            return array();
        }
        $out = array();
        foreach (self::FIELDS as $f) {
            $cur = CtFacts::currentValue($orgId, $f);
            $out[$f] = $cur ? $cur['normalized_value'] : null;
        }
        return $out;
    }

    /**
     * History (append-only) for an ETS field.
     *
     * @param  int    $orgId
     * @param  string $field
     * @return array<int,array>
     */
    public static function fieldHistory($orgId, $field)
    {
        if (!in_array($field, self::FIELDS, true)) {
            return array();
        }
        return CtFacts::history((int) $orgId, $field);
    }
}
