<?php
require_once __DIR__ . '/../vendor/gazie/modules/culturets/classes/CtGazieCompany.php';
$source = CtDb::conn();
$sourceName = mysqli_fetch_row(mysqli_query($source, 'SELECT DATABASE()'))[0];
$testName = 'ct_provision_test_' . getmypid();
$failures = 0;
function check($ok, $message) {
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
    if (!$ok) { $failures++; }
}
mysqli_query($source, "CREATE DATABASE `$testName` CHARACTER SET utf8mb4");
$db = mysqli_connect(Host, User, Password, $testName, defined('Port') ? Port : 3306);
try {
    foreach (array('gaz_aziend', 'gaz_admin_module', 'ct_organizations', 'ct_audit_log') as $table) {
        if (!mysqli_query($db, "CREATE TABLE `$table` LIKE `$sourceName`.`$table`")) { throw new RuntimeException('Fixture schema failed'); }
    }
    mysqli_query($db, "INSERT INTO gaz_admin_module (adminid,company_id,moduleid,custom_field,access) VALUES ('test',1,1,NULL,3),('test',1,2,NULL,3)");
    CtDb::setConn($db);
    $id = CtOrganization::create('Ente prova contabile', 1001);
    $result = CtGazieCompany::provision($id, 'test');
    check($result['ok'], 'company provision succeeds: ' . ($result['error'] ?? ''));
    if (!$result['ok']) { exit(1); }
    $company = $result['company_id'];
    $prefix = 'gaz_' . sprintf('%03d', $company);
    check($company >= 1 && $company <= 999, 'company within GAzie supported range');
    check(CtGazieCompany::ready($company), 'all company tables present');
    check((int) CtOrganization::find($id)['gazie_company_id'] === $company, 'organization mapping published');
    $row = mysqli_fetch_assoc(mysqli_query($db, "SELECT * FROM gaz_aziend WHERE codice=$company"));
    check($row['ragso1'] === 'Ente prova contabile' && $row['pec'] === '' && $row['codfis'] === '', 'organization identity contains no example fiscal data');
    foreach (array('tesmov','rigmoc','tesdoc','rigdoc','artico') as $table) {
        check((int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM `{$prefix}$table`"))[0] === 0, "$table empty");
    }
    check((int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM `{$prefix}clfoco` WHERE id_anagra<>0"))[0] === 0, 'no customer or supplier identities copied');
    check((int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM `{$prefix}clfoco`"))[0] > 0, 'GAzie chart of accounts available');
    check((int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM `{$prefix}aliiva`"))[0] > 0, 'GAzie VAT reference data available');
    check((int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM gaz_admin_module WHERE adminid='test' AND company_id=$company"))[0] > 0, 'actor GAzie module permissions available');
    check(CtGazieCompany::provision($id, 'test')['company_id'] === $company, 'retry is idempotent');
    $second = CtOrganization::create('Altro ente', 1002);
    $result2 = CtGazieCompany::provision($second, 'test');
    check($result2['ok'] && $result2['company_id'] !== $company, 'second organization gets distinct company');
    check(count(CtAudit::recent($id)) === 1, 'successful provisioning audited once');
    // Simulate an interrupted legacy company: do not silently reset any existing ledger.
    mysqli_query($db, "DROP TABLE `{$prefix}artico`");
    check(!CtGazieCompany::provision($id, 'test')['ok'], 'incomplete existing company refused without destructive repair');
    check((int) CtOrganization::find($id)['gazie_company_id'] === $company, 'failed repair preserves existing mapping');
} finally {
    CtDb::setConn($source);
    mysqli_close($db);
    mysqli_query($source, "DROP DATABASE `$testName`");
}
exit($failures ? 1 : 0);
