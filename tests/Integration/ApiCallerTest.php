<?php

namespace Tests\Integration;

use AgentKeys;
use ApiCaller;
use Firebase\JWT\JWT;

require_once __DIR__ . '/MySqlTestCase.php';

/**
 * Seam: ApiCaller, who an HTTP API request is, from the credentials it
 * carries, and whose data it may act for. A session cookie wins, then a
 * Bearer agent key, then the master key, with no fall-through after a
 * failed check. A session and an agent key act for their own user; the
 * master key acts for the existing user it names, or naming none, for the
 * owner of the Item the request names. Only an agent key is refused
 * outside reads and the kept toggle (ADR-0002). Only the caller
 * authenticated by the access-token cookie is refused a cross-site
 * request that changes data.
 */
final class ApiCallerTest extends MySqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->query('CREATE TABLE users (id INT PRIMARY KEY, password_changed_at INT UNSIGNED NULL)');
        $this->db->query('INSERT INTO users (id) VALUES (1), (2)');
        $this->db->query('CREATE TABLE games (id INT PRIMARY KEY, user_id INT NOT NULL)');
        $this->db->query('INSERT INTO games (id, user_id) VALUES (10, 1), (20, 2)');
        $this->db->query('CREATE TABLE agent_api_keys (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            agent_name VARCHAR(100) NOT NULL,
            key_hash VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NULL DEFAULT NULL,
            revoked_at DATETIME NULL DEFAULT NULL
        )');
        require_once PRIVATE_PATH . '/classes/ApiCaller.php';
    }

    /** A session token for $userId, issued by the same interface as login. */
    private function sessionToken(int $userId): string
    {
        return \AccountAccessTokens::issue($userId, 'api.example.test')['token'];
    }

    private function agentKeyHeader(int $userId): string
    {
        return 'Bearer ' . (new AgentKeys($this->db, $userId))->issue('test agent')['token'];
    }

    private function fromCredentials(?string $accessToken, ?string $authorization): ?ApiCaller
    {
        return ApiCaller::fromCredentials($this->db, $accessToken, $authorization);
    }

    public function test_an_access_token_issued_before_the_password_changed_authenticates_no_one(): void
    {
        $changedAt = time() - 10;
        $this->db->query('UPDATE users SET password_changed_at = ' . $changedAt . ' WHERE id = 1');
        $before = JWT::encode([
            'iat' => $changedAt - 1,
            'nbf' => $changedAt - 1,
            'exp' => time() + 3600,
            'user_id' => 1,
        ], JWT_SECRET, 'HS256');
        $this->assertNull($this->fromCredentials($before, $this->agentKeyHeader(1)));
        $this->assertNull($this->fromCredentials($before, ARTIFACTS_API_KEY));
        $this->assertSame(1, $this->fromCredentials($this->sessionToken(1), null)->owner());
        $this->assertSame(2, $this->fromCredentials($this->sessionToken(2), null)->owner(1));
    }

    public function test_a_valid_session_token_acts_for_its_user(): void
    {
        $caller = $this->fromCredentials($this->sessionToken(2), null);

        $this->assertSame(2, $caller->owner(1));
        $this->assertNull($caller->agentKeyRefusal());
    }

    public function test_a_present_invalid_or_empty_cookie_prevents_falling_back_to_other_credentials(): void
    {
        $header = $this->agentKeyHeader(1);

        foreach (['', 'nonsense'] as $token) {
            $this->assertNull($this->fromCredentials($token, $header), $token);
            $this->assertNull($this->fromCredentials($token, ARTIFACTS_API_KEY), $token);
        }
    }

    public function test_a_valid_cookie_takes_precedence_over_agent_and_master_credentials(): void
    {
        foreach ([$this->agentKeyHeader(2), ARTIFACTS_API_KEY] as $authorization) {
            $caller = $this->fromCredentials($this->sessionToken(1), $authorization);

            $this->assertSame(1, $caller->owner(2));
            $this->assertNull($caller->agentKeyRefusal());
        }
    }

    public function test_request_authentication_does_not_require_an_existing_account(): void
    {
        $this->assertSame(999, $this->fromCredentials($this->sessionToken(999), null)->owner());
    }

    public function test_token_storage_failures_are_not_treated_as_invalid_credentials(): void
    {
        $token = $this->sessionToken(1);
        $this->db->query('DROP TABLE users');

        $this->expectException(\mysqli_sql_exception::class);
        $this->fromCredentials($token, ARTIFACTS_API_KEY);
    }

    public function test_an_issued_agent_key_acts_for_its_user_and_is_refused_outside_reads_and_the_kept_toggle(): void
    {
        $caller = $this->fromCredentials(null, $this->agentKeyHeader(2));

        $this->assertSame(2, $caller->owner(1));
        $this->assertSame(
            [403, ['authenticated' => true, 'message' => 'Agent keys permit reads plus the kept toggle only.']],
            $caller->agentKeyRefusal()
        );
    }

    public function test_the_bearer_scheme_is_case_insensitive(): void
    {
        $token = substr($this->agentKeyHeader(1), strlen('Bearer '));

        $this->assertSame(1, $this->fromCredentials(null, 'bearer ' . $token)->owner());
    }

    public function test_a_revoked_or_unknown_agent_key_or_an_empty_bearer_token_gives_no_caller(): void
    {
        $keys = new AgentKeys($this->db, 1);
        $revoked = $keys->issue('revoked');
        $keys->revoke($revoked['id']);

        foreach (['Bearer ' . $revoked['token'], 'Bearer ak_unknown', 'Bearer ', 'Bearer    ', 'Bearer ' . ARTIFACTS_API_KEY] as $header) {
            $this->assertNull($this->fromCredentials(null, $header), $header);
        }
    }

    public function test_the_master_key_acts_for_a_named_existing_user(): void
    {
        $master = $this->fromCredentials(null, ARTIFACTS_API_KEY);

        $this->assertSame(2, $master->owner(2));
        $this->assertNull($master->owner('9'));
        $this->assertNull($master->agentKeyRefusal());
    }

    public function test_a_wrong_master_key_or_no_credentials_give_no_caller(): void
    {
        $this->assertNull($this->fromCredentials(null, ARTIFACTS_API_KEY . 'x'));
        $this->assertNull($this->fromCredentials(null, ''));
        $this->assertNull($this->fromCredentials(null, null));
    }

    public function test_a_session_and_an_agent_key_act_for_their_own_user_whatever_is_requested(): void
    {
        foreach ([ApiCaller::session($this->db, 1), ApiCaller::agentKey($this->db, 1)] as $caller) {
            $this->assertSame(1, $caller->owner());
            $this->assertSame(1, $caller->owner(2));
            $this->assertSame(1, $caller->owner('9'));
            $this->assertSame(1, $caller->owner('nope'));
        }
    }

    public function test_the_master_key_acts_for_the_existing_user_it_names(): void
    {
        $master = ApiCaller::masterKey($this->db);

        $this->assertSame(2, $master->owner(2));
        $this->assertSame(2, $master->owner('2'));
    }

    public function test_the_master_key_acts_for_no_one_when_the_named_user_is_missing_malformed_or_unknown(): void
    {
        $master = ApiCaller::masterKey($this->db);

        foreach ([null, '', '0', '-1', '1.5', 'two', [2], '9'] as $requested) {
            $this->assertNull($master->owner($requested), var_export($requested, true));
        }
    }

    public function test_a_session_and_an_agent_key_act_for_their_own_user_whatever_item_is_named(): void
    {
        foreach ([ApiCaller::session($this->db, 1), ApiCaller::agentKey($this->db, 1)] as $caller) {
            $this->assertSame(1, $caller->itemOwner(null, 20));
            $this->assertSame(1, $caller->itemOwner('2', 20));
            $this->assertSame(1, $caller->itemOwner('nope', 999));
            $this->assertSame(1, $caller->itemOwner(null, null));
        }
    }

    public function test_the_master_key_naming_an_existing_user_acts_for_them_whoever_owns_the_item(): void
    {
        $master = ApiCaller::masterKey($this->db);

        $this->assertSame(2, $master->itemOwner('2', 10));
        $this->assertSame(1, $master->itemOwner(1, 999));
        $this->assertSame(2, $master->itemOwner('2', null));
    }

    public function test_the_master_key_naming_a_malformed_or_unknown_user_acts_for_no_one(): void
    {
        $master = ApiCaller::masterKey($this->db);

        foreach (['', '0', '-1', 'two', [2], '9'] as $requested) {
            $this->assertNull($master->itemOwner($requested, 10), var_export($requested, true));
        }
    }

    public function test_the_master_key_naming_no_user_acts_for_the_owner_of_the_named_item(): void
    {
        $master = ApiCaller::masterKey($this->db);

        $this->assertSame(1, $master->itemOwner(null, 10));
        $this->assertSame(2, $master->itemOwner(null, 20));
        $this->assertNull($master->itemOwner(null, 999));
        $this->assertNull($master->itemOwner(null, null));
    }

    public function test_only_an_agent_key_is_refused(): void
    {
        $this->assertSame(
            [403, ['authenticated' => true, 'message' => 'Agent keys permit reads plus the kept toggle only.']],
            ApiCaller::agentKey($this->db, 1)->agentKeyRefusal()
        );
        $this->assertNull(ApiCaller::session($this->db, 1)->agentKeyRefusal());
        $this->assertNull(ApiCaller::masterKey($this->db)->agentKeyRefusal());
    }

    public function test_only_the_access_token_caller_is_refused_a_cross_site_write(): void
    {
        $refusal = [403, ['message' => 'A cross-site request cannot change data.']];
        $session = ApiCaller::session($this->db, 1);

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->assertSame($refusal, $session->crossSiteWriteRefusal($method, 'cross-site'), $method);
            $this->assertNull(ApiCaller::agentKey($this->db, 1)->crossSiteWriteRefusal($method, 'cross-site'), $method);
            $this->assertNull(ApiCaller::masterKey($this->db)->crossSiteWriteRefusal($method, 'cross-site'), $method);
        }
        $this->assertNull($session->crossSiteWriteRefusal('GET', 'cross-site'));
        $this->assertNull($session->crossSiteWriteRefusal('POST', 'cross-site', ['POST']));
        $this->assertSame($refusal, $session->crossSiteWriteRefusal('PUT', 'cross-site', ['POST']));
        foreach (['same-origin', 'same-site', 'none', null] as $fetchSite) {
            $this->assertNull($session->crossSiteWriteRefusal('POST', $fetchSite), var_export($fetchSite, true));
        }
        $this->assertSame($refusal, $this->fromCredentials($this->sessionToken(1), null)->crossSiteWriteRefusal('POST', 'cross-site'));
        $this->assertNull($this->fromCredentials(null, $this->agentKeyHeader(1))->crossSiteWriteRefusal('POST', 'cross-site'));
        $this->assertNull($this->fromCredentials(null, ARTIFACTS_API_KEY)->crossSiteWriteRefusal('POST', 'cross-site'));
    }
}
