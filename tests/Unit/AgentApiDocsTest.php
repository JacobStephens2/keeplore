<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once PROJECT_PATH . '/private/agent_api_docs.php';

class AgentApiDocsTest extends TestCase
{
    private function docs(): array
    {
        return agent_api_docs('api.keeplore.app');
    }

    private function endpointsById(): array
    {
        $byId = [];
        foreach ($this->docs()['endpoints'] as $endpoint) {
            $byId[$endpoint['id']] = $endpoint;
        }
        return $byId;
    }

    public function test_catalog_uses_http_for_loopback_hosts(): void
    {
        $this->assertSame('http://127.0.0.1:8788', agent_api_docs('127.0.0.1:8788')['base_url']);
        $this->assertSame('http://localhost:8788', agent_api_docs('localhost:8788')['base_url']);
    }

    public function test_catalog_names_the_live_api_host_and_bearer_auth(): void
    {
        $docs = $this->docs();
        $this->assertSame('https://api.keeplore.app', $docs['base_url']);
        $this->assertSame('Bearer', $docs['auth']['scheme']);
        $this->assertSame('Authorization: Bearer <agent-key>', $docs['auth']['header']);
        $this->assertSame('/settings/agent-keys.php', $docs['auth']['issue_path']);
        $this->assertSame('ak_', $docs['auth']['token_prefix']);
        $this->assertSame('reads plus the kept toggle', $docs['auth']['scope']);
    }

    public function test_catalog_says_a_password_reset_revokes_agent_keys(): void
    {
        $this->assertSame(
            'Resetting the account password revokes all of its agent keys. Create new keys after a reset.',
            $this->docs()['auth']['revoked_on_password_reset']
        );
    }

    public function test_catalog_documents_the_sixty_request_rate_limit(): void
    {
        $docs = $this->docs();
        $this->assertSame(60, $docs['rate_limit']['requests']);
        $this->assertSame(60, $docs['rate_limit']['window_seconds']);
    }

    public function test_catalog_lists_the_agent_read_and_kept_endpoints(): void
    {
        $ids = array_column($this->docs()['endpoints'], 'id');
        $this->assertSame(
            [
                'list-items',
                'show-item',
                'list-uses',
                'list-players',
                'list-proposals',
                'list-types',
                'upcoming-interactions',
                'set-kept',
            ],
            $ids
        );
    }

    public function test_list_items_uses_a_json_body_on_the_collection_endpoint(): void
    {
        $endpoint = $this->endpointsById()['list-items'];
        $this->assertSame('POST', $endpoint['method']);
        $this->assertSame('/artifacts.php', $endpoint['path']);
        $this->assertContains('page', $endpoint['body_fields']);
        $this->assertContains('per_page', $endpoint['body_fields']);
        $this->assertContains('query', $endpoint['body_fields']);
        $this->assertContains('tag', $endpoint['body_fields']);
        $this->assertTrue($endpoint['get_lists_first_page']);
    }

    public function test_list_items_documents_the_collection_filters_from_issue_58(): void
    {
        $endpoint = $this->endpointsById()['list-items'];
        foreach (['kept', 'physical', 'digital', 'secondary_collection', 'type_id', 'fields', 'include'] as $field) {
            $this->assertContains($field, $endpoint['body_fields']);
        }
        $this->assertSame(['basic', 'collection'], $endpoint['fields_values']);
        $this->assertSame(['uses_summary'], $endpoint['include_values']);
        $example = json_decode($endpoint['example_body'], true);
        $this->assertTrue($example['kept']);
        $this->assertSame('collection', $example['fields']);
        $notes = implode(' ', $endpoint['notes']);
        $this->assertStringContainsString('is_kept', $notes);
        $this->assertStringContainsString('plays', $notes);
        $this->assertStringContainsString('last_use', $notes);
    }

    public function test_tag_docs_warn_that_tags_may_be_empty(): void
    {
        $notes = implode(' ', $this->endpointsById()['list-items']['notes']);
        $this->assertStringContainsString('empty', $notes);
    }

    public function test_list_items_documents_the_to_get_rid_of_filter_and_collection_lifecycle_fields(): void
    {
        $endpoint = $this->endpointsById()['list-items'];
        $this->assertContains('to_get_rid_of', $endpoint['body_fields']);
        $notes = implode(' ', $endpoint['notes']);
        $this->assertStringContainsString('to_get_rid_of take true or false', $notes);
        $this->assertStringContainsString('to_get_rid_of is independent of is_kept', $notes);
        $this->assertStringContainsString('interaction_frequency_days', $notes);
        $this->assertStringContainsString('null uses the account default use interval', $notes);
        $this->assertStringContainsString('snoozed_until (YYYY-MM-DD or null)', $notes);
    }

    public function test_players_and_uses_support_filtering_plays_by_person(): void
    {
        $players = $this->endpointsById()['list-players'];
        $this->assertSame('GET', $players['method']);
        $this->assertSame('/players.php', $players['path']);

        $uses = $this->endpointsById()['list-uses'];
        $this->assertContains('player_id', $uses['query_fields']);
        $this->assertStringContainsString('players', implode(' ', $uses['notes']));
    }

    public function test_list_and_show_payloads_include_each_items_tags(): void
    {
        $listNotes = implode(' ', $this->endpointsById()['list-items']['notes']);
        $showNotes = implode(' ', $this->endpointsById()['show-item']['notes']);
        $this->assertStringContainsString('tags', $listNotes);
        $this->assertStringContainsString('tags', $showNotes);
    }

    public function test_show_item_and_uses_are_get_reads(): void
    {
        $item = $this->endpointsById()['show-item'];
        $this->assertSame('GET', $item['method']);
        $this->assertSame('/artifact.php', $item['path']);
        $this->assertContains('id', $item['query_fields']);

        $uses = $this->endpointsById()['list-uses'];
        $this->assertSame('GET', $uses['method']);
        $this->assertSame('/uses.php', $uses['path']);
        $this->assertContains('artifact_id', $uses['query_fields']);
    }

    public function test_proposals_report_uses_glossary_sort_keys(): void
    {
        $endpoint = $this->endpointsById()['list-proposals'];
        $this->assertSame('GET', $endpoint['method']);
        $this->assertSame('/proposals.php', $endpoint['path']);
        $this->assertContains('start', $endpoint['query_fields']);
        $this->assertContains('end', $endpoint['query_fields']);
        $this->assertContains('include_other', $endpoint['query_fields']);
        $this->assertSame(
            ['item_name', 'explicit_declines', 'chose_something_else'],
            $endpoint['sort_values']
        );
    }

    public function test_kept_toggle_is_the_only_write_and_takes_strict_is_kept(): void
    {
        $endpoint = $this->endpointsById()['set-kept'];
        $this->assertSame('POST', $endpoint['method']);
        $this->assertSame('/artifact-kept.php', $endpoint['path']);
        $this->assertSame(['id', 'is_kept'], $endpoint['body_fields']);
        $this->assertSame([0, 1], $endpoint['is_kept_values']);
        $this->assertSame(
            'Agent keys permit reads plus the kept toggle only.',
            $this->docs()['denied_message']
        );
        $this->assertNotContains('set-tags', array_column($this->docs()['endpoints'], 'id'));
    }

    public function test_discovery_map_matches_catalog_paths(): void
    {
        $discovery = agent_api_discovery('api.keeplore.app');
        $this->assertSame(
            'Authorization: Bearer <agent-key> (see /settings/agent-keys.php)',
            $discovery['agent_auth']
        );
        $this->assertSame(
            'https://api.keeplore.app/artifacts.php',
            $discovery['endpoints']['POST /artifacts.php']
        );
        $this->assertSame(
            'https://api.keeplore.app/artifact.php',
            $discovery['endpoints']['GET /artifact.php?id=<id>']
        );
        $this->assertSame(
            'https://api.keeplore.app/artifact-kept.php',
            $discovery['endpoints']['POST /artifact-kept.php']
        );
    }
}
