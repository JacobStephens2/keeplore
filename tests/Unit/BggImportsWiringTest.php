<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A queued import only runs if cron starts the worker from the live release,
 * and Settings only shows progress if it can reach the status endpoint.
 */
final class BggImportsWiringTest extends TestCase
{
    public function test_crontab_copy_runs_the_worker_every_minute_from_the_live_release(): void
    {
        $copy = (string) file_get_contents(PRIVATE_PATH . '/crons/crontab-copy.txt');

        $this->assertFileExists(PRIVATE_PATH . '/crons/run_bgg_import_jobs.php');
        $this->assertStringContainsString(
            '* * * * * /usr/bin/php /opt/keeplore/current/private/crons/run_bgg_import_jobs.php >> /opt/keeplore/shared/logs/run_bgg_import_jobs.php.log 2>&1',
            $copy
        );
    }

    public function test_the_import_routes_require_login_and_call_the_import_module(): void
    {
        $queue = (string) file_get_contents(PROJECT_PATH . '/ui/settings/bgg-import.php');
        $status = (string) file_get_contents(PROJECT_PATH . '/ui/settings/bgg-import-status.php');

        $this->assertStringContainsString('->queue()', $queue);
        $this->assertStringContainsString('->status()', $status);
        foreach ([$queue, $status] as $page) {
            $this->assertStringContainsString('new BggImports(', $page);
            $this->assertStringContainsString('require_login()', $page);
        }
    }
}
