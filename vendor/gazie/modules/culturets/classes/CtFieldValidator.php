<?php
/*
 * CulturaETS — deterministic normalization + validation of extracted fields
 * (CF, PIVA, PEC/email, dates). Invalid fields are flagged; the raw extraction is preserved
 * (validation returns normalized values alongside the untouched raw input).
 */
require_once(__DIR__ . '/CtValidation.php');

class CtFieldValidator
{
    /**
     * Normalize a value for a given field type. Returns the normalized string or null.
     *
     * @param  string $type cf|piva|pec|email|date
     * @param  mixed  $value
     * @return string|null
     */
    public static function normalize($type, $value)
    {
        if ($value === null) {
            return null;
        }
        $v = trim((string) $value);
        if ($v === '') {
            return null;
        }
        switch ($type) {
            case 'cf':
                return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $v));
            case 'piva':
                return preg_replace('/\D/', '', $v);
            case 'pec':
            case 'email':
                return strtolower($v);
            case 'date':
                return self::normalizeDate($v);
            default:
                return $v;
        }
    }

    /**
     * Is a (normalized) value valid for the field type?
     *
     * @param  string $type
     * @param  mixed  $value
     * @return bool
     */
    public static function isValid($type, $value)
    {
        $n = self::normalize($type, $value);
        if ($n === null || $n === '') {
            return false;
        }
        switch ($type) {
            case 'cf':
                return CtValidation::taxCode($n);
            case 'piva':
                return CtValidation::vat($n);
            case 'pec':
            case 'email':
                return CtValidation::email($n);
            case 'date':
                return preg_match('/^\d{4}-\d{2}-\d{2}$/', $n) === 1;
            default:
                return true;
        }
    }

    /**
     * Validate a set of extracted fields against a type map.
     * Preserves the raw input; returns normalized values and the list of invalid fields.
     * Null/empty values are neither normalized nor flagged (missing, not invalid).
     *
     * @param  array<string,mixed>  $fields Raw extracted fields
     * @param  array<string,string> $types  field => type
     * @return array{raw:array,normalized:array,invalid:string[]}
     */
    public static function validate(array $fields, array $types)
    {
        $normalized = array();
        $invalid = array();
        foreach ($types as $field => $type) {
            $raw = array_key_exists($field, $fields) ? $fields[$field] : null;
            if ($raw === null || trim((string) $raw) === '') {
                $normalized[$field] = null; // missing, not invalid
                continue;
            }
            if (self::isValid($type, $raw)) {
                $normalized[$field] = self::normalize($type, $raw);
            } else {
                $normalized[$field] = null;
                $invalid[] = $field;
            }
        }
        return array('raw' => $fields, 'normalized' => $normalized, 'invalid' => $invalid);
    }

    /**
     * Normalize common Italian/ISO date formats to Y-m-d, else null.
     *
     * @param  string $v
     * @return string|null
     */
    private static function normalizeDate($v)
    {
        $v = trim($v);
        $formats = array(
            '/^(\d{4})-(\d{2})-(\d{2})$/' => array(1, 2, 3), // yyyy-mm-dd
            '/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})$/' => array(3, 2, 1), // dd/mm/yyyy
        );
        foreach ($formats as $re => $order) {
            if (preg_match($re, $v, $m)) {
                $y = (int) $m[$order[0]];
                $mo = (int) $m[$order[1]];
                $d = (int) $m[$order[2]];
                if (checkdate($mo, $d, $y)) {
                    return sprintf('%04d-%02d-%02d', $y, $mo, $d);
                }
                return null; // parseable but not a real date -> invalid
            }
        }
        return null;
    }
}
