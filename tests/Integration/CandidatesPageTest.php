<?php

namespace Tests\Integration;

use DOMDocument;
use DOMXPath;
use Tests\Support\LocalPhpServer;
use Tests\Support\LocalUiRoute;
use Tests\Support\TestDatabase;

require_once __DIR__ . '/MySqlTestCase.php';
require_once __DIR__ . '/../Support/LocalUiRoute.php';
require_once PRIVATE_PATH . '/candidates.php';

final class CandidatesPageTest extends MySqlTestCase
{
    private const ROUTE = '/explore/candidates.php';

    protected function setUp(): void
    {
        parent::setUp();
        TestDatabase::runSql($this->db, file_get_contents(PROJECT_PATH . '/database/local-schema.sql'));
        $this->db->query("INSERT INTO users (id, first_name, last_name, email, username, hashed_password)
            VALUES (1, 'Morgan', 'Vale', 'morgan@example.test', 'morganvale', '')");
        $stmt = $this->db->prepare('INSERT INTO types (id, objectType, user_id) VALUES (10, ?, 1)');
        $typeName = 'Table & <em> game';
        $stmt->bind_param('s', $typeName);
        $stmt->execute();
        $stmt->close();
        $stmt = $this->db->prepare(
            'INSERT INTO games (id, user_id, Title, type_id, Candidate, CandidateGroupDate, SS, MnP, MxP, MnT, MxT)
             VALUES (10, 1, ?, 10, ?, ?, ?, 2, 4, 30, 60)'
        );
        $title = 'Tom & "Jerry" <Classic>';
        $candidate = 'A&é<B> "group"';
        $groupDate = '2001-01-02';
        $sweetSpot = '3 & <em>';
        $stmt->bind_param('ssss', $title, $candidate, $groupDate, $sweetSpot);
        $stmt->execute();
        $stmt->close();
        $this->db->query("INSERT INTO uses (artifact_id, user_id, use_date) VALUES (10, 1, '2001-02-03')");
    }

    public function test_get_uses_surviving_owned_types_and_falls_back_without_writing_the_session(): void
    {
        $this->db->query("INSERT INTO types (id, objectType, user_id) VALUES (11, 'film', 1), (12, 'private', 2)");
        $this->db->query("INSERT INTO games (id, user_id, Title, type_id, Candidate) VALUES
            (11, 1, 'Arrival', 11, 'Jo'), (12, 1, 'Foreign Type', 12, 'Jo'),
            (13, 2, 'Foreign Item', 11, 'Jo'), (14, 1, 'Zero', 11, '0'),
            (15, 1, 'Blank', 11, '  '), (16, 1, 'Missing', 11, NULL)");
        $page = new \CandidatesPage($this->db, 1);
        $session = ['type' => ['11', '12'], 'unrelated' => true];
        $before = $session;
        $view = $page->read('GET', ['showOnline' => 'showOnlyOnline'], $session);

        $this->assertSame(['types' => ['film' => 11, 'Table & <em> game' => 10], 'selected' => ['11']], $view['type_filter']);
        $this->assertSame('', $view['filters']['showOnline']);
        $this->assertSame([11], array_column($view['rows'], 'id'));
        $this->assertFalse($view['search']);
        $this->assertSame($before, $session);

        $session['type'] = ['12'];
        $view = $page->read('GET', [], $session);
        $this->assertSame(['11', '10'], $view['type_filter']['selected']);
        $this->assertSame([11, 10], array_column($view['rows'], 'id'));
        $this->assertSame(['type' => ['12'], 'unrelated' => true], $session);
    }

    public function test_post_filters_the_full_note_and_remembers_only_owned_types(): void
    {
        $this->db->query("INSERT INTO types (id, objectType, user_id) VALUES (20, 'foreign', 2)");
        $this->db->query("INSERT INTO games (id, user_id, Title, type_id, Candidate) VALUES
            (11, 1, 'First', 10, 'aNN Online'), (12, 1, 'Second', 10, 'Jo ONLINE with BEN'),
            (13, 1, 'Third', 10, 'OnLiNe'), (14, 2, 'Private', 10, 'online')");
        $session = ['type' => ['20'], 'user_id' => 2];
        $post = [
            'type' => ['10', '20'],
            'showOnline' => 'showOnlyOnline',
            'removeUserByName' => 'AnN',
            'removeUserByNameTwo' => 'ben',
        ];
        $page = new \CandidatesPage($this->db, 1);
        $view = $page->read('POST', $post, $session);
        $this->assertSame([13], array_column($view['rows'], 'id'));
        $this->assertTrue($view['search']);
        $this->assertSame('showOnlyOnline', $view['filters']['showOnline']);
        $this->assertSame('AnN', $view['filters']['removeUserByName']);
        $this->assertSame('ben', $view['filters']['removeUserByNameTwo']);
        $this->assertSame(['type' => ['10'], 'user_id' => 2], $session);

        $hidden = $page->read('POST', ['type' => ['10'], 'showOnline' => 'hideOnline'], $session);
        $this->assertSame([10], array_column($hidden['rows'], 'id'));
        $this->assertSame('hideOnline', $hidden['filters']['showOnline']);
        $all = $page->read('POST', ['type' => ['10'], 'showOnline' => 'showAll'], $session);
        $this->assertSame('showAll', $all['filters']['showOnline']);
        $this->assertCount(4, $all['rows']);
        $empty = $page->read('POST', [], $session);
        $this->assertSame([], $empty['rows']);
        $this->assertSame(['type' => [], 'user_id' => 2], $session);
        $get = $page->read('GET', [], $session);
        $this->assertSame('', $get['filters']['showOnline']);
        $this->assertSame($all['rows'], $get['rows']);
        $this->assertSame([], $session['type']);
    }

    public function test_rows_keep_the_exact_note_recorded_values_and_owners_legacy_last_use(): void
    {
        $this->db->query("UPDATE games SET type = 'obsolete', MnT = 30, MxT = 31 WHERE id = 10");
        $this->db->query("INSERT INTO games (id, user_id, Title, type_id, Candidate, MxT) VALUES
            (11, 1, 'Short', 10, 'é', 31), (12, 1, 'Unknown', 10, 'Note', NULL)");
        $this->db->query("INSERT INTO responses (Title, user_id, PlayDate) VALUES (10, 1, '2026-03-01')");
        $this->db->query("INSERT INTO uses (artifact_id, user_id, use_date) VALUES (10, 2, '2026-06-01')");
        $session = [];
        $view = (new \CandidatesPage($this->db, 1, '2026-05-30'))->read('GET', [], $session);
        $rows = array_column($view['rows'], null, 'id');
        $this->assertSame([
            'id' => 10,
            'title' => 'Tom & "Jerry" <Classic>',
            'type_name' => 'Table & <em> game',
            'users' => 'A&é',
            'group_and_setting' => '<B> "group"',
            'group_date' => '2001-01-02',
            'mark_group_date' => true,
            'last_use' => '2026-03-01',
            'mark_last_use' => true,
            'sweet_spot' => '3 & <em>',
            'minimum_players' => 2,
            'maximum_players' => 4,
            'average_time' => 30.5,
        ], $rows[10]);
        $this->assertSame('é', $rows[11]['users']);
        $this->assertSame('', $rows[11]['group_and_setting']);
        $this->assertSame(15.5, $rows[11]['average_time']);
        $this->assertSame(0, $rows[12]['average_time']);
        $this->assertSame('', $rows[12]['last_use']);
    }

    public function test_both_marks_use_the_same_inclusive_fractional_cutoff_and_require_real_days(): void
    {
        $this->db->query('UPDATE users SET default_use_interval = 6.25 WHERE id = 1');
        $this->db->query('ALTER TABLE games MODIFY CandidateGroupDate VARCHAR(50)');
        $this->db->query("UPDATE games SET CandidateGroupDate = ' 2026-05-25 18:30:00 ' WHERE id = 10");
        $this->db->query("INSERT INTO games (id, user_id, Title, type_id, Candidate, CandidateGroupDate) VALUES
            (11, 1, 'B', 10, 'One', '2026-05-24'), (12, 1, 'C', 10, 'Two', '2026-05-26'),
            (13, 1, 'D', 10, 'Three', '2026-02-31'), (14, 1, 'E', 10, 'Four', ''),
            (15, 1, 'F', 10, 'Five', NULL), (16, 1, 'G', 10, 'Six', 'not-a-date')");
        $this->db->query("UPDATE uses SET use_date = '2026-05-26' WHERE artifact_id = 10");
        $this->db->query("INSERT INTO uses (artifact_id, user_id, use_date) VALUES
            (11, 1, '2026-05-25'), (12, 1, '2026-05-24')");
        $session = [];
        $view = (new \CandidatesPage($this->db, 1, '2026-06-01'))->read('GET', [], $session);
        $rows = array_column($view['rows'], null, 'id');
        $this->assertSame(' 2026-05-2', $rows[10]['group_date']);
        $this->assertSame([true, false], [$rows[10]['mark_group_date'], $rows[10]['mark_last_use']]);
        $this->assertSame([true, true], [$rows[11]['mark_group_date'], $rows[11]['mark_last_use']]);
        $this->assertSame([false, true], [$rows[12]['mark_group_date'], $rows[12]['mark_last_use']]);
        foreach ([13, 14, 15, 16] as $id) {
            $this->assertFalse($rows[$id]['mark_group_date']);
            $this->assertFalse($rows[$id]['mark_last_use']);
        }
    }

    public function test_the_server_orders_by_type_then_whole_note_then_title_and_keeps_ties_stable(): void
    {
        $this->db->query("INSERT INTO types (id, objectType, user_id) VALUES (11, 'Zoo', 1)");
        $this->db->query("INSERT INTO games (id, user_id, Title, type_id, Candidate) VALUES
            (11, 1, 'Zoo', 10, 'abc Ann'), (12, 1, 'beta', 10, 'ABC ann'),
            (13, 1, 'Alpha', 10, 'ABC ANN'), (14, 1, 'Alpha', 10, 'Abc ann'),
            (15, 1, 'Aardvark', 10, 'ABC Zoe'), (16, 1, 'Film', 11, 'AAA')");
        $session = [];
        $view = (new \CandidatesPage($this->db, 1))->read('GET', [], $session);
        $this->assertSame([10, 13, 14, 12, 11, 15, 16], array_column($view['rows'], 'id'));
    }

    public function test_a_storage_failure_propagates_after_the_type_selection_is_remembered(): void
    {
        $this->db->query('DROP TABLE responses');
        $session = [];
        try {
            (new \CandidatesPage($this->db, 1))->read('POST', ['type' => ['10']], $session);
            $this->fail('Expected the missing responses table to fail the read.');
        } catch (\mysqli_sql_exception $error) {
            $this->assertStringContainsString('responses', $error->getMessage());
            $this->assertSame(['type' => ['10']], $session);
        }
    }

    public function test_the_form_posts_owned_types_and_escaped_filters_with_csrf_and_keeps_the_dropdown_default(): void
    {
        $this->db->query("INSERT INTO types (id, objectType, user_id) VALUES (11, 'film', 1), (12, 'foreign', 2)");
        $this->db->query("INSERT INTO games (id, user_id, Title, type_id, Candidate) VALUES
            (11, 1, 'Film', 11, 'Jo Online'), (12, 2, 'Hidden', 12, 'Lee Online')");
        $this->withRoute(function (LocalPhpServer $server): void {
            $headers = ['X-Test-Login: owner', 'Content-Type: application/x-www-form-urlencoded'];
            $get = $server->request(self::ROUTE, $headers);
            $this->assertSame(200, $get['status'], $get['body']);
            $page = $this->xpath($get['body']);
            $this->assertSame('2 Candidates', $page->evaluate('normalize-space(//main/h1)'));
            $this->assertSame(0, $page->query('//input[@name="showOnline" and @checked]')->length);
            $this->assertSame(2, $page->query('//*[@id="typeCheckboxes"]//input[@checked]')->length);
            $this->assertSame('["10"]', $page->evaluate('string(//*[@id="selectGames"]/@data-type-ids)'));
            $this->assertSame('candidates.php', $page->evaluate('string(//main/form[@method="POST"]/@action)'));
            $this->assertSame('100', $page->evaluate('string(//table[@id="candidates"]/@data-page-length)'));
            $token = $page->evaluate('string(//main/form/input[@name="csrf_token"]/@value)');
            $this->assertNotEmpty($token);
            $this->assertSame(403, $server->request(self::ROUTE, $headers, 'POST', 'csrf_token=wrong')['status']);

            $post = [
                'csrf_token' => $token, 'type' => ['11', '12'], 'showOnline' => 'showOnlyOnline',
                'removeUserByName' => 'Pat & "Jen"', 'removeUserByNameTwo' => '<em>Lee</em>',
            ];
            $response = $server->request(self::ROUTE, $headers, 'POST', http_build_query($post));
            $this->assertSame(200, $response['status'], $response['body']);
            $page = $this->xpath($response['body']);
            $this->assertSame('1 Candidates Match Search Results', $page->evaluate('normalize-space(//main/h1)'));
            $this->assertSame('Item (1)', $page->evaluate('normalize-space(//table[@id="candidates"]/thead/tr/th[5])'));
            $this->assertSame(10, $page->query('//table[@id="candidates"]/tbody/tr/td')->length);
            $this->assertSame('Film', $page->evaluate('normalize-space(//td[@class="artifact"]/a)'));
            $this->assertSame('showOnlyOnline', $page->evaluate('string(//input[@name="showOnline" and @checked]/@value)'));
            foreach (['removeUserByName', 'removeUserByNameTwo'] as $name) {
                $this->assertSame($post[$name], $page->evaluate("string(//input[@name='$name']/@value)"));
            }
            $checks = '//*[@id="typeCheckboxes"]//input';
            $options = '//select[@id="typeOptions"]/option';
            foreach ([$checks, $options] as $control) {
                $ids = $page->query("$control/@value");
                $this->assertSame(['11', '10'], array_map(fn ($id) => $id->value, iterator_to_array($ids)));
            }
            $this->assertSame('11', $page->evaluate("string({$checks}[@checked]/@value)"));
            $this->assertSame('10', $page->evaluate("string({$options}[@selected]/@value)"));
        });
    }

    public function test_stored_values_show_exactly_as_typed(): void
    {
        $this->withRoute(function (LocalPhpServer $server): void {
            $response = $server->request(self::ROUTE, ['X-Test-Login: owner']);
            $this->assertSame(200, $response['status'], $response['body']);
            $this->assertStringContainsString('Tom &amp; &quot;Jerry&quot; &lt;Classic&gt;', $response['body']);

            $page = $this->xpath($response['body']);
            $row = '//table[@id="candidates"]/tbody/tr[1]';
            $this->assertSame('Table & <em> game', trim($page->evaluate("string($row/td[@class='type'])")));
            $this->assertSame('A&é', trim($page->evaluate("string($row/td[@class='users'])")));
            $this->assertSame('<B> "group"', trim($page->evaluate("string($row/td[@class='group_and_setting'])")));
            $this->assertSame('2001-01-02', trim($page->evaluate("string($row/td[contains(@class,'group_date')])")));
            $this->assertSame('Tom & "Jerry" <Classic>', trim($page->evaluate("string($row/td[@class='artifact']/a)")));
            $this->assertSame('/artifacts/edit.php?id=10', $page->evaluate("string($row/td[@class='artifact']/a/@href)"));
            $this->assertSame('2001-02-03', trim($page->evaluate("string($row/td[contains(@class,'mostRecentUse')])")));
            $this->assertSame('3 & <em>', trim($page->evaluate("string($row/td[@class='sweet_spot'])")));
            $this->assertSame('2', trim($page->evaluate("string($row/td[@class='minimum_players'])")));
            $this->assertSame('4', trim($page->evaluate("string($row/td[@class='maximum_players'])")));
            $this->assertSame('45', trim($page->evaluate("string($row/td[@class='average_time'])")));
            $this->assertSame('Table & <em> game', trim($page->evaluate('string(//select[@id="typeOptions"]/option)')));
            $this->assertSame(2, $page->query("$row/td[contains(@class,'date') and contains(@style, 'color: red')]")->length);
            $this->assertSame(0, $page->query('//main//em | //main//classic')->length);
        });
    }

    private function withRoute(callable $exercise): void
    {
        $session = <<<'PHP'
            <?php
            define('DEFAULT_TYPE', 10);
            if (($_SERVER['HTTP_X_TEST_LOGIN'] ?? '') === 'owner') {
                session_start();
                $_SESSION = ['user_id' => 1, 'user_group' => 1, 'player_id' => 100, 'logged_in' => true, 'username' => 'Owner'];
                $_SESSION['csrf_token'] = 'fixture-token';
                session_write_close();
            }
            PHP;
        LocalUiRoute::run(self::ROUTE, $this->db, $session, $exercise);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($document);
    }
}
