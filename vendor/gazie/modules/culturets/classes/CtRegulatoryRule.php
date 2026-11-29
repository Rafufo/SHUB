<?php
/*
 * CulturaETS — versioned regulatory rules + evaluator primitives (ETS_SPEC.md Compliance).
 * Rules are a GLOBAL, versioned, effective-dated catalog. Thresholds and applicability live in
 * the rule's structured `conditions` (JSON) — never hardcoded in controllers. The evaluator is a
 * generic, deterministic primitive that tests a rule's conditions against an organization context.
 */
require_once(__DIR__ . '/CtDb.php');

class CtRegulatoryRule
{
    /** Supported condition operators. */
    const OPS = array('eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'in', 'not_in', 'exists', 'not_exists');

    /**
     * Register a rule version.
     *
     * @param  array $data  code(required), version, title, source, source_url, valid_from(required),
     *                       valid_to, conditions(array), obligation_template(array)
     * @return array{ok:bool,error:?string,id:int}
     */
    public static function register(array $data)
    {
        $code = isset($data['code']) ? trim((string) $data['code']) : '';
        if ($code === '') {
            return self::err('missing_code');
        }
        $version = isset($data['version']) ? (int) $data['version'] : 1;
        if ($version < 1) {
            return self::err('invalid_version');
        }
        $from = self::date($data, 'valid_from');
        $to = self::date($data, 'valid_to');
        if ($from === false || $from === null) {
            return self::err('invalid_valid_from');
        }
        if ($to === false) {
            return self::err('invalid_valid_to');
        }
        if ($to !== null && $to < $from) {
            return self::err('invalid_period');
        }
        if (isset($data['conditions']) && !self::validConditions($data['conditions'])) {
            return self::err('invalid_conditions');
        }
        $title = isset($data['title']) && $data['title'] !== '' ? (string) $data['title'] : null;
        $source = isset($data['source']) && $data['source'] !== '' ? (string) $data['source'] : null;
        $url = isset($data['source_url']) && $data['source_url'] !== '' ? (string) $data['source_url'] : null;
        $conditions = isset($data['conditions']) ? json_encode($data['conditions']) : null;
        $template = isset($data['obligation_template']) ? json_encode($data['obligation_template']) : null;

        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_regulatory_rules` (`code`,`version`,`title`,`source`,`source_url`,`valid_from`,`valid_to`,`conditions`,`obligation_template`,`active`,`created_at`) VALUES (?,?,?,?,?,?,?,?,?,1,NOW())");
        mysqli_stmt_bind_param($stmt, 'sisssssss', $code, $version, $title, $source, $url, $from, $to, $conditions, $template);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('db_failed'); // includes duplicate code+version (unique key)
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db));
    }

    /**
     * The rule version in force for a code on a given date (highest version whose validity
     * window contains the date). Null if none.
     *
     * @param  string $code
     * @param  string $onDate 'Y-m-d'
     * @return array|null
     */
    public static function currentVersion($code, $onDate)
    {
        $db = CtDb::conn();
        $code = mysqli_real_escape_string($db, (string) $code);
        $onDate = mysqli_real_escape_string($db, (string) $onDate);
        $res = mysqli_query($db, "SELECT id, code, version, title, source, source_url, valid_from, valid_to, conditions, obligation_template
            FROM ct_regulatory_rules
            WHERE code = '$code' AND active = 1 AND valid_from <= '$onDate' AND (valid_to IS NULL OR valid_to >= '$onDate')
            ORDER BY version DESC LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Evaluate whether the current version of a rule applies to a context on a date.
     *
     * @param  string $code
     * @param  string $onDate
     * @param  array  $context  field => value
     * @return array{applies:bool,rule_version:?int,rule_id:?int,reason:?string}
     */
    public static function evaluate($code, $onDate, array $context)
    {
        $rule = self::currentVersion($code, $onDate);
        if (!$rule) {
            return array('applies' => false, 'rule_version' => null, 'rule_id' => null, 'reason' => 'no_rule_in_force');
        }
        $conditions = $rule['conditions'] ? json_decode($rule['conditions'], true) : array();
        $applies = self::conditionsMatch(is_array($conditions) ? $conditions : array(), $context);
        return array(
            'applies' => $applies,
            'rule_version' => (int) $rule['version'],
            'rule_id' => (int) $rule['id'],
            'reason' => $applies ? null : 'conditions_not_met',
        );
    }

    /**
     * Obligation template of a rule version (decoded), or null.
     *
     * @param  array $rule  a row from currentVersion()
     * @return array|null
     */
    public static function obligationTemplate(array $rule)
    {
        if (empty($rule['obligation_template'])) {
            return null;
        }
        $t = json_decode($rule['obligation_template'], true);
        return is_array($t) ? $t : null;
    }

    /**
     * Evaluate a structured condition set (AND of clauses) against a context.
     * A clause is [field, op, value]; also supports {any:[clauses]} for OR groups.
     *
     * @param  array $conditions
     * @param  array $context
     * @return bool
     */
    public static function conditionsMatch(array $conditions, array $context)
    {
        // Empty conditions => always applies.
        foreach ($conditions as $clause) {
            if (isset($clause['any']) && is_array($clause['any'])) {
                $ok = false;
                foreach ($clause['any'] as $sub) {
                    if (self::clauseMatch($sub, $context)) {
                        $ok = true;
                        break;
                    }
                }
                if (!$ok) {
                    return false;
                }
                continue;
            }
            if (!self::clauseMatch($clause, $context)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param  mixed $clause  [field, op, value]
     * @param  array $context
     * @return bool
     */
    private static function clauseMatch($clause, array $context)
    {
        if (!is_array($clause) || count($clause) < 2) {
            return false;
        }
        $field = $clause[0];
        $op = $clause[1];
        $value = array_key_exists(2, $clause) ? $clause[2] : null;
        $has = array_key_exists($field, $context);
        $actual = $has ? $context[$field] : null;
        switch ($op) {
            case 'exists':
                return $has;
            case 'not_exists':
                return !$has;
            case 'eq':
                return $has && self::looseEq($actual, $value);
            case 'ne':
                return !$has || !self::looseEq($actual, $value);
            case 'gt':
                return $has && is_numeric($actual) && is_numeric($value) && (float) $actual > (float) $value;
            case 'gte':
                return $has && is_numeric($actual) && is_numeric($value) && (float) $actual >= (float) $value;
            case 'lt':
                return $has && is_numeric($actual) && is_numeric($value) && (float) $actual < (float) $value;
            case 'lte':
                return $has && is_numeric($actual) && is_numeric($value) && (float) $actual <= (float) $value;
            case 'in':
                return $has && is_array($value) && self::inArrayLoose($actual, $value);
            case 'not_in':
                return !$has || !(is_array($value) && self::inArrayLoose($actual, $value));
        }
        return false;
    }

    private static function looseEq($a, $b)
    {
        if (is_bool($b) || is_bool($a)) {
            return (bool) $a === (bool) $b;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        return (string) $a === (string) $b;
    }

    private static function inArrayLoose($needle, array $haystack)
    {
        foreach ($haystack as $h) {
            if (self::looseEq($needle, $h)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param  mixed $conditions
     * @return bool
     */
    private static function validConditions($conditions)
    {
        if (!is_array($conditions)) {
            return false;
        }
        foreach ($conditions as $clause) {
            if (isset($clause['any'])) {
                if (!is_array($clause['any'])) {
                    return false;
                }
                foreach ($clause['any'] as $sub) {
                    if (!self::validClause($sub)) {
                        return false;
                    }
                }
                continue;
            }
            if (!self::validClause($clause)) {
                return false;
            }
        }
        return true;
    }

    private static function validClause($clause)
    {
        return is_array($clause) && count($clause) >= 2 && in_array($clause[1], self::OPS, true);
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
