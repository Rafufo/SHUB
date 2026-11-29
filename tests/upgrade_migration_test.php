<?php
/*
 * CulturaETS — upgrade migration test (ARCHITECTURE.md, ACCEPTANCE_GATES.md).
 * Applies every CulturaETS migration to a CLEAN, empty database (a fresh temp schema), proving:
 *  - clean -> current succeeds (all migrations apply, tracked in ct_schema_migrations);
 *  - re-running is a safe no-op (idempotent);
 *  - existing data is retained across a re-run.
 * Uses the same DB credentials as the runner but an isolated temp database.
 */
$root = realpath(__DIR__ . '/..');
$myconf = $root . '/vendor/gazie/config/config/gconfig.myconf.php';

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

if (function_exists('mysqli_report')) {
    mysqli_report(MYSQLI_REPORT_OFF);
}
if (!file_exists($myconf)) {
    echo "  FAIL: missing DB config $myconf\n";
    echo "UPGRADE MIGRATION TEST FAIL (1)\n";
    exit(1);
}
require($myconf);
$host = defined('Host') ? Host : 'localhost';
$port = defined('Port') ? (int) Port : 3306;
$user = defined('User') ? User : 'root';
$pass = defined('Password') ? Password : '';

$tmpDb = 'culturaets_migtest_' . getmypid();
$conn = @mysqli_connect($host, $user, $pass, '', $port);
if (!$conn) {
    echo "  FAIL: cannot connect to MySQL\n";
    echo "UPGRADE MIGRATION TEST FAIL (1)\n";
    exit(1);
}
mysqli_query($conn, "DROP DATABASE IF EXISTS `$tmpDb`");
check(mysqli_query($conn, "CREATE DATABASE `$tmpDb` CHARACTER SET utf8mb4"), 'clean temp database created');
mysqli_select_db($conn, $tmpDb);

// Replicate the runner's apply logic against the clean DB.
function applyMigrations($conn, $dir)
{
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS `ct_schema_migrations` (`name` VARCHAR(128) NOT NULL, `applied_at` DATETIME NOT NULL, PRIMARY KEY (`name`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $applied = array();
    $res = mysqli_query($conn, "SELECT name FROM ct_schema_migrations");
    while ($res && ($r = mysqli_fetch_row($res))) {
        $applied[$r[0]] = true;
    }
    $files = glob($dir . '/*.sql');
    sort($files);
    $n = 0;
    foreach ($files as $f) {
        $name = basename($f);
        if (isset($applied[$name])) {
            continue;
        }
        $sql = file_get_contents($f);
        if ($sql === false || trim($sql) === '') {
            continue;
        }
        if (!mysqli_multi_query($conn, $sql)) {
            return array('ok' => false, 'error' => "apply $name: " . mysqli_error($conn), 'applied' => $n);
        }
        do {
            if ($r = mysqli_store_result($conn)) {
                mysqli_free_result($r);
            }
        } while (mysqli_more_results($conn) && mysqli_next_result($conn));
        if (mysqli_errno($conn)) {
            return array('ok' => false, 'error' => "apply $name mid: " . mysqli_error($conn), 'applied' => $n);
        }
        $stmt = mysqli_prepare($conn, "INSERT INTO ct_schema_migrations (name, applied_at) VALUES (?, NOW())");
        mysqli_stmt_bind_param($stmt, 's', $name);
        mysqli_stmt_execute($stmt);
        $n++;
    }
    return array('ok' => true, 'error' => null, 'applied' => $n, 'total_files' => count($files));
}

$dir = $root . '/vendor/gazie/modules/culturets/migrations';
$fileCount = count(glob($dir . '/*.sql'));

// --- Clean -> current ---
$run1 = applyMigrations($conn, $dir);
check($run1['ok'], 'clean -> current: all migrations applied' . ($run1['ok'] ? '' : ' (' . $run1['error'] . ')'));
check($run1['applied'] === $fileCount && $fileCount > 0, "all $fileCount migration files applied");
$recorded = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM ct_schema_migrations"))[0];
check($recorded === $fileCount, 'every migration recorded in ct_schema_migrations');

// --- Representative tables exist across all phases ---
foreach (array('ct_setting', 'ct_organizations', 'ct_subscriptions', 'ct_documents', 'ct_projects', 'ct_gov_bodies', 'ct_catalog_records', 'ct_archival_nodes', 'ct_biblio_records', 'ct_api_tokens', 'ct_reputation_metrics', 'ct_vector_index') as $t) {
    $ex = mysqli_query($conn, "SHOW TABLES LIKE '$t'");
    check($ex && mysqli_num_rows($ex) === 1, "table exists after upgrade: $t");
}

// --- Data retained across a re-run ---
mysqli_query($conn, "INSERT INTO ct_organizations (name, status, gazie_company_id, created_at) VALUES ('Retain Co', 'active', 777001, NOW())");
$oid = mysqli_insert_id($conn);
$run2 = applyMigrations($conn, $dir);
check($run2['ok'] && $run2['applied'] === 0, 're-run is a safe no-op (0 applied)');
$still = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM ct_organizations WHERE id=$oid"))[0];
check($still === 1, 'existing data retained after re-running migrations');

// --- Cleanup: drop the temp database ---
mysqli_query($conn, "DROP DATABASE IF EXISTS `$tmpDb`");
mysqli_close($conn);

echo ($failures === 0 ? "UPGRADE MIGRATION TEST PASS\n" : "UPGRADE MIGRATION TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
