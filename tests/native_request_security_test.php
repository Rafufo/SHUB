<?php
require_once __DIR__ . '/../vendor/gazie/modules/culturets/classes/CtAppRequest.php';
require_once __DIR__ . '/../vendor/gazie/modules/culturets/classes/CtCustomer.php';
require_once __DIR__ . '/../vendor/gazie/modules/culturets/classes/CtSupplier.php';
$failures = 0;
function check($ok, $message) {
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
    if (!$ok) { $failures++; }
}
$_SESSION = array();
check(!CtAppRequest::validToken('', 1), 'missing session/token rejected');
$token = CtAppRequest::token(1);
check(CtAppRequest::validToken($token, 1), 'current form accepted');
check(!CtAppRequest::validToken($token, 2), 'stale form from another organization rejected');
check(!CtAppRequest::validToken(array($token), 1), 'malformed token rejected');
check(!CtAppRequest::validToken(str_repeat('0', 64), 1), 'forged token rejected');
unset($_SESSION['ct_form_secret']);
check(!CtAppRequest::validToken($token, 1), 'previous session rejected');

$gTables = array('aziend' => 'gaz_aziend');
foreach (array('clfoco', 'artico', 'tesdoc', 'tesmov') as $name) {
    $gTables[$name] = 'gaz_001' . $name;
}
$org = array('gazie_company_id' => 1);
check(CtAppRequest::engineMatches($org, 1, $gTables), 'matching fiscal context accepted');
check(!CtAppRequest::engineMatches(array('gazie_company_id' => 2), 1, $gTables), 'impersonated wrong company rejected');
check(!CtAppRequest::engineMatches($org, null, $gTables), 'absent company rejected');
$mixed = $gTables; $mixed['tesmov'] = 'gaz_002tesmov';
check(!CtAppRequest::engineMatches($org, 1, $mixed), 'mixed ledger tables rejected');
check(CtAppRequest::usesEngine('dashboard', 'customer_update'), 'POST cannot bypass fiscal guard via dashboard');
check(CtAppRequest::usesEngine('gaz'), 'embedded engine guarded');
check(!CtAppRequest::usesEngine('progetti', 'project_create'), 'independent ETS operation remains available');
check(!CtAppRequest::canAct('unknown', 1, 'root', true), 'unknown action denied even for admin');
check(!CtAppRequest::canAct('project_create', 0, 'root', true), 'platform console cannot create tenant records');
check(!CtAppRequest::canAct('admin_sub', 1, 'reader', false), 'ordinary user cannot administer subscription');

// Test doubles isolate the GAzie boundary: rejected codes must never reach its writer.
$reads = 0; $writes = 0;
function gaz_dbi_get_row($table, $key, $value) { return array('mascli' => 103, 'masfor' => 212); }
class Anagrafica {
    public function getPartner($code) { global $reads; $reads++; return array('codice' => $code, 'id_anagra' => 5); }
    public function updatePartners($code, $data) { global $writes; $writes++; }
}
check(CtCustomer::find(103000001) !== null, 'customer in its range found');
check(CtSupplier::find(212000001) !== null, 'supplier in its range found');
$readsBefore = $reads;
check(CtCustomer::find(212000001) === null, 'supplier cannot be read as customer');
check(CtSupplier::find(103000001) === null, 'customer cannot be read as supplier');
check(!CtCustomer::update(212000001, array('ragso1' => 'Overwrite')), 'supplier cannot be overwritten through customer action');
check(!CtSupplier::update(103000001, array('ragso1' => 'Overwrite')), 'customer cannot be overwritten through supplier action');
check($writes === 0 && $reads === $readsBefore, 'invalid codes never reach GAzie read/write boundary');
check(CtCustomer::find(102999999) === null && CtCustomer::find(104000000) === null, 'customer range boundaries enforced');

// All actual native action forms must carry the token (including dynamically rendered forms).
foreach (glob(__DIR__ . '/../vendor/gazie/modules/culturets/views/page_*.php') as $view) {
    $source = file_get_contents($view);
    $count = substr_count($source, 'name="_action"');
    if ($count) {
        check(substr_count($source, 'ct_form_token()') === $count, basename($view) . ' protects every action form');
    }
}
exit($failures ? 1 : 0);
