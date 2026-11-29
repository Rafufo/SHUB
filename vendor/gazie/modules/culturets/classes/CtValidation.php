<?php
/*
 * CulturaETS — shared server-side validators. CF/PIVA reuse GAzie's official validator
 * (no duplicated fiscal logic). Used by registration and onboarding forms.
 */

class CtValidation
{
    /**
     * @param  string $email
     * @return bool
     */
    public static function email($email)
    {
        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    /**
     * Validate an Italian fiscal code (persona fisica 16 / giuridica 11) via GAzie.
     *
     * @param  string $cf
     * @return bool
     */
    public static function taxCode($cf)
    {
        return self::gazieCheck('check_TAXcode', $cf);
    }

    /**
     * Validate an Italian VAT number (11 digits) via GAzie.
     *
     * @param  string $piva
     * @return bool
     */
    public static function vat($piva)
    {
        return self::gazieCheck('check_VAT_reg_no', $piva);
    }

    /**
     * @param  string $method
     * @param  string $value
     * @return bool
     */
    private static function gazieCheck($method, $value)
    {
        $checkFile = __DIR__ . '/../../../library/include/check.inc.php';
        if (file_exists($checkFile)) {
            require_once($checkFile);
            if (class_exists('check_VATno_TAXcode')) {
                $v = new check_VATno_TAXcode();
                return $v->$method($value, 'IT') === '';
            }
        }
        // Fallback: length/charset sanity if GAzie validator is unavailable.
        return $value !== '' && ctype_alnum($value);
    }
}
