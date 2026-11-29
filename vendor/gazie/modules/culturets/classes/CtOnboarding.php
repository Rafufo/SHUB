<?php
/*
 * CulturaETS — persistent onboarding state machine + redirect guard.
 * Steps (PRODUCT_SPEC.md §4) are saved one by one and resumable at the exact step.
 * The dashboard/modules are protected until the REQUIRED steps are complete; billing,
 * logout and support remain accessible during onboarding (UX_FLOW.md).
 */
require_once(__DIR__ . '/CtDb.php');

class CtOnboarding
{
    /** Ordered steps. */
    const STEPS = array('ENTE', 'RAPPRESENTANTE', 'PROFILO', 'DOCUMENTI', 'RUNTS', 'CONTABILITA', 'TEAM', 'COMPLETAMENTO');
    /** Steps that must be complete before the dashboard unlocks. */
    const REQUIRED = array('ENTE', 'RAPPRESENTANTE', 'PROFILO', 'CONTABILITA');
    /** Routes reachable during onboarding. */
    const ALLOWED_ROUTES = array('onboarding', 'billing', 'logout', 'support');
    /** Required fields that must be reviewed before onboarding can complete. */
    const REQUIRED_FIELDS = array(
        'ENTE' => array('denominazione', 'cf'),
        'RAPPRESENTANTE' => array('full_name'),
    );

    /**
     * Initialize (idempotent) the onboarding state for an organization.
     *
     * @param  int $orgId
     * @return bool
     */
    public static function init($orgId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "INSERT IGNORE INTO `ct_onboarding_states` (`org_id`, `current_step`, `completed_steps`, `data`, `completed`) VALUES (?, 'ENTE', '[]', '{}', 0)");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        return (bool) mysqli_stmt_execute($stmt);
    }

    /**
     * Read the onboarding state (initializing it if missing).
     *
     * @param  int $orgId
     * @return array{org_id:int,current_step:string,completed_steps:array,data:array,completed:int}
     */
    public static function get($orgId)
    {
        self::init($orgId);
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT current_step, completed_steps, data, completed FROM `ct_onboarding_states` WHERE org_id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        $completedSteps = $row && $row['completed_steps'] ? json_decode($row['completed_steps'], true) : array();
        $data = $row && $row['data'] ? json_decode($row['data'], true) : array();
        return array(
            'org_id' => $orgId,
            'current_step' => $row ? $row['current_step'] : 'ENTE',
            'completed_steps' => is_array($completedSteps) ? $completedSteps : array(),
            'data' => is_array($data) ? $data : array(),
            'completed' => $row ? (int) $row['completed'] : 0,
        );
    }

    /**
     * Save a step's data, mark it complete, advance to the next incomplete step.
     *
     * @param  int    $orgId
     * @param  string $step
     * @param  array  $stepData
     * @return array|null Updated state, or null if the step is invalid
     */
    public static function saveStep($orgId, $step, array $stepData = array())
    {
        if (!in_array($step, self::STEPS, true)) {
            return null;
        }
        $state = self::get($orgId);
        if (!in_array($step, $state['completed_steps'], true)) {
            $state['completed_steps'][] = $step;
        }
        $state['data'][$step] = $stepData;
        $completed = self::allRequiredDone($state['completed_steps']) ? 1 : 0;
        $current = self::firstIncompleteStep($state['completed_steps']);

        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $cs = json_encode(array_values($state['completed_steps']));
        $dj = json_encode($state['data']);
        $stmt = mysqli_prepare($db, "UPDATE `ct_onboarding_states` SET current_step = ?, completed_steps = ?, data = ?, completed = ? WHERE org_id = ?");
        mysqli_stmt_bind_param($stmt, 'sssii', $current, $cs, $dj, $completed, $orgId);
        mysqli_stmt_execute($stmt);
        return self::get($orgId);
    }

    /**
     * The exact step to resume at.
     *
     * @param  int $orgId
     * @return string
     */
    public static function resumeStep($orgId)
    {
        return self::get($orgId)['current_step'];
    }

    /**
     * Are all required steps complete?
     *
     * @param  int $orgId
     * @return bool
     */
    public static function isComplete($orgId)
    {
        return (int) self::get($orgId)['completed'] === 1;
    }

    /**
     * Redirect target for the onboarding guard, or null when the route is allowed.
     * Protected routes are blocked until required steps are complete.
     *
     * @param  int    $orgId
     * @param  string $route Logical route key (e.g. 'dashboard', 'billing', 'logout')
     * @return string|null   'onboarding' when a redirect is required, else null
     */
    public static function guardRedirect($orgId, $route)
    {
        if (self::isComplete($orgId)) {
            return null;
        }
        if (in_array($route, self::ALLOWED_ROUTES, true)) {
            return null;
        }
        return 'onboarding';
    }

    /**
     * DOCUMENTI step: record uploaded document versions. Uploads are processed asynchronously
     * (OCR/extraction may still be running); the step is saved without waiting for processing.
     *
     * @param  int              $orgId
     * @param  array<int,int>   $versionIds
     * @return array|null
     */
    public static function saveDocumentsStep($orgId, array $versionIds)
    {
        $ids = array();
        foreach ($versionIds as $v) {
            $v = (int) $v;
            if ($v > 0) {
                $ids[] = $v;
            }
        }
        return self::saveStep($orgId, 'DOCUMENTI', array('version_ids' => array_values(array_unique($ids))));
    }

    /**
     * Document versions from the DOCUMENTI step whose processing has not finished
     * (still 'uploaded'/'processing'). Empty once the async pipeline has finished them all.
     *
     * @param  int $orgId
     * @return array<int,int>
     */
    public static function documentsPending($orgId)
    {
        $state = self::get($orgId);
        $ids = isset($state['data']['DOCUMENTI']['version_ids']) ? $state['data']['DOCUMENTI']['version_ids'] : array();
        if (empty($ids)) {
            return array();
        }
        $db = CtDb::conn();
        $clean = array();
        foreach ($ids as $v) {
            $clean[] = (int) $v;
        }
        $in = implode(',', $clean);
        $res = mysqli_query($db, "SELECT id FROM ct_document_versions WHERE id IN ($in) AND processing_status NOT IN ('ready','failed')");
        $out = array();
        while ($res && ($r = mysqli_fetch_row($res))) {
            $out[] = (int) $r[0];
        }
        return $out;
    }

    /**
     * RUNTS step: look up the org's CF in the current RUNTS registry and integrate the result.
     * A unique match is recorded as an organization snapshot; ambiguous/not_found are stored
     * for the user to resolve (nothing is fabricated). The step is saved either way.
     *
     * @param  int         $orgId
     * @param  string      $cf
     * @param  string|null $actor
     * @return array lookup result augmented with the integration outcome
     */
    public static function saveRuntsStep($orgId, $cf, $actor = null)
    {
        require_once(__DIR__ . '/CtRuntsLookup.php');
        require_once(__DIR__ . '/CtRuntsSnapshot.php');
        $lk = CtRuntsLookup::byCf($cf);
        $integrated = false;
        $snapshotId = 0;
        if ($lk['status'] === 'unique') {
            $obs = CtRuntsSnapshot::observe($orgId, $cf, $actor);
            $integrated = !empty($obs['ok']);
            $snapshotId = isset($obs['snapshot_id']) ? (int) $obs['snapshot_id'] : 0;
        }
        self::saveStep($orgId, 'RUNTS', array(
            'cf' => $lk['cf'],
            'status' => $lk['status'],
            'integrated' => $integrated,
            'snapshot_id' => $snapshotId,
        ));
        $lk['integrated'] = $integrated;
        $lk['snapshot_id'] = $snapshotId;
        return $lk;
    }

    /**
     * Required fields still needing review before onboarding can complete.
     * Returns a list of 'STEP.field' keys that are missing/empty.
     *
     * @param  int $orgId
     * @return array<int,string>
     */
    public static function reviewRequiredFields($orgId)
    {
        $state = self::get($orgId);
        $missing = array();
        foreach (self::REQUIRED_FIELDS as $step => $fields) {
            $data = isset($state['data'][$step]) && is_array($state['data'][$step]) ? $state['data'][$step] : array();
            foreach ($fields as $f) {
                if (!isset($data[$f]) || trim((string) $data[$f]) === '') {
                    $missing[] = $step . '.' . $f;
                }
            }
        }
        return $missing;
    }

    /**
     * Finalize onboarding and transition to the dashboard. Blocked until all required steps
     * are complete and every required field has been reviewed.
     *
     * @param  int         $orgId
     * @param  string|null $actor
     * @return array{ok:bool,redirect:string,missing:array<int,string>}
     */
    public static function complete($orgId, $actor = null)
    {
        $state = self::get($orgId);
        if (!self::allRequiredDone($state['completed_steps'])) {
            return array('ok' => false, 'redirect' => 'onboarding', 'missing' => self::missingRequiredSteps($state['completed_steps']));
        }
        $missingFields = self::reviewRequiredFields($orgId);
        if (!empty($missingFields)) {
            return array('ok' => false, 'redirect' => 'onboarding', 'missing' => $missingFields);
        }
        // Mark COMPLETAMENTO done and lock in completion (dashboard unlocks).
        self::saveStep($orgId, 'COMPLETAMENTO', array('completed_by' => $actor, 'at' => date('c')));
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        mysqli_query($db, "UPDATE ct_onboarding_states SET completed = 1, current_step = 'COMPLETAMENTO' WHERE org_id = " . $orgId);
        return array('ok' => true, 'redirect' => 'dashboard', 'missing' => array());
    }

    /**
     * @param  array $completedSteps
     * @return array<int,string>
     */
    private static function missingRequiredSteps(array $completedSteps)
    {
        $out = array();
        foreach (self::REQUIRED as $r) {
            if (!in_array($r, $completedSteps, true)) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /**
     * @param  array $completedSteps
     * @return bool
     */
    private static function allRequiredDone(array $completedSteps)
    {
        foreach (self::REQUIRED as $r) {
            if (!in_array($r, $completedSteps, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param  array $completedSteps
     * @return string
     */
    private static function firstIncompleteStep(array $completedSteps)
    {
        foreach (self::STEPS as $s) {
            if (!in_array($s, $completedSteps, true)) {
                return $s;
            }
        }
        return 'COMPLETAMENTO';
    }
}
