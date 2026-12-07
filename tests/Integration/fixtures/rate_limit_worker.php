<?php

// One rate-limit attempt in its own process and database connection, for
// RateLimiterTest's concurrency tests. Waits until the go file appears so
// every worker attempts at the same moment, then writes '1' when the
// attempt was allowed and '0' when it was rate limited.
//
// Usage: php rate_limit_worker.php <database> <go-file> <result-file>
//          <peer|account> <peer address|account ID> <endpoint>
//          <max attempts> <window seconds>
// Connects with Tests\Support\TestDatabase (the KEEPLORE_TEST_DB_*
// environment), as RateLimiterTest does.

require_once dirname(__DIR__, 2) . '/Support/TestDatabase.php';

use Tests\Support\TestDatabase;

[, $database, $goFile, $resultFile, $mode, $key, $endpoint, $maxAttempts, $windowSeconds] = $argv;

try {
    $db = TestDatabase::connect($database);
    require_once dirname(__DIR__, 3) . '/private/rate_limiter.php';
    $limiter = new RateLimiter($db);

    $deadline = microtime(true) + 10;
    while (!file_exists($goFile)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Timed out waiting for the go file.');
        }
        clearstatcache(true, $goFile);
        usleep(250);
    }

    if ($mode === 'account') {
        $allowed = $limiter->checkAndRecordForAccount((int) $key, $endpoint, (int) $maxAttempts, (int) $windowSeconds);
    } elseif ($mode === 'peer') {
        $_SERVER['REMOTE_ADDR'] = $key;
        $allowed = $limiter->checkAndRecord($endpoint, (int) $maxAttempts, (int) $windowSeconds);
    } else {
        throw new InvalidArgumentException('Unknown mode: ' . $mode);
    }

    file_put_contents($resultFile, $allowed ? '1' : '0');
} catch (Throwable $throwable) {
    file_put_contents($resultFile, 'E: ' . $throwable->getMessage());
    exit(1);
}
