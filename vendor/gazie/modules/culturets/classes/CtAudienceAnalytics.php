<?php
/*
 * CulturaETS — publics/audience aggregate analytics (CULTURA_SPEC.md, SECURITY_PRIVACY.md).
 * Aggregates audience figures across events (and education bookings) with project/event/date
 * filters. Works only on COUNTS (minimal PII — no individual-level data); rates are computed by summing
 * numerators and denominators (correct percent aggregation) and are null on zero denominator.
 * Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtFormula.php');

class CtAudienceAnalytics
{
    /**
     * Aggregate audience analytics for an organization with optional filters.
     *
     * @param  int   $orgId
     * @param  array $filters  project_id, event_id, date_from ('Y-m-d'), date_to ('Y-m-d')
     * @return array
     */
    public static function aggregate($orgId, array $filters = array())
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $where = "org_id = $orgId";
        if (isset($filters['project_id']) && $filters['project_id'] !== '') {
            $where .= " AND project_id = " . (int) $filters['project_id'];
        }
        if (isset($filters['event_id']) && $filters['event_id'] !== '') {
            $where .= " AND id = " . (int) $filters['event_id'];
        }
        if (isset($filters['date_from']) && $filters['date_from'] !== '') {
            $where .= " AND start_date >= '" . mysqli_real_escape_string($db, (string) $filters['date_from']) . "'";
        }
        if (isset($filters['date_to']) && $filters['date_to'] !== '') {
            $where .= " AND start_date <= '" . mysqli_real_escape_string($db, (string) $filters['date_to']) . "'";
        }

        $row = mysqli_fetch_assoc(mysqli_query($db, "SELECT
            COUNT(*) events,
            COALESCE(SUM(capacity),0) capacity,
            COALESCE(SUM(actual_participants),0) attendees,
            COALESCE(SUM(first_time),0) first_time,
            COALESCE(SUM(returning),0) returning,
            COALESCE(SUM(local_participants),0) local,
            COALESCE(SUM(cost),0) cost,
            COALESCE(SUM(revenue),0) revenue
            FROM ct_events WHERE $where"));

        $attendees = (float) $row['attendees'];
        $capacity = (float) $row['capacity'];
        $firstTime = (float) $row['first_time'];
        $returning = (float) $row['returning'];
        $local = (float) $row['local'];
        $cost = (float) $row['cost'];

        // Education channel (group bookings): confirmed participants, filtered by project/date via
        // the parent activity when a project filter is set.
        $eduWhere = "b.org_id = $orgId AND b.status IN ('CONFIRMED','DONE')";
        if (isset($filters['date_from']) && $filters['date_from'] !== '') {
            $eduWhere .= " AND b.booking_date >= '" . mysqli_real_escape_string($db, (string) $filters['date_from']) . "'";
        }
        if (isset($filters['date_to']) && $filters['date_to'] !== '') {
            $eduWhere .= " AND b.booking_date <= '" . mysqli_real_escape_string($db, (string) $filters['date_to']) . "'";
        }
        if (isset($filters['project_id']) && $filters['project_id'] !== '') {
            $eduWhere .= " AND a.project_id = " . (int) $filters['project_id'];
        }
        $eduRow = mysqli_fetch_assoc(mysqli_query($db, "SELECT COUNT(*) bookings, COALESCE(SUM(b.participants),0) participants
            FROM ct_group_bookings b JOIN ct_education_activities a ON a.id = b.activity_id AND a.org_id = b.org_id
            WHERE $eduWhere"));

        return array(
            'filters' => $filters,
            'events' => (int) $row['events'],
            'totals' => array(
                'attendees' => (int) $attendees,
                'capacity' => (int) $capacity,
                'first_time' => (int) $firstTime,
                'returning' => (int) $returning,
                'local' => (int) $local,
                'cost' => round($cost, 2),
                'revenue' => round((float) $row['revenue'], 2),
            ),
            'occupation_rate' => CtFormula::occupationRate($attendees, $capacity)['value'],
            'new_audience_rate' => CtFormula::newAudienceRate($firstTime, $attendees)['value'],
            'returning_rate' => CtFormula::returnRate($returning, $attendees)['value'],
            'local_participation_rate' => CtFormula::localParticipationRate($local, $attendees)['value'],
            'cost_per_participant' => CtFormula::costPerParticipant($cost, $attendees)['value'],
            'education' => array(
                'bookings' => (int) $eduRow['bookings'],
                'participants' => (int) $eduRow['participants'],
            ),
        );
    }
}
