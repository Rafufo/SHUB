<?php
/*
 * CulturaETS — registration flow: validate input and transactionally create the SaaS
 * account, the organization (mapped to a reserved GAzie company id) and the Owner
 * membership, initializing onboarding status. Duplicate email/CF are rejected.
 * Reuses GAzie's fiscal-code validator (no duplicate validation logic).
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtUser.php');
require_once(__DIR__ . '/CtOrganization.php');
require_once(__DIR__ . '/CtMembership.php');

class CtRegistration
{
    /**
     * Register a new organization + owner.
     *
     * @param  array $in email, password, full_name, org_name, cf (optional)
     * @return array{ok:bool,error:?string,user_id:int,org_id:int,company_id:int,status:?string}
     */
    public static function register(array $in)
    {
        $email = isset($in['email']) ? trim((string) $in['email']) : '';
        $password = isset($in['password']) ? (string) $in['password'] : '';
        $fullName = isset($in['full_name']) ? trim((string) $in['full_name']) : '';
        $orgName = isset($in['org_name']) ? trim((string) $in['org_name']) : '';
        $cf = isset($in['cf']) ? strtoupper(trim((string) $in['cf'])) : '';

        $err = self::validate($email, $password, $orgName, $cf);
        if ($err !== null) {
            return self::fail($err);
        }

        // Duplicate checks (email + CF).
        if (CtUser::byEmail($email) !== null) {
            return self::fail('email_taken');
        }
        if ($cf !== '' && CtOrganization::byCf($cf) !== null) {
            return self::fail('cf_taken');
        }

        $db = CtDb::conn();
        mysqli_begin_transaction($db);
        try {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $userId = CtUser::insert($email, $hash, $fullName);
            if ($userId <= 0) {
                mysqli_rollback($db);
                return self::fail('email_taken'); // unique race
            }

            $companyId = CtOrganization::nextCompanyId();
            $orgId = CtOrganization::insert($orgName, $companyId, CtOrganization::STATUS_ONBOARDING, $cf !== '' ? $cf : null);
            if ($orgId <= 0) {
                mysqli_rollback($db);
                return self::fail('cf_taken'); // unique race on CF or mapping
            }

            // Registrant becomes Owner.
            $mid = CtMembership::addOwner($orgId, $email);
            if ($mid <= 0) {
                mysqli_rollback($db);
                return self::fail('failed');
            }

            mysqli_commit($db);
            return array(
                'ok' => true,
                'error' => null,
                'user_id' => $userId,
                'org_id' => $orgId,
                'company_id' => $companyId,
                'status' => CtOrganization::STATUS_ONBOARDING,
            );
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return self::fail('failed');
        }
    }

    /**
     * Validate the registration input. Returns an error code or null when valid.
     *
     * @param  string $email
     * @param  string $password
     * @param  string $orgName
     * @param  string $cf
     * @return string|null
     */
    private static function validate($email, $password, $orgName, $cf)
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'invalid_email';
        }
        if (strlen($password) < 8) {
            return 'weak_password';
        }
        if ($orgName === '') {
            return 'missing_org_name';
        }
        if ($cf !== '') {
            $checkFile = __DIR__ . '/../../../library/include/check.inc.php';
            if (file_exists($checkFile)) {
                require_once($checkFile);
                if (class_exists('check_VATno_TAXcode')) {
                    $validator = new check_VATno_TAXcode();
                    if ($validator->check_TAXcode($cf, 'IT') !== '') {
                        return 'invalid_cf';
                    }
                }
            }
        }
        return null;
    }

    /**
     * @param  string $code
     * @return array
     */
    private static function fail($code)
    {
        return array('ok' => false, 'error' => $code, 'user_id' => 0, 'org_id' => 0, 'company_id' => 0, 'status' => null);
    }
}
