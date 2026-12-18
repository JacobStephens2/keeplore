<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ItemMergeTest extends TestCase
{
    public function test_merge_action_requires_login_and_delegates_to_items(): void
    {
        $merge = (string) file_get_contents(PROJECT_PATH . '/ui/artifacts/merge.php');
        $this->assertStringContainsString('require_login()', $merge);
        $this->assertStringContainsString('->merge($survivor_id, $loser_id)', $merge);
    }
}
