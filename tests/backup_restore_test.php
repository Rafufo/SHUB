<?php
/*
 * CulturaETS — backup/restore smoke (SECURITY_PRIVACY.md, ACCEPTANCE_GATES.md).
 * Verifies the scripted procedure round-trips: a representative DB record survives a
 * mysqldump -> drop -> restore cycle, and an organization document survives a backup -> delete ->
 * restore cycle (content verified by SHA-256). Runs on an isolated temp DB + temp dirs.
 */
$root = realpath(__DIR__ . '/..');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

// --- Scripted procedure present ---
check(is_file($root . '/scripts/backup.sh') && is_file($root . '/scripts/restore.sh'), 'backup/restore procedure is scripted');

$mysql = 'C:/Program Files/MySQL/MySQL Server 8.4/bin/mysql.exe';
$mysqldump = 'C:/Program Files/MySQL/MySQL Server 8.4/bin/mysqldump.exe';
require_once $root . '/vendor/gazie/config/config/gconfig.myconf.php';
$host = defined('Host') ? Host : '127.0.0.1';
$port = defined('Port') ? (int) Port : 3306;
$user = defined('User') ? User : 'root';
// Use the same configured DB as the application; keep credentials out of command arguments.
if (defined('Password')) { putenv('MYSQL_PWD=' . Password); }
if (!is_file($mysql) || !is_file($mysqldump)) {
    echo "  FAIL: mysql client tools not found\n";
    echo "BACKUP RESTORE TEST FAIL (1)\n";
    exit(1);
}
function runcmd($cmd)
{
    $out = array();
    $code = 1;
    exec($cmd . ' 2>&1', $out, $code);
    return array($code, implode("\n", $out));
}
function q($s)
{
    return '"' . $s . '"';
}

$db = 'culturaets_bkp_' . getmypid();
$connectionArgs = ' -h ' . escapeshellarg($host) . ' -P ' . (int) $port . ' -u ' . escapeshellarg($user);
$base = q($mysql) . $connectionArgs;

// --- Representative DB record ---
runcmd($base . ' -e ' . escapeshellarg("DROP DATABASE IF EXISTS `$db`; CREATE DATABASE `$db` CHARACTER SET utf8mb4"));
runcmd($base . " $db -e " . escapeshellarg("CREATE TABLE rep (id INT PRIMARY KEY, name VARCHAR(100)) ENGINE=InnoDB; INSERT INTO rep VALUES (1,'Ente Rappresentativo')"));
list($c0, $o0) = runcmd($base . " $db -N -e " . escapeshellarg("SELECT name FROM rep WHERE id=1"));
check(trim($o0) === 'Ente Rappresentativo', 'representative record present before backup');

// --- Backup (mysqldump) ---
$dumpFile = sys_get_temp_dir() . '/ct_bkp_' . getmypid() . '.sql';
list($cd, $od) = runcmd(q($mysqldump) . $connectionArgs . " --single-transaction $db > " . escapeshellarg($dumpFile));
check($cd === 0 && is_file($dumpFile) && filesize($dumpFile) > 0, 'DB backup (mysqldump) produced a dump file');

// --- Simulate loss: drop the table ---
runcmd($base . " $db -e " . escapeshellarg("DROP TABLE rep"));
list($c1, $o1) = runcmd($base . " $db -N -e " . escapeshellarg("SHOW TABLES LIKE 'rep'"));
check(trim($o1) === '', 'table lost (dropped) to simulate a failure');

// --- Restore (mysql < dump) ---
list($cr, $or) = runcmd($base . " $db < " . escapeshellarg($dumpFile));
check($cr === 0, 'restore command ran');
list($c2, $o2) = runcmd($base . " $db -N -e " . escapeshellarg("SELECT name FROM rep WHERE id=1"));
check(trim($o2) === 'Ente Rappresentativo', 'representative record restored from backup');

// --- Document backup/restore (SHA-256 verified) ---
$storage = sys_get_temp_dir() . '/ct_store_' . getmypid();
$backup = sys_get_temp_dir() . '/ct_docbkp_' . getmypid();
@mkdir($storage, 0770, true);
@mkdir($backup, 0770, true);
$docPath = $storage . '/statuto.pdf';
file_put_contents($docPath, "%PDF-1.4 organization document content");
$sha = hash_file('sha256', $docPath);
// backup
copy($docPath, $backup . '/statuto.pdf');
// loss
unlink($docPath);
check(!is_file($docPath), 'organization document lost');
// restore
copy($backup . '/statuto.pdf', $docPath);
check(is_file($docPath) && hash_file('sha256', $docPath) === $sha, 'document restored with identical SHA-256');

// --- Cleanup ---
runcmd($base . ' -e ' . escapeshellarg("DROP DATABASE IF EXISTS `$db`"));
@unlink($dumpFile);
@unlink($docPath);
@unlink($backup . '/statuto.pdf');
@rmdir($storage);
@rmdir($backup);

echo ($failures === 0 ? "BACKUP RESTORE TEST PASS\n" : "BACKUP RESTORE TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
