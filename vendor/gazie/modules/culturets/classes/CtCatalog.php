<?php
/*
 * CulturaETS — catalog accessor. Single entry point over config/catalog.php so that
 * billing, entitlements and the pricing UI all read the same definitions and the same
 * stable entitlement codes.
 */

class CtCatalog
{
    /** @var array<string,array>|null */
    private static $catalog = null;

    /**
     * Load (once) and return the whole catalog keyed by code.
     *
     * @return array<string,array>
     */
    public static function all()
    {
        if (self::$catalog === null) {
            self::$catalog = require(__DIR__ . '/../config/catalog.php');
        }
        return self::$catalog;
    }

    /**
     * Stable list of entitlement codes, in catalog order.
     *
     * @return string[]
     */
    public static function codes()
    {
        return array_keys(self::all());
    }

    /**
     * The mandatory base plan.
     *
     * @return array
     */
    public static function base()
    {
        foreach (self::all() as $item) {
            if ($item['kind'] === 'base') {
                return $item;
            }
        }
        return array();
    }

    /**
     * Add-on packages.
     *
     * @return array<string,array>
     */
    public static function addons()
    {
        return array_filter(self::all(), static function ($i) {
            return $i['kind'] === 'addon';
        });
    }

    /**
     * Slot products (e.g. USER_SLOT).
     *
     * @return array<string,array>
     */
    public static function slots()
    {
        return array_filter(self::all(), static function ($i) {
            return $i['kind'] === 'slot';
        });
    }

    /**
     * Look up one catalog item by its stable code.
     *
     * @param  string $code Entitlement code
     * @return array|null
     */
    public static function byCode($code)
    {
        $all = self::all();
        return isset($all[$code]) ? $all[$code] : null;
    }
}
