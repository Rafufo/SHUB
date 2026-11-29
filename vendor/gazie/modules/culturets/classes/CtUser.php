<?php
/*
 * CulturaETS — SaaS account (registrant/owner). Passwords use PHP's modern password_hash().
 */
require_once(__DIR__ . '/CtDb.php');

class CtUser
{
    /**
     * Insert a user (NO transaction management: caller controls the transaction).
     *
     * @param  string $email
     * @param  string $passwordHash Already hashed (password_hash)
     * @param  string $fullName
     * @return int                  New id or 0
     */
    public static function insert($email, $passwordHash, $fullName = '')
    {
        $db = CtDb::conn();
        if ($email === '' || $passwordHash === '') {
            return 0;
        }
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_users` (`email`, `password_hash`, `full_name`, `created_at`) VALUES (?, ?, ?, NOW())");
        mysqli_stmt_bind_param($stmt, 'sss', $email, $passwordHash, $fullName);
        if (!mysqli_stmt_execute($stmt)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
    }

    /**
     * Find a user by email.
     *
     * @param  string $email
     * @return array|null
     */
    public static function byEmail($email)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT id, email, full_name, created_at FROM `ct_users` WHERE email = ?");
        mysqli_stmt_bind_param($stmt, 's', $email);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }
}
