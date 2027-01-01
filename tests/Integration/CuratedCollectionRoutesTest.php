<?php

namespace Tests\Integration;

use Tests\Support\LocalPhpServer;
use Tests\Support\LocalUiRoute;
use Tests\Support\TestDatabase;

require_once __DIR__ . '/MySqlTestCase.php';
require_once __DIR__ . '/../Support/LocalUiRoute.php';

final class CuratedCollectionRoutesTest extends MySqlTestCase
{
    private const LOGIN = <<<'PHP'
        <?php
        if (isset($_SERVER['HTTP_X_TEST_LOGIN'])) {
            session_start();
            $_SESSION = ['user_id' => 1, 'user_group' => 1, 'player_id' => 100, 'logged_in' => true, 'username' => 'Owner'];
            session_write_close();
        }
        PHP;

    protected function setUp(): void
    {
        parent::setUp();
        TestDatabase::runSql($this->db, file_get_contents(PROJECT_PATH . '/database/local-schema.sql'));
        TestDatabase::runSql($this->db, <<<'SQL'
            INSERT INTO users (id, first_name, last_name, email, username, hashed_password) VALUES
                (1, 'Shelf', 'Owner', 'one@example.test', 'owner', ''),
                (2, 'Other', 'Owner', 'two@example.test', 'other', '');
            INSERT INTO types (id, objectType, user_id) VALUES (1, 'table game', 1);
            INSERT INTO games (id, user_id, Title, type_id, is_kept, to_get_rid_of) VALUES
                (10, 1, 'Core & <em>', 1, 1, 0), (11, 1, 'Flagged', 1, 1, 1),
                (12, 1, 'Wishlist', 1, 0, 0), (13, 1, 'Other kept', 1, 1, 0);
            INSERT INTO curated_collections (id, user_id, name) VALUES (1, 1, 'Core'), (2, 2, 'Private');
            INSERT INTO curated_collection_items (collection_id, artifact_id, note) VALUES (1, 10, ''), (1, 12, 'Try & <em>');
            SQL);
    }

    public function test_kept_route_remembers_controls_and_includes_flagged_games_in_the_snapshot_form(): void
    {
        $route = '/collections/kept.php';
        LocalUiRoute::run($route, $this->db, self::LOGIN, function (LocalPhpServer $server) use ($route): void {
            $first = $server->request($route, ['X-Test-Login: owner']);
            $this->assertSame(200, $first['status'], $first['body']);
            $this->assertStringNotContainsString('type="hidden" name="include_to_get_rid_of"', $first['body']);
            $session = $this->sessionCookie($first);
            $changed = $server->request($route . '?include_to_get_rid_of=1&by=tag&target_mode=flat_min&min_per_count=3', $session);
            $this->assertSame(200, $changed['status'], $changed['body']);

            $again = $server->request($route, $session);
            $this->assertSame(200, $again['status'], $again['body']);
            $this->assertStringContainsString('action="/collections/index.php"', $again['body']);
            $this->assertStringContainsString('type="hidden" name="include_to_get_rid_of" value="1"', $again['body']);
            $this->assertStringContainsString('value="flat_min" selected', $again['body']);
            $this->assertStringContainsString('value="tag" selected', $again['body']);
            $this->assertStringContainsString('Flagged', $again['body']);
        });
    }

    public function test_saved_route_preserves_grouping_through_404s_and_restores_the_blank_stored_date(): void
    {
        $route = '/collections/show.php';
        LocalUiRoute::run($route, $this->db, self::LOGIN, function (LocalPhpServer $server) use ($route): void {
            $first = $server->request($route . '?id=1&by=tag&tags=Casual,casual&play_since=2026-01-01', ['X-Test-Login: owner']);
            $this->assertSame(200, $first['status'], $first['body']);
            $this->assertStringContainsString('name="play_since" value="2026-01-01"', $first['body']);
            $this->assertStringContainsString('Since 2026-01-01', $first['body']);
            $this->assertStringContainsString('Core &amp; &lt;em&gt;', $first['body']);
            $this->assertStringContainsString('Try &amp; &lt;em&gt;', $first['body']);
            $this->assertStringContainsString('action="/collections/item.php"', $first['body']);
            $this->assertStringContainsString('data-title="other kept"', $first['body']);
            $this->assertStringContainsString('data-fold="cull-candidates"', $first['body']);
            $session = $this->sessionCookie($first);
            foreach (['', '?id=0', '?id[]=1', '?id=999', '?id=2'] as $query) {
                $this->assertSame(404, $server->request($route . $query, $session)['status'], $query);
            }
            $this->db->query('UPDATE curated_collections SET user_id = 2 WHERE id = 1');
            $this->assertSame(404, $server->request($route . '?id=1&by=none&tags=', $session)['status']);
            $this->db->query('UPDATE curated_collections SET user_id = 1 WHERE id = 1');

            $again = $server->request($route . '?id=1', $session);
            $this->assertSame(200, $again['status'], $again['body']);
            $this->assertStringContainsString('value="tag" selected', $again['body']);
            $this->assertStringContainsString('value="casual"', $again['body']);
            $this->assertStringContainsString('name="play_since" value=""', $again['body']);
            $this->assertStringContainsString('All recorded uses', $again['body']);
        });
    }

    private function sessionCookie(array $response): array
    {
        $this->assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID=[^;\r\n]+)/mi', $response['headers'], $match));
        return ['Cookie: ' . $match[1]];
    }
}
