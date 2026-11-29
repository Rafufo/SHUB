<?php
/*
 * CulturaETS — common REST API foundation (API_PUBLIC_PORTAL.md, SECURITY_PRIVACY.md).
 * Token/app authentication (tokens stored hashed, shown once), tenant scoping (token bound to an
 * organization), scopes, per-minute rate limiting, a stable error envelope, and pagination helpers.
 */
require_once(__DIR__ . '/CtDb.php');

class CtApi
{
    const MAX_PER_PAGE = 100;
    const DEFAULT_PER_PAGE = 20;

    /**
     * Issue a new API token. The raw token is returned ONCE (only its hash is stored).
     *
     * @param  int          $orgId
     * @param  string       $name
     * @param  array<int,string> $scopes
     * @param  int          $ratePerMin
     * @return array{ok:bool,error:?string,id:int,token:?string}
     */
    public static function issueToken($orgId, $name, array $scopes = array(), $ratePerMin = 120)
    {
        $orgId = (int) $orgId;
        $name = trim((string) $name);
        if ($orgId <= 0 || $name === '') {
            return array('ok' => false, 'error' => 'invalid_input', 'id' => 0, 'token' => null);
        }
        $raw = bin2hex(random_bytes(24));
        $hash = hash('sha256', $raw);
        $scopesJson = json_encode(array_values($scopes));
        $rate = max(1, (int) $ratePerMin);
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "INSERT INTO `ct_api_tokens` (`org_id`,`name`,`token_hash`,`scopes`,`rate_limit_per_min`,`active`,`created_at`) VALUES (?,?,?,?,?,1,NOW())");
        mysqli_stmt_bind_param($stmt, 'isssi', $orgId, $name, $hash, $scopesJson, $rate);
        if (!mysqli_stmt_execute($stmt)) {
            return array('ok' => false, 'error' => 'db_failed', 'id' => 0, 'token' => null);
        }
        return array('ok' => true, 'error' => null, 'id' => (int) mysqli_insert_id($db), 'token' => $raw);
    }

    /**
     * Revoke a token.
     *
     * @return bool
     */
    public static function revokeToken($orgId, $tokenId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $tokenId = (int) $tokenId;
        return (bool) mysqli_query($db, "UPDATE ct_api_tokens SET active=0 WHERE org_id=$orgId AND id=$tokenId");
    }

    /**
     * Authenticate a raw token. Returns the token context (tenant + scopes) or an error.
     *
     * @param  string $rawToken
     * @return array{ok:bool,error:?array,org_id:?int,token_id:?int,scopes:array,rate:int}
     */
    public static function authenticate($rawToken)
    {
        $hash = hash('sha256', (string) $rawToken);
        $db = CtDb::conn();
        $hashE = mysqli_real_escape_string($db, $hash);
        $res = mysqli_query($db, "SELECT id, org_id, scopes, rate_limit_per_min, active FROM ct_api_tokens WHERE token_hash='$hashE' LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return self::authErr('invalid_token');
        }
        if ((int) $row['active'] !== 1) {
            return self::authErr('token_inactive');
        }
        $scopes = $row['scopes'] ? json_decode($row['scopes'], true) : array();
        mysqli_query($db, "UPDATE ct_api_tokens SET last_used_at=NOW() WHERE id=" . (int) $row['id']);
        return array('ok' => true, 'error' => null, 'org_id' => (int) $row['org_id'], 'token_id' => (int) $row['id'], 'scopes' => is_array($scopes) ? $scopes : array(), 'rate' => (int) $row['rate_limit_per_min']);
    }

    /**
     * @param  array  $auth  result of authenticate()
     * @param  string $scope
     * @return bool
     */
    public static function hasScope(array $auth, $scope)
    {
        if (empty($auth['ok'])) {
            return false;
        }
        return in_array('*', $auth['scopes'], true) || in_array($scope, $auth['scopes'], true);
    }

    /**
     * Authenticate + require a scope + apply rate limiting, in one call.
     *
     * @param  string   $rawToken
     * @param  string   $requiredScope
     * @param  int|null $now  unix time (test override)
     * @return array  on success: [ok=>true, org_id, token_id, scopes]; on failure: error envelope
     */
    public static function authorize($rawToken, $requiredScope, $now = null)
    {
        $auth = self::authenticate($rawToken);
        if (!$auth['ok']) {
            return self::error($auth['error']['code'], 'Authentication failed', 401);
        }
        if ($requiredScope !== null && $requiredScope !== '' && !self::hasScope($auth, $requiredScope)) {
            return self::error('insufficient_scope', 'Token lacks required scope: ' . $requiredScope, 403);
        }
        if (!self::consumeRate((int) $auth['token_id'], (int) $auth['rate'], $now)) {
            return self::error('rate_limited', 'Rate limit exceeded', 429);
        }
        return array('ok' => true, 'org_id' => $auth['org_id'], 'token_id' => $auth['token_id'], 'scopes' => $auth['scopes']);
    }

    /**
     * Consume one unit of the per-minute rate budget. Returns false when exceeded.
     *
     * @return bool
     */
    public static function consumeRate($tokenId, $limit, $now = null)
    {
        $tokenId = (int) $tokenId;
        $limit = max(1, (int) $limit);
        $now = $now === null ? time() : (int) $now;
        $window = intdiv($now, 60);
        $db = CtDb::conn();
        mysqli_query($db, "INSERT INTO ct_api_rate_counters (token_id, window_minute, count) VALUES ($tokenId, $window, 1) ON DUPLICATE KEY UPDATE count = count + 1");
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT count FROM ct_api_rate_counters WHERE token_id=$tokenId AND window_minute=$window"));
        $count = $row ? (int) $row[0] : 1;
        return $count <= $limit;
    }

    /**
     * Stable error envelope.
     *
     * @return array{ok:bool,error:array{code:string,message:string,status:int}}
     */
    public static function error($code, $message, $status)
    {
        return array('ok' => false, 'error' => array('code' => (string) $code, 'message' => (string) $message, 'status' => (int) $status));
    }

    /**
     * Normalize pagination params.
     *
     * @return array{page:int,per_page:int,offset:int}
     */
    public static function pagination(array $params)
    {
        $page = isset($params['page']) ? max(1, (int) $params['page']) : 1;
        $perPage = isset($params['per_page']) ? (int) $params['per_page'] : self::DEFAULT_PER_PAGE;
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        return array('page' => $page, 'per_page' => $perPage, 'offset' => ($page - 1) * $perPage);
    }

    /**
     * Standard list envelope.
     *
     * @return array{ok:bool,items:array,page:int,per_page:int,total:int}
     */
    public static function listEnvelope(array $items, $page, $perPage, $total)
    {
        return array('ok' => true, 'items' => $items, 'page' => (int) $page, 'per_page' => (int) $perPage, 'total' => (int) $total);
    }

    private static function authErr($code)
    {
        return array('ok' => false, 'error' => array('code' => $code), 'org_id' => null, 'token_id' => null, 'scopes' => array(), 'rate' => 0);
    }
}
