<?php

namespace Tests\Integration;

use DOMDocument;
use DOMXPath;
use EditItemPage;
use Items;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LocalPhpServer;
use Tests\Support\LocalUiRoute;

require_once __DIR__ . '/MySqlTestCase.php';
require_once __DIR__ . '/../Support/LocalUiRoute.php';
require_once PRIVATE_PATH . '/classes/Items.php';

final class EditItemPageTest extends MySqlTestCase
{
    private const EDIT = '/artifacts/edit.php';
    private const CREATE = '/artifacts/new.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->runSql(file_get_contents(PROJECT_PATH . '/database/local-schema.sql'));
        $this->runSql(<<<'SQL'
            INSERT INTO users (id, first_name, last_name, email, username, hashed_password,
                default_use_interval, bgg_username, bgg_default_type_id) VALUES
                (1, 'Morgan', 'Vale', 'owner@example.test', 'morganvale', '', 11.5, 'PendingReviewer', 10),
                (2, 'Other', 'Owner', 'other@example.test', 'otherowner', '', 35, 'PrivateReviewer', 20);
            INSERT INTO types (id, objectType, user_id) VALUES
                (10, 'Table game', 1), (11, 'Book & <em>', 1), (20, 'Private Type', 2);
            INSERT INTO games (id, Title, type_id, type, user_id) VALUES
                (100, 'Garden Game', 10, 'Table game', 1), (101, 'garden   game', 10, 'Table game', 1),
                (102, 'Almanac', 11, 'Book & <em>', 1), (103, 'Draft & <em>', 11, 'Book & <em>', 1),
                (104, 'Untyped Item', NULL, NULL, 1), (105, 'GARDEN GAME', 10, 'Table game', 1),
                (200, 'Garden Game', 20, 'Private Type', 2);
            UPDATE games SET image_url = 'https://covers.example.test/garden.png',
                bgg_url = 'https://boardgamegeek.com/boardgame/100/garden',
                bgg_player_votes = 21, bgg_age_basis = 'community', BGG_Rat = '8.00',
                Age = 12, MnP = 2, MxP = 4, MnT = 30, MxT = 60, SS = '3', Notes = 'Stored notes'
                WHERE id = 100;
            INSERT INTO item_tags (user_id, artifact_id, tag) VALUES (1, 100, 'garden');
            INSERT INTO players (id, user_id, FirstName, LastName, FullName) VALUES
                (501, 1, 'Sky', '& <em>', 'Sky & <em>'), (502, 1, 'Ari', '', 'Ari'), (503, 2, 'Private', 'Person', 'Private Person');
            INSERT INTO uses (id, artifact_id, use_date, user_id) VALUES
                (301, 100, '2026-09-01', 1), (302, 100, '2026-10-01', 1),
                (303, 100, '2026-10-01', 1), (304, 103, '2026-10-10', 1), (305, 100, '2026-10-12', 2);
            INSERT INTO uses_players (use_id, player_id, user_id) VALUES
                (303, 501, 1), (303, 502, 1), (305, 503, 2);
            INSERT INTO proposal_outcomes (id, user_id, item_id, proposal_date, outcome, note, chosen_item_name) VALUES
                (401, 1, 100, '2026-09-01', 'explicit_decline', 'Earlier', ''),
                (402, 1, 100, '2026-10-01', 'chose_something_else', 'Stored proposal & <em>', 'Almanac'),
                (403, 1, 104, '2026-10-01', 'explicit_decline', 'Untyped proposal', ''),
                (404, 2, 100, '2026-10-12', 'explicit_decline', 'Private proposal', '');
            INSERT INTO proposal_outcome_players (proposal_id, player_id) VALUES (402, 501), (402, 502), (404, 503);
            INSERT INTO item_bgg_ratings (user_id, artifact_id, bgg_username, rating, comment, is_manual) VALUES
                (1, 100, 'GardenReviewer', 8.5, 'Stored review & <em>', 1),
                (1, 103, 'GardenReviewer', 3, 'Draft namesake review', 0),
                (2, 200, 'PrivateReviewer', 1, 'Private review', 0);
            SQL);
    }

    public function test_read_prepares_the_owners_complete_edit_item_page(): void
    {
        $page = $this->page()->readOrSave(100);

        $this->assertSame('render', $page['status']);
        $this->assertSame([], $page['errors']);
        $this->assertSame('Garden Game', $page['form']['item']['Title']);
        $this->assertSame(['garden'], $page['form']['item']['tags']);
        $this->assertSame(11.5, $page['form']['default_interval']);
        $this->assertSame(['Book & <em>', 'Table game'], array_column($page['form']['types'], 'name'));
        $this->assertSame('https://covers.example.test/garden.png', $page['picture']);
        $this->assertSame('2–4 players, best 3 · 30–60 min · Age 12+', $page['play_facts']);
        $this->assertSame('https://boardgamegeek.com/boardgame/100/garden', $page['bgg_url']);
        $this->assertTrue($page['can_request_bgg_ratings']);
        $this->assertSame([
            ['reviewer' => 'GardenReviewer', 'rating' => '8.5', 'comment' => 'Stored review & <em>'],
            ['reviewer' => 'PendingReviewer', 'rating' => '', 'comment' => ''],
        ], $page['bgg_rating_editors']);
        $this->assertTrue($page['bgg_ratings']['GardenReviewer']['manual']);
        $this->assertSame([303, 302, 301], array_column($page['uses'], 'id'));
        $this->assertSame(['Sky & <em>', 'Ari'], array_column($page['uses'][0]['people'], 'name'));
        $this->assertSame([402, 401], array_column($page['proposal_history'], 'id'));
        $this->assertSame(['Chose something else', 'Explicit decline'], array_column($page['proposal_history'], 'outcome_label'));
        $this->assertSame(['Sky & <em>', 'Ari'], array_column($page['proposal_history'][0]['participants'], 'name'));
        $this->assertSame([101, 105, 102, 103, 104], array_column($page['merge_candidates'], 'id'));
        $this->assertSame([true, true, false, false, false], array_column($page['merge_candidates'], 'same_name'));
    }

    public function test_refusal_displays_draft_fields_with_the_original_items_ratings_and_history(): void
    {
        $stored = $this->page()->readOrSave(100);
        $page = $this->page()->readOrSave(100, $this->refusedForm());

        $this->assertSame('render', $page['status']);
        $this->assertSame(['Interaction Frequency must be a positive number.'], $page['errors']);
        $this->assertSame('Draft & <em>', $page['form']['item']['Title']);
        $this->assertSame('11', $page['form']['item']['type_id']);
        $this->assertSame('new draft notes', $page['form']['item']['Notes']);
        $this->assertSame('0', $page['form']['item']['interaction_frequency_days']);
        $this->assertSame('https://covers.example.test/draft.png', $page['picture']);
        $this->assertSame('2–5 players, best 3 · 30–60 min · Age 12+', $page['play_facts']);
        $this->assertSame('https://boardgamegeek.com/browse/boardgame', $page['bgg_url']);
        $this->assertFalse($page['can_request_bgg_ratings']);
        $this->assertSame([103, 102, 101, 105, 104], array_column($page['merge_candidates'], 'id'));
        $this->assertSame([true, false, false, false, false], array_column($page['merge_candidates'], 'same_name'));
        foreach (['bgg_ratings', 'bgg_rating_editors', 'uses', 'proposal_history'] as $panel) {
            $this->assertSame($stored[$panel], $page[$panel], $panel);
        }
        $this->assertSame($stored, $this->page()->readOrSave(100));
    }

    public function test_an_untyped_item_has_proposal_history_and_review_editors_without_a_link(): void
    {
        $page = $this->page()->readOrSave(104);

        $this->assertSame('render', $page['status']);
        $this->assertNull($page['form']['item']['type_id']);
        $this->assertSame('', $page['play_facts']);
        $this->assertSame([], $page['bgg_ratings']);
        $this->assertSame(['GardenReviewer', 'PendingReviewer'], array_column($page['bgg_rating_editors'], 'reviewer'));
        $this->assertFalse($page['can_request_bgg_ratings']);
        $this->assertSame([403], array_column($page['proposal_history'], 'id'));
    }

    #[DataProvider('refusedTitles')]
    public function test_refused_titles_still_render_the_page(array|null $title, string $error, ?string $displayedTitle): void
    {
        $page = $this->page()->readOrSave(100, ['Title' => $title, 'Notes' => 'Keep the rest of the draft']);

        $this->assertSame('render', $page['status']);
        $this->assertSame([$error], $page['errors']);
        $this->assertSame($displayedTitle, $page['form']['item']['Title']);
        $this->assertSame('Keep the rest of the draft', $page['form']['item']['Notes']);
        $this->assertSame([402, 401], array_column($page['proposal_history'], 'id'));
        $this->assertSame('Garden Game', (new Items($this->db, 1))->find(100)['Title']);
    }

    public static function refusedTitles(): array
    {
        return [
            'array title' => [['draft'], 'Title must be a single value.', 'Garden Game'],
            'null title' => [null, 'Title cannot be blank.', null],
        ];
    }

    public function test_save_changes_only_the_owned_item_and_skips_render_dependencies(): void
    {
        $page = $this->page();
        $this->db->query('RENAME TABLE item_bgg_ratings TO unavailable_ratings');

        $this->assertSame(['status' => 'saved', 'item_id' => 100], $page->readOrSave(100, [
            'Title' => 'Saved title', 'type' => '11', 'tags' => 'new tag', 'item_id' => '200', 'user_id' => '2',
        ]));
        $this->assertSame(['status' => 'saved', 'item_id' => 100], $page->readOrSave(100, []));
        $owned = (new Items($this->db, 1))->find(100);
        $this->assertSame('Saved title', $owned['Title']);
        $this->assertSame(11, $owned['type_id']);
        $this->assertSame(['new tag'], $owned['tags']);
        $this->assertSame('Garden Game', (new Items($this->db, 2))->find(200)['Title']);
    }

    public function test_unavailable_items_are_rejected_and_a_preferences_failure_precedes_writes(): void
    {
        $page = $this->page();
        $this->db->query('RENAME TABLE users TO unavailable_users');

        $this->assertSame(['status' => 'unavailable'], $page->readOrSave(999));
        $this->assertSame(['status' => 'unavailable'], $page->readOrSave(200, ['Title' => 'Attempted write']));
        $this->assertSame('Garden Game', (new Items($this->db, 2))->find(200)['Title']);
        try {
            $page->readOrSave(100, ['Title' => 'Attempted write']);
            $this->fail('The Preferences failure must propagate.');
        } catch (mysqli_sql_exception $error) {
            $this->assertStringContainsString('users', $error->getMessage());
        }
        $this->assertSame('Garden Game', (new Items($this->db, 1))->find(100)['Title']);
    }

    public function test_the_edit_route_renders_and_saves_only_the_signed_in_owners_item(): void
    {
        $this->runRoute(self::EDIT, function (LocalPhpServer $server, array $headers, array $initial): void {
            $url = self::EDIT . '?id=100';
            $html = $this->xpath($initial['body']);
            $token = $html->evaluate('string(//*[@id="editForm"]//input[@name="csrf_token"]/@value)');
            $this->assertNotSame('', $token);
            $this->assertSame('Edit Garden Game', $html->evaluate('string(//main//h1)'));
            $this->assertSame('item-play-facts', $html->evaluate('string(//main//h1/following-sibling::*[1]/@class)'));
            $this->assertSame('https://covers.example.test/garden.png', $html->evaluate('string(//main//img[@class="item-picture"]/@src)'));
            $this->assertSame('10', $html->evaluate('string(//*[@id="type"]/@value)'));
            $this->assertSame(2, $html->query('//*[@id="type_list"]/option')->length);
            $this->assertSame('Book & <em>', $html->evaluate('string(//*[@id="type_list"]/option[1]/@value)'));
            $this->assertSame('11.5', $html->evaluate('string(//*[@id="interaction_frequency_days"]/@placeholder)'));
            $this->assertSame('https://boardgamegeek.com/boardgame/100/garden', $html->evaluate('string(//a[@class="item-bgg-link"]/@href)'));
            $this->assertStringContainsString('From 21 BGG community votes', $html->evaluate('string(//*[@id="MnP-bgg-basis"])'));
            $this->assertSame(0, $html->query('//main//p[@class="item-bgg-basis"]')->length);
            $this->assertSame('GardenReviewer rated it 8.5 out of 10 (entered by hand)', $html->evaluate('string(//figcaption)'));
            $editors = '//form[@action="/artifacts/bgg-rating-save.php"]';
            $requests = '//form[@action="/artifacts/bgg-rating-request.php"]';
            $this->assertSame(2, $html->query($editors)->length);
            $this->assertSame(2, $html->query($requests)->length);
            $this->assertSame(4, $html->query("($editors | $requests)/input[@name='artifact_id'][@value='100']")->length);
            $this->assertSame(4, $html->query("($editors | $requests)/input[@name='csrf_token'][@value='$token']")->length);
            $this->assertSame('8.5', $html->evaluate("string(($editors)[1]//input[@name='rating']/@value)"));
            $this->assertSame('Stored review & <em>', $html->evaluate("string(($editors)[1]//textarea[@name='comment'])"));
            $this->assertSame('PendingReviewer', $html->evaluate("string(($editors)[2]/input[@name='bgg_username']/@value)"));
            $this->assertSame('', $html->evaluate("string(($editors)[2]//input[@name='rating']/@value)"));
            $this->assertSame('/uses/record-edit.php?id=303', $html->evaluate('string((//*[@id="interactionsList"]//td/a)[1]/@href)'));
            $this->assertSame('Sky & <em>, Ari', $html->evaluate('string((//*[@id="interactionsList"]//tr)[2]/td[2])'));
            $this->assertSame('Chose something else', $html->evaluate('string(//*[@id="proposal-history"]//tbody/tr[1]/td[2])'));
            $this->assertSame('Almanac', $html->evaluate('string(//*[@id="proposal-history"]//tbody/tr[1]/td[3])'));
            $this->assertSame('/proposals/edit.php?id=402', $html->evaluate('string((//*[@id="proposal-history"]//tbody//a)[1]/@href)'));
            $this->assertSame('/artifacts/merge.php', $html->evaluate('string(//*[@class="item-merge"]/form/@action)'));
            $this->assertSame('Choose an item', $html->evaluate('string(//*[@id="merge_loser_id"][@required]/option[1][@value=""])'));
            $this->assertSame('garden game (#101) - same name', $html->evaluate('normalize-space(//*[@id="merge_loser_id"]/option[2])'));
            $this->assertSame('yes', $html->evaluate('string(//*[@id="merge_confirm"][@type="checkbox"]/@value)'));
            $this->assertSame($token, $html->evaluate('string(//*[@class="item-merge"]//input[@name="csrf_token"]/@value)'));
            $this->assertSame('save', $html->evaluate('string(//*[@id="editForm"]/@data-shortcut)'));
            foreach (['/shared/js/form-save-shortcut.js', '/artifacts/new-bgg.js'] as $script) {
                $this->assertSame(1, $html->query("//script[starts-with(@src, '$script?')]")->length);
            }

            $blocked = $server->request($url, $headers, 'POST', http_build_query(['Title' => 'Blocked save']));
            $this->assertSame(403, $blocked['status']);
            $this->assertSame('Invalid CSRF token.', $blocked['body']);
            $response = $server->request($url, $headers, 'POST', http_build_query($this->refusedForm() + ['csrf_token' => $token]));
            $this->assertSame(200, $response['status'], $response['body']);
            $html = $this->xpath($response['body']);
            $this->assertSame('Edit Draft & <em>', $html->evaluate('string(//main//h1)'));
            $this->assertSame('Draft & <em>', $html->evaluate('string(//*[@id="Title"]/@value)'));
            $this->assertSame(0, $html->query('//main//em')->length);
            $this->assertStringContainsString('Interaction Frequency must be a positive number.', $response['body']);
            $this->assertSame('https://boardgamegeek.com/browse/boardgame', $html->evaluate('string(//a[@class="item-bgg-link"]/@href)'));
            $this->assertSame(2, $html->query($editors)->length);
            $this->assertSame(0, $html->query($requests)->length);
            $this->assertSame('Draft & <em> (#103) - same name', $html->evaluate('normalize-space(//*[@id="merge_loser_id"]/option[2])'));
            $this->assertSame('Stored proposal & <em>', $html->evaluate('string(//*[@id="proposal-history"]//tbody/tr[1]/td[5])'));
            $this->assertSame('/artifacts/delete.php?id=100', $html->evaluate('string(//*[@id="deleteArtifact"]/a/@href)'));
            $this->assertSame('Garden Game', (new Items($this->db, 1))->find(100)['Title']);

            $saved = $server->request('/artifacts/edit?id=100', $headers, 'POST', http_build_query([
                'Title' => 'Saved title', 'csrf_token' => $token, 'user_id' => '2', 'item_id' => '200',
            ]));
            $this->assertSame(302, $saved['status']);
            $this->assertStringContainsString("Location: $url", $saved['headers']);
            $redirected = $server->request($url, $headers);
            $this->assertSame(200, $redirected['status']);
            $this->assertStringContainsString('The item was updated successfully.', $redirected['body']);
            $this->assertSame('Saved title', $this->xpath($redirected['body'])->evaluate('string(//*[@id="Title"]/@value)'));
            $this->assertSame('Garden Game', (new Items($this->db, 2))->find(200)['Title']);
        });
    }

    public function test_the_edit_route_redirects_missing_ids_and_refuses_inaccessible_ids(): void
    {
        $this->runRoute(self::EDIT, function (LocalPhpServer $server, array $headers, array $initial): void {
            $anonymous = $server->request(self::EDIT . '?id=100');
            $this->assertSame(302, $anonymous['status']);
            $this->assertStringContainsString('Location: /login.php?', $anonymous['headers']);
            $missing = $server->request(self::EDIT, $headers);
            $this->assertSame(302, $missing['status']);
            $this->assertStringContainsString('Location: /artifacts/index.php', $missing['headers']);
            foreach (['id=wrong', 'id[]=100', 'id=-1', 'id=0', 'id=999', 'id=200'] as $query) {
                $this->assertSame(404, $server->request(self::EDIT . '?' . $query, $headers)['status'], $query);
            }
            $token = $this->xpath($initial['body'])->evaluate('string(//*[@id="editForm"]//input[@name="csrf_token"]/@value)');
            $foreign = $server->request(self::EDIT . '?id=200', $headers, 'POST', http_build_query([
                'Title' => 'Attempted write', 'csrf_token' => $token,
            ]));
            $this->assertSame(404, $foreign['status']);
            $this->assertSame('Garden Game', (new Items($this->db, 2))->find(200)['Title']);

            $untyped = $this->xpath($server->request(self::EDIT . '?id=104', $headers)['body']);
            $this->assertSame('', $untyped->evaluate('string(//*[@id="type"]/@value)'));
            $this->assertSame('Untyped proposal', $untyped->evaluate('string(//*[@id="proposal-history"]//td[@class="proposal-note"])'));
        });
    }

    public function test_the_shared_form_preserves_create_types_and_regular_and_inline_responses(): void
    {
        $this->runRoute(self::CREATE, function (LocalPhpServer $server, array $headers, array $initial): void {
            $html = $this->xpath($initial['body']);
            $token = $html->evaluate('string(//main//form//input[@name="csrf_token"]/@value)');
            $this->assertNotSame('', $token);
            $this->assertSame('Book & <em>', $html->evaluate('string(//*[@id="type_search"]/@value)'));
            $this->assertSame('11', $html->evaluate('string(//*[@id="type"]/@value)'));
            $this->assertSame('11.5', $html->evaluate('string(//*[@id="interaction_frequency_days"]/@placeholder)'));
            $this->assertSame(2, $html->query('//*[@id="type_list"]/option')->length);
            $this->assertSame('10', $html->evaluate('string(//*[@id="requestBggData"]/@data-default-type-id)'));
            $this->assertSame('Table game', $html->evaluate('string(//*[@id="requestBggData"]/@data-default-type-name)'));
            $this->assertSame('11', $html->evaluate('string(//*[@id="requestBggData"]/@data-form-default-type-id)'));
            foreach (['bggLookupStatus', 'bggConfirm', 'bggUseMatch', 'bggOtherMatches'] as $id) {
                $this->assertSame(1, $html->query("//main//form//*[@id='$id']")->length, $id);
            }
            foreach (['bgg-default-type.js', 'new-bgg.js'] as $script) {
                $this->assertSame(1, $html->query("//script[starts-with(@src, '/artifacts/$script?')]")->length);
            }

            $refused = $server->request(self::CREATE, $headers, 'POST', http_build_query($this->refusedForm() + ['csrf_token' => $token]));
            $this->assertSame(200, $refused['status']);
            $this->assertStringContainsString('Interaction Frequency must be a positive number.', $refused['body']);
            $this->assertSame('Draft & <em>', $this->xpath($refused['body'])->evaluate('string(//*[@id="Title"]/@value)'));

            $made = $server->request(self::CREATE, $headers, 'POST', http_build_query([
                'Title' => 'Regular creation', 'csrf_token' => $token, 'type' => '11',
            ]));
            $this->assertSame(302, $made['status']);
            $this->assertSame(1, preg_match('~^Location: /artifacts/show\.php\?id=(\d+)\r?$~mi', $made['headers'], $match));
            $items = new Items($this->db, 1);
            $this->assertSame('Regular creation', $items->find((int) $match[1])['Title']);

            $headers[] = 'X-Requested-With: XMLHttpRequest';
            $invalid = $server->request(self::CREATE, $headers, 'POST', http_build_query(['csrf_token' => $token]));
            $this->assertSame(422, $invalid['status']);
            $this->assertSame(['ok' => false, 'message' => 'Title cannot be blank.'], json_decode($invalid['body'], true));
            $made = $server->request(self::CREATE, $headers, 'POST', http_build_query([
                'Title' => 'Inline creation', 'csrf_token' => $token, 'type' => '10',
            ]));
            $this->assertSame(200, $made['status']);
            $this->assertStringContainsString('Content-Type: application/json', $made['headers']);
            $response = json_decode($made['body'], true);
            $this->assertSame(['ok' => true, 'id' => $response['id'], 'Title' => 'Inline creation'], $response);
            $this->assertSame('Inline creation', $items->find($response['id'])['Title']);
        });
    }

    private function runRoute(string $route, callable $exercise): void
    {
        $session = <<<'PHP'
            <?php
            define('DEFAULT_TYPE', 11);
            if (($_SERVER['HTTP_X_TEST_LOGIN'] ?? '') === 'owner') {
                session_start();
                $_SESSION = ['user_id' => 1, 'user_group' => 1, 'player_id' => 501, 'logged_in' => true, 'username' => 'morganvale'];
                session_write_close();
            }
            PHP;
        LocalUiRoute::run($route, $this->db, $session, function (LocalPhpServer $server) use ($route, $exercise): void {
            $path = $route === self::EDIT ? $route . '?id=100' : $route;
            $initial = $server->request($path, ['X-Test-Login: owner']);
            $this->assertSame(200, $initial['status'], $initial['body']);
            $this->assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID=[^;\r\n]+)/mi', $initial['headers'], $cookie));
            $exercise($server, ['Cookie: ' . $cookie[1], 'Content-Type: application/x-www-form-urlencoded'], $initial);
        });
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($document);
    }

    private function refusedForm(): array
    {
        return [
            'Title' => 'Draft & <em>', 'type' => '11', 'Notes' => 'new draft notes', 'MxP' => '5',
            'interaction_frequency_days' => '0', 'image_url' => 'https://covers.example.test/draft.png',
            'bgg_url' => 'https://boardgamegeek.com/browse/boardgame', 'user_id' => '2', 'id' => '103',
        ];
    }

    private function page(): EditItemPage
    {
        require_once PRIVATE_PATH . '/classes/EditItemPage.php';
        return new EditItemPage($this->db, 1);
    }

    private function runSql(string $sql): void
    {
        $this->db->multi_query($sql);
        while ($this->db->more_results()) {
            $this->db->next_result();
        }
    }
}
