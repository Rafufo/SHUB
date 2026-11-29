<?php
/*
 * CulturaETS — organization invitations.
 * Tokens are random and stored hashed (SHA-256); the plaintext is returned once (to email).
 * A pending invite reserves a slot (active + reserved <= capacity). Acceptance joins the
 * invite's own organization (no client-supplied tenant → no cross-org abuse) and consumes
 * the reservation. Expired/revoked/accepted tokens are not acceptable.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtRoles.php');
require_once(__DIR__ . '/CtMembership.php');
require_once(__DIR__ . '/CtSlots.php');

class CtInvite
{
    const TTL_DAYS = 7;

    /**
     * Create an invitation. Reserves a slot; fails when capacity (active + reserved) is full.
     *
     * @param  int    $orgId
     * @param  string $email
     * @param  string $role
     * @return array{ok:bool,error:?string,invite_id:int,token:?string}
     */
    public static function create($orgId, $email, $role = 'READ_ONLY')
    {
        $orgId = (int) $orgId;
        if ($orgId <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return array('ok' => false, 'error' => 'invalid_input', 'invite_id' => 0, 'token' => null);
        }
        if (!CtRoles::isValid($role)) {
            $role = 'READ_ONLY';
        }
        // Slot rule: active + reserved cannot exceed capacity; need room for this reservation.
        $reserved = self::reservedSlots($orgId);
        if (CtSlots::availableSlots($orgId, $reserved) < 1) {
            return array('ok' => false, 'error' => 'no_slot', 'invite_id' => 0, 'token' => null);
        }

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $expires = date('Y-m-d H:i:s', time() + self::TTL_DAYS * 86400);

        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_invites` (`org_id`, `email`, `role`, `token_hash`, `status`, `expires_at`, `created_at`) VALUES (?, ?, ?, ?, 'pending', ?, NOW())");
        mysqli_stmt_bind_param($stmt, 'issss', $orgId, $email, $role, $hash, $expires);
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'failed', 'invite_id' => 0, 'token' => null);
        }
        return array('ok' => true, 'error' => null, 'invite_id' => (int) mysqli_insert_id($db), 'token' => $token);
    }

    /**
     * Pending, non-expired invites for an organization (reserved slots).
     *
     * @param  int $orgId
     * @return int
     */
    public static function reservedSlots($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT COUNT(*) FROM `ct_invites` WHERE org_id = ? AND status = 'pending' AND expires_at > NOW()");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 0;
    }

    /**
     * Accept an invitation by its plaintext token. Joins the invite's OWN organization.
     *
     * @param  string $token
     * @return array{ok:bool,error:?string,org_id:int,role:?string,email:?string}
     */
    public static function accept($token)
    {
        if ($token === '' || !ctype_xdigit($token)) {
            return self::acceptErr('invalid_or_expired');
        }
        $hash = hash('sha256', $token);
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT id, org_id, email, role FROM `ct_invites` WHERE token_hash = ? AND status = 'pending' AND expires_at > NOW()");
        mysqli_stmt_bind_param($stmt, 's', $hash);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $inv = $res ? mysqli_fetch_assoc($res) : null;
        if (!$inv) {
            return self::acceptErr('invalid_or_expired');
        }

        $orgId = (int) $inv['org_id'];
        // Capacity guard at accept time (converts a reservation into an active seat).
        if (CtSlots::usedSlots($orgId) >= CtSlots::capacity($orgId)) {
            return self::acceptErr('no_slot');
        }

        // Join the invite's own tenant with the invited email + role (no client-supplied org).
        CtMembership::add($orgId, $inv['email'], $inv['role'], 1);
        CtMembership::setActive($orgId, $inv['email'], 1);

        $upd = mysqli_prepare($db, "UPDATE `ct_invites` SET status = 'accepted', accepted_at = NOW() WHERE id = ?");
        $iid = (int) $inv['id'];
        mysqli_stmt_bind_param($upd, 'i', $iid);
        mysqli_stmt_execute($upd);

        return array('ok' => true, 'error' => null, 'org_id' => $orgId, 'role' => $inv['role'], 'email' => $inv['email']);
    }

    /**
     * Revoke a pending invitation (releases the reserved slot).
     *
     * @param  int $inviteId
     * @return bool
     */
    public static function revoke($inviteId)
    {
        $db = CtDb::conn();
        $inviteId = (int) $inviteId;
        $stmt = mysqli_prepare($db, "UPDATE `ct_invites` SET status = 'revoked' WHERE id = ? AND status = 'pending'");
        mysqli_stmt_bind_param($stmt, 'i', $inviteId);
        return (bool) mysqli_stmt_execute($stmt);
    }

    /**
     * @param  string $code
     * @return array
     */
    private static function acceptErr($code)
    {
        return array('ok' => false, 'error' => $code, 'org_id' => 0, 'role' => null, 'email' => null);
    }
}
