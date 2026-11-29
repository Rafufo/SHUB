<?php
/*
 * CulturaETS — field-level diff between two document/snapshot field maps.
 * Pure function: returns changed fields with old/new and a change type.
 */

class CtDiff
{
    /**
     * Diff two associative field maps.
     *
     * @param  array $old
     * @param  array $new
     * @return array<int,array{field:string,old:mixed,new:mixed,type:string}> changed fields only
     */
    public static function fields(array $old, array $new)
    {
        $keys = array_unique(array_merge(array_keys($old), array_keys($new)));
        sort($keys);
        $changes = array();
        foreach ($keys as $k) {
            $o = array_key_exists($k, $old) ? $old[$k] : null;
            $n = array_key_exists($k, $new) ? $new[$k] : null;
            if (self::eq($o, $n)) {
                continue;
            }
            if ($o === null || $o === '') {
                $type = 'added';
            } elseif ($n === null || $n === '') {
                $type = 'removed';
            } else {
                $type = 'modified';
            }
            $changes[] = array('field' => $k, 'old' => $o, 'new' => $n, 'type' => $type);
        }
        return $changes;
    }

    /**
     * Are there any changes?
     *
     * @param  array $old
     * @param  array $new
     * @return bool
     */
    public static function hasChanges(array $old, array $new)
    {
        return count(self::fields($old, $new)) > 0;
    }

    /**
     * @param  mixed $a
     * @param  mixed $b
     * @return bool
     */
    private static function eq($a, $b)
    {
        if (is_scalar($a) || $a === null) {
            return (string) $a === (string) $b;
        }
        return json_encode($a) === json_encode($b);
    }
}
