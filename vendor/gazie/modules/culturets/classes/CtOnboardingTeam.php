<?php
/*
 * CulturaETS — onboarding Team step. Composes the slot system (CtSlots) with invitations
 * (CtInvite): invite up to capacity, show clear slot usage, allow skipping invites, never
 * exceed capacity (active + reserved).
 */
require_once(__DIR__ . '/CtSlots.php');
require_once(__DIR__ . '/CtInvite.php');
require_once(__DIR__ . '/CtOnboarding.php');

class CtOnboardingTeam
{
    /**
     * Clear slot usage snapshot for the Team step UI.
     *
     * @param  int $orgId
     * @return array{capacity:int,used:int,reserved:int,available:int}
     */
    public static function slotUsage($orgId)
    {
        $reserved = CtInvite::reservedSlots($orgId);
        return array(
            'capacity' => CtSlots::capacity($orgId),
            'used' => CtSlots::usedSlots($orgId),
            'reserved' => $reserved,
            'available' => CtSlots::availableSlots($orgId, $reserved),
        );
    }

    /**
     * Invite a team member during onboarding (enforces capacity). Marks the TEAM step touched.
     *
     * @param  int    $orgId
     * @param  string $email
     * @param  string $role
     * @return array  Invite result (ok/error/invite_id/token)
     */
    public static function invite($orgId, $email, $role = 'READ_ONLY')
    {
        $res = CtInvite::create($orgId, $email, $role);
        if ($res['ok']) {
            // Record progress on the (optional) TEAM step; does not force completion.
            CtOnboarding::saveStep($orgId, 'TEAM', array('invited' => true));
        }
        return $res;
    }

    /**
     * Skip invites: mark the TEAM step complete without inviting anyone.
     *
     * @param  int $orgId
     * @return bool
     */
    public static function skip($orgId)
    {
        return CtOnboarding::saveStep($orgId, 'TEAM', array('skipped' => true)) !== null;
    }
}
