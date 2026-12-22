<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A cross-site cookie request to the collection list or the people
 * search stays a read only because its endpoint file names POST in
 * answer_api_request()'s readMethods. Seam tests re-declare that
 * registration, so the endpoint files themselves are pinned here.
 */
final class ApiReadEndpointsWiringTest extends TestCase
{
    public function test_the_collection_list_endpoint_registers_post_as_a_read(): void
    {
        $endpoint = (string) file_get_contents(PROJECT_PATH . '/api/artifacts.php');

        $this->assertStringContainsString("'POST' => \$list_collection", $endpoint);
        $this->assertStringContainsString("readMethods: ['POST']", $endpoint);
    }

    public function test_the_people_search_endpoint_registers_post_as_a_read(): void
    {
        $endpoint = (string) file_get_contents(PROJECT_PATH . '/api/users.php');

        $this->assertStringContainsString("'POST' => fn (ApiCaller \$caller, array \$request) => search_people_over_api", $endpoint);
        $this->assertStringContainsString("readMethods: ['POST']", $endpoint);
    }
}
