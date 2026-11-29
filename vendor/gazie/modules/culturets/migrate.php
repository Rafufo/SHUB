<?php
/*
 * CulturaETS — minimal DB migration runner (no external framework).
 * Reuses the GAzie DB configuration (config/config/gconfig.myconf.php) and applies the
 * ordered *.sql files in modules/culturets/migrations/ that have not been applied yet.
 * Applied migrations are tracked in `ct_schema_migrations`; re-running is safe (idempotent),
 * and the SQL files themselves use IF NOT EXISTS / INSERT IGNORE.
 *
 * Usage (CLI):
 *   php modules/culturets/migrate.php            apply pending migrations
 *   php modules/culturets/migrate.php status     list applied/pending
 *   php modules/culturets/migrate.php version     print current schema version
 */

if (PHP_SAPI !== 'cli') {
    // Web guard: this runner is CLI-only.
    header($_SERVER['SERVER_PROTOCOL'] . ' 403 Forbidden', true, 403);
    exit('CLI only');
}

$confDir = __DIR__ . '/../../config/config';
$myconf = $confDir . '/gconfig.myconf.php';
if (!file_exists($myconf)) {
    fwrite(STDERR, "Missing $myconf (DB config). Run the dev bootstrap first.\n");
    exit(2);
}
require($myconf); // defines Host, Port, Database, User, Password

// Use return-value error semantics (not exceptions) so failures are handled below.
if (function_exists('mysqli_report')) {
    mysqli_report(MYSQLI_REPORT_OFF);
}

$host = defined('Host') ? Host : 'localhost';
$port = defined('Port') ? (int) Port : 3306;
$db   = defined('Database') ? Database : 'gazie';
$user = defined('User') ? User : 'root';
$pass = defined('Password') ? Password : '';

$mysqli = @mysqli_connect($host, $user, $pass, $db, $port);
if (!$mysqli) {
    fwrite(STDERR, 'DB connection failed: ' . mysqli_connect_error() . "\n");
    exit(3);
}

// Bookkeeping table.
mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `ct_schema_migrations` (
  `name` VARCHAR(128) NOT NULL,
  `applied_at` DATETIME NOT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or fail($mysqli, 'create ct_schema_migrations');

$applied = array();
$res = mysqli_query($mysqli, "SELECT name FROM `ct_schema_migrations` ORDER BY name");
while ($res && ($r = mysqli_fetch_row($res))) {
    $applied[$r[0]] = true;
}

$dir = __DIR__ . '/migrations';
$files = glob($dir . '/*.sql');
sort($files);

$cmd = isset($argv[1]) ? $argv[1] : 'apply';

if ($cmd === 'version') {
    $names = array_keys($applied);
    echo $names ? end($names) : '(none)';
    echo "\n";
    exit(0);
}

if ($cmd === 'status') {
    foreach ($files as $f) {
        $name = basename($f);
        echo (isset($applied[$name]) ? 'APPLIED ' : 'PENDING ') . $name . "\n";
    }
    exit(0);
}

// apply
$newlyApplied = 0;
foreach ($files as $f) {
    $name = basename($f);
    if (isset($applied[$name])) {
        continue;
    }
    $sql = file_get_contents($f);
    if ($sql === false || trim($sql) === '') {
        continue;
    }
    if (!mysqli_multi_query($mysqli, $sql)) {
        fail($mysqli, "apply $name");
    }
    // Drain all result sets from the multi-statement migration.
    do {
        if ($r = mysqli_store_result($mysqli)) {
            mysqli_free_result($r);
        }
    } while (mysqli_more_results($mysqli) && mysqli_next_result($mysqli));
    if (mysqli_errno($mysqli)) {
        fail($mysqli, "apply $name (mid-statement)");
    }
    $stmt = mysqli_prepare($mysqli, "INSERT INTO `ct_schema_migrations` (`name`, `applied_at`) VALUES (?, NOW())");
    mysqli_stmt_bind_param($stmt, 's', $name);
    mysqli_stmt_execute($stmt) or fail($mysqli, "record $name");
    echo "APPLIED $name\n";
    $newlyApplied++;
}

echo $newlyApplied ? "migrations applied: $newlyApplied\n" : "up to date (no pending migrations)\n";
exit(0);

function fail($mysqli, $ctx)
{
    fwrite(STDERR, "Migration error [$ctx]: " . mysqli_error($mysqli) . "\n");
    exit(4);
}
