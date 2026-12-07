<?php

// One rate-limit attempt in its own process and database connection, for
// RateLimiterTest's concurrency tests. Waits until the go file appears so
// every worker attempts at the same moment, then writes '1' when the
// attempt was allowed and '0' when it was rate limited.
//
// Usage: php rate_limit_worker.php <database> <go-file> <result-file>
//          <peer|account> <peer address|account ID> <endpoint>
//          <max attempts> <window seconds>
// Connection settings come from the KEEPLORE_TEST_DB_* environment, as in
// RateLimiterTest::setUp().

[, $database, $goFile, $resultFile, $mode, $key, $endpoint, $maxAttempts, $windowSeconds] = $argv;

try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(
        getenv('KEEPLORE_TEST_DB_HOST'),
        getenv('KEEPLORE_TEST_DB_USER') ?: 'root',
        getenv('KEEPLORE_TEST_DB_PASSWORD') ?: '',
        $database,
        (int) (getenv('KEEPLORE_TEST_DB_PORT') ?: 3306)
    );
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
    } else {
        $_SERVER['REMOTE_ADDR'] = $key;
        $allowed = $limiter->checkAndRecord($endpoint, (int) $maxAttempts, (int) $windowSeconds);
    }

    file_put_contents($resultFile, $allowed ? '1' : '0');
} catch (Throwable $throwable) {
    file_put_contents($resultFile, 'E: ' . $throwable->getMessage());
    exit(1);
}
