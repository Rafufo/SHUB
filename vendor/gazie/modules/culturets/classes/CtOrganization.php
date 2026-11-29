<?php
/*
 * CulturaETS — Organization (the tenant), mapped 1:1 to a GAzie company.
 * Creation is transactional and the company mapping is unique (DB constraint +
 * explicit check), so a company can back at most one organization.
 */
require_once(__DIR__ . '/CtDb.php');

class CtOrganization
{
    const STATUS_ONBOARDING = 'onboarding';
    const STATUS_ACTIVE     = 'active';
    const STATUS_SUSPENDED  = 'suspended';
    const STATUS_CANCELLED  = 'cancelled';
    const STATUS_ARCHIVED   = 'archived';

    /**
     * Create an organization mapped to a GAzie company, transactionally.
     * Fails (returns 0) if the company is already mapped (unique mapping).
     *
     * @param  string $name           Organization name
     * @param  int    $gazieCompanyId  GAzie company number (1:1)
     * @param  string $status          Initial status
     * @return int                     New organization id, or 0 on failure
     */
    public static function create($name, $gazieCompanyId, $status = self::STATUS_ONBOARDING)
    {
        $db = CtDb::conn();
        $gazieCompanyId = (int) $gazieCompanyId;
        if ($name === '' || $gazieCompanyId <= 0) {
            return 0;
        }

        mysqli_begin_transaction($db);
        try {
            // Explicit uniqueness guard (in addition to the DB unique key).
            if (self::byCompanyId($gazieCompanyId) !== null) {
                mysqli_rollback($db);
                return 0;
            }
            $stmt = mysqli_prepare($db, "INSERT INTO `ct_organizations` (`name`, `status`, `gazie_company_id`, `created_at`) VALUES (?, ?, ?, NOW())");
            mysqli_stmt_bind_param($stmt, 'ssi', $name, $status, $gazieCompanyId);
            if (!mysqli_stmt_execute($stmt)) {
                mysqli_rollback($db);
                return 0;
            }
            $id = (int) mysqli_insert_id($db);
            mysqli_commit($db);
            return $id;
        } catch (\Throwable $e) {
            mysqli_rollback($db);
            return 0;
        }
    }

    /**
     * Insert an organization row (NO transaction management: the caller controls the
     * transaction, e.g. registration). Returns the new id or 0.
     *
     * @param  string      $name
     * @param  int         $gazieCompanyId
     * @param  string      $status
     * @param  string|null $cf
     * @return int
     */
    public static function insert($name, $gazieCompanyId, $status = self::STATUS_ONBOARDING, $cf = null)
    {
        $db = CtDb::conn();
        $gazieCompanyId = (int) $gazieCompanyId;
        if ($name === '' || $gazieCompanyId <= 0) {
            return 0;
        }
        $cf = ($cf === '' ) ? null : $cf;
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_organizations` (`name`, `cf`, `status`, `gazie_company_id`, `created_at`) VALUES (?, ?, ?, ?, NOW())");
        mysqli_stmt_bind_param($stmt, 'sssi', $name, $cf, $status, $gazieCompanyId);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
    }

    /**
     * Resolve an organization by fiscal code (CF).
     *
     * @param  string $cf
     * @return array|null
     */
    public static function byCf($cf)
    {
        if ($cf === '' || $cf === null) {
            return null;
        }
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT id, name, cf, status, gazie_company_id, created_at, updated_at FROM `ct_organizations` WHERE cf = ?");
        mysqli_stmt_bind_param($stmt, 's', $cf);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Allocate the next free GAzie company id for a new organization.
     * Reserved range >= 1000 to avoid clashing with existing GAzie companies (1..N).
     *
     * @return int
     */
    public static function nextCompanyId()
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT MAX(gazie_company_id) AS m FROM `ct_organizations`");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        $max = $row && $row['m'] !== null ? (int) $row['m'] : 0;
        return max($max, 999) + 1;
    }

    /**
     * Fetch one organization by id.
     *
     * @param  int $id
     * @return array|null
     */
    /**
     * All organizations (platform-wide), newest first. For the super-admin console.
     *
     * @return array<int,array>
     */
    public static function all()
    {
        $db = CtDb::conn();
        $res = mysqli_query($db, "SELECT id, name, gazie_company_id, status, created_at FROM `ct_organizations` ORDER BY id DESC");
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    public static function find($id)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT id, name, cf, status, gazie_company_id, created_at, updated_at FROM `ct_organizations` WHERE id = ?");
        $id = (int) $id;
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Resolve the organization for a GAzie company (the 1:1 mapping).
     *
     * @param  int $gazieCompanyId
     * @return array|null
     */
    public static function byCompanyId($gazieCompanyId)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT id, name, cf, status, gazie_company_id, created_at, updated_at FROM `ct_organizations` WHERE gazie_company_id = ?");
        $cid = (int) $gazieCompanyId;
        mysqli_stmt_bind_param($stmt, 'i', $cid);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Update mutable fields (name, status).
     *
     * @param  int    $id
     * @param  string $name
     * @param  string $status
     * @return bool
     */
    public static function update($id, $name, $status)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "UPDATE `ct_organizations` SET name = ?, status = ? WHERE id = ?");
        $id = (int) $id;
        mysqli_stmt_bind_param($stmt, 'ssi', $name, $status, $id);
        return (bool) mysqli_stmt_execute($stmt);
    }
}
