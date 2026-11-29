<?php
/*
 * CulturaETS — seed a DEMO tenant + GAzie login for local exploration (dev only).
 * Idempotent. Creates a GAzie admin user on company 1, a CulturaETS organization mapped to it,
 * an owner membership, an active subscription and all module entitlements.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtDb.php');
require($M . '/CtOrganization.php');
require($M . '/CtMembership.php');
require($M . '/CtSubscription.php');
require($M . '/CtEntitlement.php');

// --- Config for the demo login ---
$USER = 'demo';
$PASS = 'Demo1234!';
$COMPANY = 1;            // the fully-seeded GAzie company
$ORG_NAME = 'Associazione Demo CulturaETS';
$AES_SALT = 'CK4OGOAtec0zgbNoCK4OGOAtec0zgbNoCK4OGOAtec0zgbNoCK4OGOAtec0zgbNo';
$AES_IV = 'LQjFLCU3sAVplBC3';
$DEFAULT_AESKEY = 'JnèGCM(ùRp$9ò{-c';

$db = CtDb::conn();

// --- 1) GAzie login user (gaz_admin) ---
$sha = hash('sha256', $PASS);
$pwHash = password_hash($sha, PASSWORD_DEFAULT, array('cost' => 10));
$prepared = openssl_pbkdf2($sha . $USER, $AES_SALT, 16, 1000, 'sha256');
$aesKey = base64_encode(openssl_encrypt($DEFAULT_AESKEY, 'AES-128-CBC', $prepared, OPENSSL_RAW_DATA, $AES_IV));

$exists = mysqli_fetch_row(mysqli_query($db, "SELECT user_id FROM gaz_admin WHERE user_name='" . mysqli_real_escape_string($db, $USER) . "'"));
if ($exists) {
    $uid = (int) $exists[0];
    $stmt = mysqli_prepare($db, "UPDATE gaz_admin SET user_password_hash=?, aes_key=?, user_active=1, Abilit=9, company_id=? WHERE user_id=?");
    mysqli_stmt_bind_param($stmt, 'ssii', $pwHash, $aesKey, $COMPANY, $uid);
    mysqli_stmt_execute($stmt);
    echo "GAzie user '$USER' updated (user_id=$uid)\n";
} else {
    $stmt = mysqli_prepare($db, "INSERT INTO gaz_admin
        (lang, style, skin, Abilit, Access, last_ip, id_anagra, user_firstname, user_lastname, user_name,
         user_password_hash, aes_key, user_email, user_telephone, user_active, user_failed_logins,
         user_registration_datetime, user_registration_ip, company_id, datpas)
        VALUES ('italian','default','default.css', 9, 0, '127.0.0.1', NULL, 'Demo', 'CulturaETS', ?,
         ?, ?, 'demo@example.test', '', 1, 0, NOW(), '127.0.0.1', ?, CURDATE())");
    mysqli_stmt_bind_param($stmt, 'sssi', $USER, $pwHash, $aesKey, $COMPANY);
    if (!mysqli_stmt_execute($stmt)) {
        echo "ERROR creating gaz_admin user: " . mysqli_error($db) . "\n";
        exit(1);
    }
    echo "GAzie user '$USER' created (user_id=" . mysqli_insert_id($db) . ")\n";
}

// --- 1b) GAzie per-module access grants (clone the seeded admin's grants) ---
mysqli_query($db, "INSERT IGNORE INTO gaz_admin_module (adminid, company_id, moduleid, custom_field, access)
    SELECT '" . mysqli_real_escape_string($db, $USER) . "', company_id, moduleid, custom_field, access
    FROM gaz_admin_module WHERE adminid='amministratore'");
echo "GAzie module access granted to '$USER' (cloned from amministratore)\n";

// --- 2) CulturaETS organization mapped to the company ---
$org = CtOrganization::byCompanyId($COMPANY);
if ($org) {
    $orgId = (int) $org['id'];
    echo "CulturaETS org already exists for company $COMPANY (org_id=$orgId)\n";
} else {
    $orgId = CtOrganization::create($ORG_NAME, $COMPANY, 'active');
    echo "CulturaETS org created (org_id=$orgId)\n";
}

// --- 3) Owner membership for the login ---
if (CtMembership::find($orgId, $USER) === null) {
    CtMembership::addOwner($orgId, $USER);
    echo "Owner membership added for '$USER'\n";
} else {
    echo "Owner membership already present\n";
}

// --- 4) Active subscription + all module entitlements ---
CtSubscription::upsert($orgId, array('status' => 'active', 'subscription_id' => 'sub_demo', 'billing_customer_id' => 'cus_demo'));
foreach (array('BASE', 'ETS', 'CULTURA', 'MUSEO', 'BIBLIOTECA', 'REPUTATION_AI') as $code) {
    CtEntitlement::grant($orgId, $code);
}
echo "Active subscription + entitlements (BASE/ETS/CULTURA/MUSEO/BIBLIOTECA/REPUTATION_AI) granted\n";

echo "\nDONE. Login at http://127.0.0.1:8092/  ->  user: $USER  password: $PASS\n";
