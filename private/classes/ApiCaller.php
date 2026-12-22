<?php

require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/AgentKeys.php';
require_once __DIR__ . '/AccountAccessTokens.php';

/**
 * Who an HTTP API request is, from the credentials it carries, and whose
 * data it may act for. A session or an agent key acts for its own user,
 * whatever the request names. The master key has no user of its own: it
 * acts for the existing user a request names, or for no one; naming no
 * user, a request about one Item acts for that Item's owner. An agent key
 * may only read and flip kept (ADR-0002); every other handler asks for its
 * refusal. The caller authenticated by the access-token cookie is
 * refused a cross-site request that changes data; a caller
 * authenticated by an Authorization header (an agent key or the master
 * key) is not.
 */
final class ApiCaller
{
    /** The response fields of every agent-key refusal (ADR-0002). */
    public const AGENT_KEY_REFUSAL = [
        'authenticated' => true,
        'message' => 'Agent keys permit reads plus the kept toggle only.',
    ];

    /** The credential this caller was authenticated by, set only by the factories below. */
    private const ACCESS_TOKEN = 'access_token';
    private const AGENT_KEY = 'agent_key';
    private const MASTER_KEY = 'master_key';

    private function __construct(
        private mysqli $db,
        private ?int $userId,
        private string $credential
    ) {
    }

    /**
     * The caller a request's credentials name, or null when they don't
     * authenticate. $accessToken is the session cookie's access token and
     * $authorization the Authorization header, each null when absent. An
     * access token means a session or nothing. A token issued before the
     * account's password last changed authenticates no one, and does not
     * fall through to another credential. Otherwise a Bearer header means an
     * agent key or nothing; otherwise the header must be the master key.
     */
    public static function fromCredentials(mysqli $db, ?string $accessToken, ?string $authorization): ?self
    {
        if ($accessToken !== null) {
            $identity = AccountAccessTokens::authenticate($db, $accessToken);
            return $identity === null ? null : self::session($db, $identity['user_id']);
        }
        if ($authorization !== null && strncasecmp($authorization, 'Bearer ', 7) === 0) {
            $token = trim(substr($authorization, 7));
            $userId = $token === '' ? null : AgentKeys::userForToken($db, $token);
            return $userId === null ? null : self::agentKey($db, $userId);
        }
        if ($authorization !== null && hash_equals(ARTIFACTS_API_KEY, $authorization)) {
            return self::masterKey($db);
        }
        return null;
    }

    /** A signed-in session, acting for $userId. */
    public static function session(mysqli $db, int $userId): self
    {
        return new self($db, $userId, self::ACCESS_TOKEN);
    }

    /** One of $userId's agent keys, acting for them. */
    public static function agentKey(mysqli $db, int $userId): self
    {
        return new self($db, $userId, self::AGENT_KEY);
    }

    /** The master key, acting for the existing user a request names. */
    public static function masterKey(mysqli $db): self
    {
        return new self($db, null, self::MASTER_KEY);
    }

    /**
     * Whose data the request acts for: the credential's own user, ignoring
     * $requested_user_id. For the master key, the user $requested_user_id
     * names when it is a positive whole number naming an existing user, and
     * null otherwise.
     */
    public function owner($requested_user_id = null): ?int
    {
        if ($this->userId !== null) {
            return $this->userId;
        }
        $user_id = filter_var($requested_user_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($user_id === false) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT id FROM users WHERE id = ?');
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $exists ? $user_id : null;
    }

    /**
     * Whose data a request about the Item $item_id names acts for: as
     * owner() does, except that the master key naming no user
     * ($requested_user_id null) acts for the owner of that Item, or for no
     * one when there is no such Item or $item_id is null.
     */
    public function itemOwner($requested_user_id, ?int $item_id): ?int
    {
        if ($this->userId !== null || $requested_user_id !== null) {
            return $this->owner($requested_user_id);
        }
        if ($item_id === null) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT user_id FROM games WHERE id = ?');
        $stmt->bind_param('i', $item_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row === null ? null : (int) $row['user_id'];
    }

    /** [403, response fields] for an agent key, which may only read and flip kept; null otherwise. */
    public function agentKeyRefusal(): ?array
    {
        if ($this->credential !== self::AGENT_KEY) {
            return null;
        }
        return [403, self::AGENT_KEY_REFUSAL];
    }

    /**
     * [403, response fields] for a cross-site write by the caller
     * authenticated by the access-token cookie, as
     * cross_site_request_refusal() refuses it; null otherwise. A write is
     * POST, PUT, PATCH or DELETE, except a method named in $readMethods,
     * whose handler only reads even though its method is a write method.
     * Reads, and callers authenticated by an Authorization header, are
     * never refused here. same-origin, same-site, none and a missing
     * Sec-Fetch-Site are not cross-site, so Keeplore's own pages and its
     * Android app still write.
     */
    public function crossSiteWriteRefusal(string $method, ?string $fetchSite, array $readMethods = []): ?array
    {
        if ($this->credential !== self::ACCESS_TOKEN) {
            return null;
        }
        $method = strtoupper($method);
        $reads = array_map(fn ($read) => strtoupper((string) $read), $readMethods);
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) || in_array($method, $reads, true)) {
            return null;
        }
        return cross_site_request_refusal($fetchSite, 'change data');
    }
}

?>
