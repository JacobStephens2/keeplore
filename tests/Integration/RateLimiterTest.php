<?php

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Seams: RateLimiter::isRateLimited(), RateLimiter::recordAttempt(),
 * RateLimiter::checkAndRecord(), and RateLimiter::checkAndRecordForAccount().
 * A check deletes expired rate_limits rows only for the endpoint passed in.
 * Peer-keyed counts and inserts key the connection peer, not X-Forwarded-For:
 * an IPv6 peer on its /64 network, an IPv4-mapped peer as its IPv4 address.
 * Account-keyed checks key by Account ID regardless of connection peer.
 * Check-and-record is atomic: concurrent attempts admit no more than the limit.
 */
final class RateLimiterTest extends TestCase
{
    private const LOGIN_LIMIT = 5;

    private ?\mysqli $db = null;
    private string $databaseName;

    protected function setUp(): void
    {
        if (!getenv('KEEPLORE_TEST_DB_HOST')) {
            $this->markTestSkipped('Set KEEPLORE_TEST_DB_HOST to run MySQL integration tests.');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->db = new \mysqli(
            getenv('KEEPLORE_TEST_DB_HOST'),
            getenv('KEEPLORE_TEST_DB_USER') ?: 'root',
            getenv('KEEPLORE_TEST_DB_PASSWORD') ?: '',
            '',
            (int) (getenv('KEEPLORE_TEST_DB_PORT') ?: 3306)
        );
        $this->databaseName = 'keeplore_test_' . bin2hex(random_bytes(6));
        $this->db->query('CREATE DATABASE ' . $this->databaseName);
        $this->db->select_db($this->databaseName);
        require_once PRIVATE_PATH . '/rate_limiter.php';
    }

    protected function tearDown(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        if ($this->db !== null) {
            $this->db->query('DROP DATABASE ' . $this->databaseName);
            $this->db->close();
        }
    }

    public function test_a_check_for_one_endpoint_does_not_remove_another_endpoints_rows(): void
    {
        $limiter = new \RateLimiter($this->db);
        $this->db->query(
            "INSERT INTO rate_limits (ip_address, endpoint, attempted_at) VALUES
             ('203.0.113.5', 'login', DATE_SUB(NOW(), INTERVAL 120 SECOND)),
             ('203.0.113.5', 'api', DATE_SUB(NOW(), INTERVAL 120 SECOND)),
             ('203.0.113.5', 'api', NOW())"
        );

        $limiter->isRateLimited('api', 60, 60);

        $this->assertSame('1', $this->countFor('login'));
        $this->assertSame('1', $this->countFor('api'));
    }

    public function test_a_check_counts_the_connection_peer_address_not_x_forwarded_for(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.20';
        $limiter = new \RateLimiter($this->db);
        $this->insertAttempts('198.51.100.20', 'login', 5);

        $this->assertFalse($limiter->isRateLimited('login', 5, 900));

        $this->insertAttempts('203.0.113.10', 'login', 5);

        $this->assertTrue($limiter->isRateLimited('login', 5, 900));
    }

    public function test_two_addresses_in_one_ipv6_64_share_a_count(): void
    {
        $limiter = new \RateLimiter($this->db);
        $this->recordLoginAttemptsFrom($limiter, '2001:db8:a:b::1', self::LOGIN_LIMIT);

        $this->assertTrue($this->loginIsRateLimitedFor($limiter, '2001:db8:a:b:ffff:ffff:ffff:ffff'));
    }

    public function test_addresses_in_different_ipv6_64s_do_not_share_a_count(): void
    {
        $limiter = new \RateLimiter($this->db);
        $this->recordLoginAttemptsFrom($limiter, '2001:db8:a:a:ffff:ffff:ffff:ffff', self::LOGIN_LIMIT);

        $this->assertFalse($this->loginIsRateLimitedFor($limiter, '2001:db8:a:b::1'));
    }

    public function test_an_ipv4_mapped_peer_shares_a_count_with_its_ipv4_address(): void
    {
        $limiter = new \RateLimiter($this->db);
        $this->recordLoginAttemptsFrom($limiter, '203.0.113.7', 3);
        $this->recordLoginAttemptsFrom($limiter, '::ffff:203.0.113.7', self::LOGIN_LIMIT - 3);

        $this->assertTrue($this->loginIsRateLimitedFor($limiter, '::ffff:203.0.113.7'));
        $this->assertTrue($this->loginIsRateLimitedFor($limiter, '203.0.113.7'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('peerKeyProvider')]
    public function test_a_recorded_attempt_stores_the_peers_key_not_x_forwarded_for(string $peer, string $key): void
    {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.20';
        $this->recordLoginAttemptsFrom(new \RateLimiter($this->db), $peer, 1);

        $this->assertSame($key, $this->recordedKey('login'));
    }

    public static function peerKeyProvider(): array
    {
        return [
            'an IPv4 peer keeps its address' => ['203.0.113.10', '203.0.113.10'],
            'an IPv6 peer is its /64 in CIDR form' => ['2001:db8:a:b:1:2:3:4', '2001:db8:a:b::/64'],
            'an IPv4-mapped peer is its IPv4 address' => ['::ffff:203.0.113.7', '203.0.113.7'],
        ];
    }

    public function test_account_rate_limit_blocks_across_remote_addrs_without_affecting_ip_limits(): void
    {
        $limiter = new \RateLimiter($this->db);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';

        $this->assertTrue($limiter->checkAndRecordForAccount(1, 'daily_email', 1, 900));
        $this->assertSame('account:1', $this->recordedKey('daily_email'));

        $_SERVER['REMOTE_ADDR'] = '198.51.100.99';
        $this->assertFalse($limiter->checkAndRecordForAccount(1, 'daily_email', 1, 900));
        $this->assertTrue($limiter->checkAndRecord('api', 1, 60));
    }

    public function test_account_rate_limit_isolates_accounts_and_resets_after_window_expires(): void
    {
        $limiter = new \RateLimiter($this->db);

        $this->assertTrue($limiter->checkAndRecordForAccount(1, 'daily_email', 1, 900, '2026-08-01 12:00:00'));
        $this->assertTrue($limiter->checkAndRecordForAccount(2, 'daily_email', 1, 900, '2026-08-01 12:05:00'));
        $this->assertFalse($limiter->checkAndRecordForAccount(1, 'daily_email', 1, 900, '2026-08-01 12:14:59'));
        $this->assertFalse($limiter->checkAndRecordForAccount(2, 'daily_email', 1, 900, '2026-08-01 12:14:59'));

        // Exact 900-second expiry from 12:00:00 proves the blocked 12:14:59 check did not extend cooldown.
        $this->assertTrue($limiter->checkAndRecordForAccount(1, 'daily_email', 1, 900, '2026-08-01 12:15:00'));
        $this->assertFalse($limiter->checkAndRecordForAccount(2, 'daily_email', 1, 900, '2026-08-01 12:15:00'));
    }

    public function test_concurrent_checks_admit_no_more_than_the_limit(): void
    {
        new \RateLimiter($this->db);
        $this->insertAttempts('203.0.113.10', 'login', self::LOGIN_LIMIT - 1);

        $results = $this->runConcurrentAttempts('peer', '203.0.113.10', 'login', self::LOGIN_LIMIT, 900, 30);

        $this->assertSame(1, $this->allowedCount($results), 'Worker results: ' . implode(',', $results));
        $this->assertSame((string) self::LOGIN_LIMIT, $this->countFor('login'));
    }

    public function test_concurrent_account_checks_admit_no_more_than_the_limit(): void
    {
        new \RateLimiter($this->db);

        $results = $this->runConcurrentAttempts('account', '1', 'daily_email', 1, 900, 20);

        $this->assertSame(1, $this->allowedCount($results), 'Worker results: ' . implode(',', $results));
        $this->assertSame('1', $this->countFor('daily_email'));
    }

    private function allowedCount(array $results): int
    {
        return count(array_filter($results, static fn (string $result): bool => $result === '1'));
    }

    /**
     * Runs $workers attempts at the same moment, each in its own process
     * and database connection, and returns their results: '1' when the
     * attempt was allowed, '0' when it was rate limited.
     */
    private function runConcurrentAttempts(string $mode, string $key, string $endpoint, int $maxAttempts, int $windowSeconds, int $workers): array
    {
        $dir = sys_get_temp_dir() . '/keeplore_rate_limit_' . bin2hex(random_bytes(6));
        mkdir($dir);
        $goFile = $dir . '/go';
        $processes = [];
        try {
            for ($i = 0; $i < $workers; $i++) {
                $logFile = $dir . '/worker-' . $i . '.log';
                $process = proc_open(
                    [
                        PHP_BINARY ?: 'php',
                        __DIR__ . '/fixtures/rate_limit_worker.php',
                        $this->databaseName,
                        $goFile,
                        $dir . '/result-' . $i,
                        $mode,
                        $key,
                        $endpoint,
                        (string) $maxAttempts,
                        (string) $windowSeconds,
                    ],
                    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']],
                    $pipes
                );
                $this->assertIsResource($process, 'Could not start rate-limit worker ' . $i);
                $processes[] = ['process' => $process, 'result' => $dir . '/result-' . $i, 'log' => $logFile];
            }

            file_put_contents($goFile, 'go');

            $results = [];
            foreach ($processes as $i => $worker) {
                $exitCode = proc_close($worker['process']);
                $processes[$i]['process'] = null;
                $result = is_file($worker['result']) ? trim((string) file_get_contents($worker['result'])) : '';
                if ($exitCode !== 0 || ($result !== '0' && $result !== '1')) {
                    $this->fail(
                        'Rate-limit worker ' . $i . ' exited ' . $exitCode . ' with result "' . $result . '": '
                        . (string) file_get_contents($worker['log'])
                    );
                }
                $results[] = $result;
            }

            return $results;
        } finally {
            if (!is_file($goFile)) {
                file_put_contents($goFile, 'go');
            }
            foreach ($processes as $worker) {
                if (($worker['process'] ?? null) !== null) {
                    proc_close($worker['process']);
                }
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    private function recordLoginAttemptsFrom(\RateLimiter $limiter, string $peer, int $count): void
    {
        $_SERVER['REMOTE_ADDR'] = $peer;
        for ($i = 0; $i < $count; $i++) {
            $limiter->recordAttempt('login');
        }
    }

    private function loginIsRateLimitedFor(\RateLimiter $limiter, string $peer): bool
    {
        $_SERVER['REMOTE_ADDR'] = $peer;

        return $limiter->isRateLimited('login', self::LOGIN_LIMIT, 900);
    }

    private function insertAttempts(string $address, string $endpoint, int $count): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO rate_limits (ip_address, endpoint, attempted_at) VALUES (?, ?, NOW())'
        );
        $statement->bind_param('ss', $address, $endpoint);
        for ($i = 0; $i < $count; $i++) {
            $statement->execute();
        }
        $statement->close();
    }

    private function recordedKey(string $endpoint): string
    {
        return $this->scalarFor($endpoint, 'SELECT ip_address FROM rate_limits WHERE endpoint = ?');
    }

    private function countFor(string $endpoint): string
    {
        return $this->scalarFor($endpoint, 'SELECT COUNT(*) FROM rate_limits WHERE endpoint = ?');
    }

    private function scalarFor(string $endpoint, string $sql): string
    {
        $statement = $this->db->prepare($sql);
        $statement->bind_param('s', $endpoint);
        $statement->execute();
        $value = $statement->get_result()->fetch_row()[0];
        $statement->close();

        return $value;
    }
}
