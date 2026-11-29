<?php
/*
 * CulturaETS — DB boundary for platform (ct_*) tables. Reuses the GAzie DB configuration
 * (config/config/gconfig.myconf.php); ct_* tables live in the same database as GAzie.
 * A single shared mysqli connection is used by the CulturaETS platform classes.
 */

class CtDb
{
    /** @var mysqli|null */
    private static $conn = null;

    /**
     * Return the shared mysqli connection (opened on first use from GAzie config).
     *
     * @return mysqli
     * @throws RuntimeException on connection failure
     */
    public static function conn()
    {
        if (self::$conn instanceof mysqli) {
            return self::$conn;
        }
        $myconf = __DIR__ . '/../../../config/config/gconfig.myconf.php';
        if (file_exists($myconf)) {
            require($myconf); // defines Host, Port, Database, User, Password
        }
        // Return-value error semantics for CulturaETS platform code (no thrown mysqli exceptions).
        if (function_exists('mysqli_report')) {
            mysqli_report(MYSQLI_REPORT_OFF);
        }
        $host = defined('Host') ? Host : 'localhost';
        $port = defined('Port') ? (int) Port : 3306;
        $db   = defined('Database') ? Database : 'gazie';
        $user = defined('User') ? User : 'root';
        $pass = defined('Password') ? Password : '';

        $c = @mysqli_connect($host, $user, $pass, $db, $port);
        if (!$c) {
            throw new RuntimeException('CulturaETS DB connection failed: ' . mysqli_connect_error());
        }
        self::$conn = $c;
        return $c;
    }

    /**
     * Inject an existing connection (e.g. GAzie's) so CulturaETS reuses it.
     *
     * @param  mysqli $conn
     * @return void
     */
    public static function setConn($conn)
    {
        self::$conn = $conn;
    }
}
