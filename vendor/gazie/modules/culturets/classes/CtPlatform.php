<?php
/*
 * CulturaETS — platform (super-admin) helper.
 * A platform/root admin manages ALL organizations. The admin list is stored in ct_setting
 * under 'platform_admins' (comma-separated GAzie usernames).
 */
require_once(__DIR__ . '/CtDb.php');

class CtPlatform
{
    /**
     * @return array<int,string> lowercased super-admin usernames
     */
    public static function admins()
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT svalue FROM ct_setting WHERE skey='platform_admins' LIMIT 1");
        $row = $res ? mysqli_fetch_row($res) : null;
        $raw = $row ? (string) $row[0] : '';
        $out = array();
        foreach (explode(',', $raw) as $u) {
            $u = strtolower(trim($u));
            if ($u !== '') {
                $out[] = $u;
            }
        }
        return $out;
    }

    /**
     * @param  string $userName
     * @return bool
     */
    public static function isSuperAdmin($userName)
    {
        return in_array(strtolower(trim((string) $userName)), self::admins(), true);
    }
}
