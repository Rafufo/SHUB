<?php
/*
 * CulturaETS — tenant context. Resolves the "current organization" server-side from the
 * authenticated GAzie session (company_id). Every CulturaETS query must scope to the
 * organization returned here; there is no cross-tenant access (ARCHITECTURE.md §4).
 */
require_once(__DIR__ . '/CtOrganization.php');

class CtTenant
{
    /**
     * The current GAzie company id, taken from the authenticated session.
     * GAzie stores it in $_SESSION['company_id'] (default company 1 when absent).
     *
     * @return int|null Company id, or null if there is no authenticated session
     */
    public static function currentCompanyId()
    {
        if (!empty($_SESSION['user_name'])) {
            return isset($_SESSION['company_id']) ? (int) $_SESSION['company_id'] : 1;
        }
        return null;
    }

    /**
     * The current organization, resolved from the session company (1:1 mapping).
     * Pass an explicit company id to resolve out of a web session (tests/CLI/jobs).
     *
     * @param  int|null $companyId Optional explicit company id
     * @return array|null          Organization row, or null if none/not authenticated
     */
    public static function currentOrganization($companyId = null)
    {
        if ($companyId === null) {
            $companyId = self::currentCompanyId();
        }
        if ($companyId === null || (int) $companyId <= 0) {
            return null;
        }
        return CtOrganization::byCompanyId((int) $companyId);
    }

    /**
     * Require a current organization or fail closed (no ambiguous tenant).
     *
     * @param  int|null $companyId
     * @return array               Organization row
     * @throws RuntimeException when no organization can be resolved
     */
    public static function requireOrganization($companyId = null)
    {
        $org = self::currentOrganization($companyId);
        if ($org === null) {
            throw new RuntimeException('No current CulturaETS organization for this context.');
        }
        return $org;
    }
}
