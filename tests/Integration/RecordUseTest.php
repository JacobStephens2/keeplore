<?php

namespace Tests\Integration;

use DOMDocument;
use DOMXPath;
use RecordUse;
use Uses;
use Tests\Support\LocalPhpServer;
use Tests\Support\LocalUiRoute;

require_once __DIR__ . '/MySqlTestCase.php';
require_once PRIVATE_PATH . '/record_use.php';
require_once __DIR__ . '/../Support/LocalPhpServer.php';
require_once __DIR__ . '/../Support/LocalUiRoute.php';

final class RecordUseTest extends MySqlTestCase
{
    private const SESSION_PERSON = ['id' => 101, 'name' => 'Jo Smith'];

    private RecordUse $recordUse;
    private Uses $uses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->set_charset('utf8mb4');
        $this->runSql(file_get_contents(__DIR__ . '/fixtures/proposals.sql'));
        $this->runSql(file_get_contents(PROJECT_PATH . '/database/migrations/add-item-tags.sql'));
        $this->db->query('CREATE TABLE uses_players (
            id INT PRIMARY KEY AUTO_INCREMENT,
            use_id INT NOT NULL,
            player_id INT NOT NULL,
            user_id INT NOT NULL,
            UNIQUE KEY use_player (use_id, player_id)
        ) ENGINE=InnoDB');
        $this->recordUse = new RecordUse($this->db, 1, '2026-10-03');
        $this->uses = new Uses($this->db, 1);
    }

    private function runSql(string $sql): void
    {
        $this->db->multi_query($sql);
        do {
            if ($result = $this->db->store_result()) {
                $result->free();
            }
        } while ($this->db->more_results() && $this->db->next_result());
    }

    private function post(array $changes = []): array
    {
        return array_replace([
            'artifact' => ['id' => '10', 'name' => 'Posted Catan'],
            'user' => [['id' => '100', 'name' => ' Sam Lee '], ['id' => '101', 'name' => 'Jo Smith']],
            'useDate' => '2026-10-02',
            'Note' => "Grandma's",
            'NotesTwo' => 'Close game',
            'useCount' => '2',
        ], $changes);
    }

    public function test_the_fresh_form_prefills_an_account_item_and_uses_the_last_recorded_setting_by_id(): void
    {
        $this->db->query("UPDATE users SET default_setting = 'Library' WHERE id = 1");
        $this->db->query("INSERT INTO uses (artifact_id, user_id, use_date, note) VALUES
            (10, 1, '2026-10-01', 'Home'), (10, 1, '2026-09-10', 'Cafe'), (20, 2, '2026-10-02', 'Office')");
        $before = $this->uses->all();

        $this->assertSame([
            'people' => [['id' => 101, 'name' => 'Jo Smith']],
            'date' => '2026-10-03',
            'setting' => 'Cafe',
            'offerPeople' => null,
            'item' => ['id' => 10, 'name' => 'Catan'],
        ], $this->recordUse->form(self::SESSION_PERSON, 10));
        $this->assertSame($before, $this->uses->all());
    }

    public function test_a_fresh_form_distinguishes_empty_null_and_missing_settings_and_inaccessible_items(): void
    {
        $this->db->query("UPDATE users SET default_setting = 'Library' WHERE id = 1");
        $this->db->query("INSERT INTO uses (artifact_id, user_id, use_date, note) VALUES (10, 1, '2026-10-01', '')");

        $unmarkedPerson = ['id' => null, 'name' => 'Jo Smith'];
        $form = $this->recordUse->form($unmarkedPerson, 20);
        $this->assertSame([['id' => null, 'name' => 'Jo Smith']], $form['people']);
        $this->assertSame('', $form['setting']);
        $this->assertNull($form['item']);

        $this->db->query('UPDATE uses SET note = NULL WHERE user_id = 1');
        $form = $this->recordUse->form($unmarkedPerson, 999);
        $this->assertSame('Library', $form['setting']);
        $this->assertNull($form['item']);

        $this->db->query('DELETE FROM uses WHERE user_id = 1');
        $this->assertSame('Library', $this->recordUse->form($unmarkedPerson)['setting']);
    }

    public function test_the_full_form_offers_a_saved_use_group_until_it_is_reopened(): void
    {
        $this->db->query("UPDATE uses SET note = 'Home' WHERE user_id = 1");
        $group = [
            'people' => [['id' => 100, 'name' => 'Sam Lee'], ['id' => 101, 'name' => 'Jo Smith']],
            'useDate' => '2026-10-02',
            'Note' => 'Cabin',
            'savedOn' => '2026-10-03',
        ];
        $fresh = $this->recordUse->form(self::SESSION_PERSON, 10, $group);
        $this->assertSame([['id' => 101, 'name' => 'Jo Smith']], $fresh['people']);
        $this->assertSame('2026-10-03', $fresh['date']);
        $this->assertSame('Home', $fresh['setting']);
        $this->assertSame($group['people'], $fresh['offerPeople']);

        $this->assertSame([
            'people' => $group['people'],
            'date' => '2026-10-02',
            'setting' => 'Cabin',
            'offerPeople' => null,
            'item' => ['id' => 10, 'name' => 'Catan'],
        ], $this->recordUse->form(self::SESSION_PERSON, 10, $group, true));

        foreach ([null, ['people' => []] + $group] as $ineligible) {
            $this->assertSame(
                array_replace($fresh, ['offerPeople' => null]),
                $this->recordUse->form(self::SESSION_PERSON, 10, $ineligible, true)
            );
        }
    }

    public function test_a_reopened_use_group_only_reuses_a_nonempty_date_saved_on_the_app_day(): void
    {
        $group = ['people' => [['id' => 100, 'name' => 'Sam Lee']], 'useDate' => '2026-10-02'];
        foreach ([$group, ['savedOn' => '2026-10-02'] + $group,
            ['savedOn' => '2026-10-03', 'useDate' => ''] + $group] as $saved) {
            $form = $this->recordUse->form(self::SESSION_PERSON, null, $saved, true);

            $this->assertSame($group['people'], $form['people']);
            $this->assertSame('2026-10-03', $form['date']);
            $this->assertSame('', $form['setting']);
            $this->assertNull($form['offerPeople']);
        }
    }

    public function test_the_form_with_a_person_starts_with_that_person_and_lists_the_accounts_items_in_order(): void
    {
        $this->db->query("UPDATE users SET default_setting = 'Library' WHERE id = 1");
        $this->db->query("UPDATE uses SET note = '' WHERE user_id = 1");
        $editedPerson = ['id' => 100, 'name' => 'Sam Lee', 'first_name' => 'Sam'];

        $form = $this->recordUse->formWithPerson(self::SESSION_PERSON, $editedPerson);
        $this->assertSame([
            'people' => [['id' => 100, 'name' => 'Sam Lee'], ['id' => 101, 'name' => 'Jo Smith']],
            'date' => '2026-10-03',
            'setting' => '',
            'items' => [
                ['id' => 12, 'label' => 'Arrival'],
                ['id' => 11, 'label' => 'Azul'],
                ['id' => 10, 'label' => 'Catan'],
                ['id' => 13, 'label' => 'Former possession'],
            ],
        ], $form);

        $this->db->query('UPDATE uses SET note = NULL WHERE user_id = 1');
        foreach ([100, null, 0, -1] as $id) {
            $form = $this->recordUse->formWithPerson(['id' => $id, 'name' => 'Account name'], $editedPerson);
            $this->assertSame([['id' => 100, 'name' => 'Sam Lee']], $form['people']);
            $this->assertSame('Library', $form['setting']);
        }
    }

    public function test_the_full_record_use_route_prefills_the_item_and_renders_the_saved_group_when_asked(): void
    {
        $this->db->query("UPDATE games SET Title = 'Catan & Friends' WHERE id = 10");
        $this->db->query("UPDATE uses SET note = 'Coffee & Cake' WHERE user_id = 1");
        $route = '/uses/record-new.php';
        $form = '//form[contains(@class, "record-use-page")]';

        $this->withFormRoute($route, function (LocalPhpServer $server) use ($route, $form): void {
            $headers = ['Cookie: PHPSESSID=recorduseform'];
            $fresh = $this->renderedPage($server, $route . '?artifact_id=10suffix', $headers);
            $this->assertSame('record-new.php', $fresh->evaluate('string(' . $form . '/@action)'));
            $this->assertPostedFields($fresh, $form, [
                'csrf_token' => 'fixture-token',
                'artifact[name]' => 'Catan & Friends', 'artifact[id]' => '10',
                'user[0][name]' => 'Jo Smith', 'user[0][id]' => '101',
                'useDate' => app_today(), 'useCount' => '1', 'Note' => 'Coffee & Cake', 'NotesTwo' => '',
            ]);
            $this->assertSame('record-new.php?again=1', $fresh->evaluate('string(//a[@class="secondary-link record-again"]/@href)'));
            $this->assertSame('Sam & Lee', $fresh->evaluate('string(//span[@class="record-again-names"])'));

            foreach (['again=0', 'again'] as $again) {
                $reopened = $this->renderedPage($server, $route . '?artifact_id=20&' . $again, $headers);
                $this->assertPostedFields($reopened, $form, [
                    'csrf_token' => 'fixture-token',
                    'artifact[name]' => '', 'artifact[id]' => '',
                    'user[0][name]' => 'Sam & Lee', 'user[0][id]' => '100',
                    'useDate' => '2026-10-02', 'useCount' => '1', 'Note' => 'Home & Garden', 'NotesTwo' => '',
                ]);
                $this->assertSame(0.0, $reopened->evaluate('count(//span[@class="record-again-names"])'));
            }

            $unmarked = $this->renderedPage($server, $route, [
                'Cookie: PHPSESSID=recorduseunmarked', 'X-Test-Unmarked: yes',
            ]);
            $fields = $this->postedFields($unmarked, $form);
            $this->assertSame('0', $fields['user[0][id]']);
            $this->assertSame('Jo Smith', $fields['user[0][name]']);
        });
    }

    public function test_the_edit_user_route_posts_fresh_values_and_offers_the_owners_items(): void
    {
        $this->db->query("UPDATE users SET default_setting = 'Library' WHERE id = 1");
        $this->db->query("UPDATE uses SET note = '' WHERE user_id = 1");
        $route = '/users/edit.php';
        $form = '//form[@id="record-use-form"]';

        $this->withFormRoute($route, function (LocalPhpServer $server) use ($route, $form): void {
            $page = $this->renderedPage($server, $route . '?id=100&again=1');
            $this->assertSame('/uses/record-new.php', $page->evaluate('string(' . $form . '/@action)'));
            $this->assertPostedFields($page, $form, [
                'csrf_token' => 'fixture-token', 'return_to' => 'user-edit', 'return_player_id' => '100',
                'user[0][id]' => '100', 'user[0][name]' => 'Sam Lee',
                'user[1][id]' => '101', 'user[1][name]' => 'Jo Smith',
                'artifact[name]' => '', 'artifact[id]' => '',
                'useDate' => app_today(), 'Note' => '', 'NotesTwo' => '',
            ]);
            $this->assertSame('People: Sam Lee and Jo Smith', $page->evaluate('normalize-space(//p[@class="record-use-people"])'));
            $this->assertSame([
                ['id' => 12, 'label' => 'Arrival'],
                ['id' => 11, 'label' => 'Azul'],
                ['id' => 10, 'label' => 'Catan'],
                ['id' => 13, 'label' => 'Former possession'],
            ], json_decode($page->evaluate('string(//script[@id="record-use-item-options"])'), true));
        });
    }

    private function withFormRoute(string $route, callable $exercise): void
    {
        $this->db->query('ALTER TABLE players ADD G VARCHAR(255), ADD birth_year INT, ADD represents_user_id INT');
        $session = '<?php require_once ' . var_export(PRIVATE_PATH . '/app_day.php', true) . ";\n" . <<<'PHP'
            // A session without a marked Person re-reads its Account during login checks.
            foreach (['SMTP_HOST', 'SMTP_USER', 'SMTP_PASS', 'SMTP_FROM_EMAIL', 'APP_NAME', 'DEV_EMAIL', 'DEV_NAME'] as $name) {
                define($name, '');
            }
            define('SMTP_PORT', 587);
            session_start();
            if (!isset($_SESSION['user_id'])) {
                $_SESSION = [
                    'user_id' => 1, 'user_group' => 1, 'logged_in' => true, 'username' => 'jo',
                    'player_id' => isset($_SERVER['HTTP_X_TEST_UNMARKED']) ? null : 101,
                    'FullName' => 'Jo Smith', 'csrf_token' => 'fixture-token',
                    'record_use_group' => [
                        'people' => [['id' => 100, 'name' => 'Sam & Lee']],
                        'useDate' => '2026-10-02', 'Note' => 'Home & Garden',
                        'savedOn' => app_today(),
                    ],
                ];
            }
            session_write_close();
            PHP;
        LocalUiRoute::run($route, $this->db, $session, $exercise);
    }

    private function renderedPage(LocalPhpServer $server, string $path, array $headers = []): DOMXPath
    {
        $response = $server->request($path, $headers);
        $this->assertSame(200, $response['status'], $response['body']);
        $document = new DOMDocument();
        $document->loadHTML($response['body'], LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($document);
    }

    private function postedFields(DOMXPath $page, string $form): array
    {
        $fields = [];
        foreach ($page->query($form . '//*[@name]') as $field) {
            $fields[$field->getAttribute('name')] = $field->tagName === 'textarea'
                ? $field->textContent
                : $field->getAttribute('value');
        }
        return $fields;
    }

    private function assertPostedFields(DOMXPath $page, string $form, array $expected): void
    {
        $actual = $this->postedFields($page, $form);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    public function test_plain_submit_records_uses_and_answers_with_the_message_and_use_group(): void
    {
        $answer = $this->recordUse->submit($this->post(), false);

        $this->assertSame([
            'status' => 302,
            'json' => null,
            'redirect' => '/uses/record-new.php',
            'session' => [
                'message' => 'The interaction with Posted Catan with 2 people was recorded 2 times.',
                'record_use_group' => [
                    'people' => [['id' => 100, 'name' => 'Sam Lee'], ['id' => 101, 'name' => 'Jo Smith']],
                    'useDate' => '2026-10-02',
                    'Note' => "Grandma's",
                    'savedOn' => '2026-10-03',
                ],
            ],
        ], $answer);
        $saved = $this->uses->all(['since' => '2026-10-02']);
        $this->assertCount(2, $saved);
        foreach ($saved as $use) {
            $this->assertSame(10, $use['item_id']);
            $this->assertSame('2026-10-02', $use['use_date']);
            $this->assertSame("Grandma's", $use['setting']);
            $this->assertSame('Close game', $use['notes']);
            $this->assertSame([100, 101], array_column($use['people'], 'id'));
        }
        $session = array_replace(['record_use_group' => ['old'], 'unrelated' => 'kept'], $answer['session']);
        $this->assertSame($answer['session']['record_use_group'], $session['record_use_group']);
        $this->assertSame('kept', $session['unrelated']);
    }

    public function test_ajax_submit_returns_the_last_new_use_and_the_refreshed_queue_without_session_updates(): void
    {
        $answer = $this->recordUse->submit($this->post(), true);

        $this->assertSame([
            'status' => 200,
            'json' => [
                'ok' => true,
                'message' => 'The interaction with Posted Catan with 2 people was recorded 2 times.',
                'artifact_id' => 10,
                'artifact_name' => 'Posted Catan',
                'artifact_type' => 'board-game',
                'use_id' => 3,
                'use_date' => '2026-10-02',
                'new_use_by_date' => '2027-03-31',
                'most_recent_use_date' => '2026-10-02',
                'is_overdue' => false,
            ],
            'redirect' => null,
            'session' => [],
        ], $answer);
        $this->assertSame(3, $this->uses->find($answer['json']['use_id'])['id']);
        $this->assertCount(2, $this->uses->all(['since' => '2026-10-02']));
        $this->assertSame([100, 101], array_column($this->uses->find(3)['people'], 'id'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPosts')]
    public function test_invalid_submits_write_nothing_and_preserve_the_remembered_group(array $changes, string $message): void
    {
        $before = $this->uses->all();
        foreach ([true, false] as $ajax) {
            $answer = $this->recordUse->submit($this->post($changes), $ajax);
            $this->assertSame($ajax ? [
                'status' => 400, 'json' => ['ok' => false, 'message' => $message],
                'redirect' => null, 'session' => [],
            ] : [
                'status' => 302, 'json' => null, 'redirect' => '/uses/record-new.php',
                'session' => ['message' => $message],
            ], $answer);
            $session = array_replace(['record_use_group' => ['old']], $answer['session']);
            $this->assertSame(['old'], $session['record_use_group']);
            $this->assertSame($before, $this->uses->all());
            $this->assertSame('0', $this->db->query('SELECT COUNT(*) FROM uses_players')->fetch_row()[0]);
        }
    }

    public static function invalidPosts(): array
    {
        return [
            'missing Item' => [['artifact' => ['id' => '', 'name' => '']], 'Please choose an item.'],
            'foreign Item' => [['artifact' => ['id' => 20]], 'Choose an item from your own items.'],
            'unknown Item' => [['artifact' => ['id' => 999]], 'Choose an item from your own items.'],
            'foreign Person after valid Person' => [['user' => [['id' => 100], ['id' => 200]]], 'Choose people from your own people list.'],
            'unknown Person' => [['user' => [['id' => 999]]], 'Choose people from your own people list.'],
            'negative Person' => [['user' => [['id' => -1]]], 'Choose people from your own people list.'],
            'non scalar Person' => [['user' => [['id' => [100]]]], 'Choose people from your own people list.'],
            'impossible date' => [['useDate' => '2026-02-30'], 'Enter a valid date in YYYY-MM-DD format.'],
            'missing date' => [['useDate' => ''], 'Enter a valid date in YYYY-MM-DD format.'],
            'non text Setting' => [['Note' => ['x']], 'Enter text for the Setting and notes.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('returns')]
    public function test_return_markers_select_the_destination_and_independently_control_group_replacement(
        array $return, string $destination, bool $remember
    ): void {
        foreach ([false, true] as $invalid) {
            $answer = $this->recordUse->submit($this->post($return + ($invalid ? ['useDate' => 'bad'] : [])), false);
            $this->assertSame($destination, $answer['redirect']);
            $this->assertSame(302, $answer['status']);
            $this->assertNull($answer['json']);
            $this->assertSame($remember && !$invalid, array_key_exists('record_use_group', $answer['session']));
            $session = array_replace(['record_use_group' => ['old']], $answer['session']);
            if (!$remember || $invalid) {
                $this->assertSame(['old'], $session['record_use_group']);
                $this->assertSame(['message'], array_keys($answer['session']));
            }
        }
    }

    public static function returns(): array
    {
        return [
            'Edit User positive' => [['return_to' => 'user-edit', 'return_player_id' => '101'], '/users/edit.php?id=101', false],
            'Edit User zero' => [['return_to' => 'user-edit', 'return_player_id' => '0'], '/uses/record-new.php', false],
            'Edit User negative' => [['return_to' => 'user-edit', 'return_player_id' => '-1'], '/uses/record-new.php', false],
            'Edit User missing' => [['return_to' => 'user-edit'], '/uses/record-new.php', false],
            'other marker' => [['return_to' => 'other', 'return_player_id' => '101'], '/uses/record-new.php', true],
            'no marker' => [[], '/uses/record-new.php', true],
        ];
    }

    public function test_the_group_keeps_positive_distinct_people_with_the_first_trimmed_name_and_posted_spelling(): void
    {
        $answer = $this->recordUse->submit($this->post([
            'user' => [
                ['id' => '', 'name' => 'Typed but not picked'],
                ['id' => '100', 'name' => ' First posted name '],
                ['id' => 100, 'name' => 'Later name'],
                ['id' => '101', 'name' => ''],
            ],
            'Note' => '  Cabin  ',
        ]), false);

        $this->assertSame([
            'people' => [['id' => 100, 'name' => 'First posted name'], ['id' => 101, 'name' => '']],
            'useDate' => '2026-10-02', 'Note' => '  Cabin  ', 'savedOn' => '2026-10-03',
        ], $answer['session']['record_use_group']);
        $this->assertSame('The interaction with Posted Catan with 4 people was recorded 2 times.', $answer['session']['message']);
        $this->assertSame([100, 101], array_column($this->uses->find(3)['people'], 'id'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('counts')]
    public function test_number_of_uses_defaults_and_limits_match_both_the_saved_uses_and_message(array $changes, int $count): void
    {
        $post = $this->post($changes);
        if ($changes === []) {
            unset($post['useCount']);
        }
        $answer = $this->recordUse->submit($post, true);
        $this->assertCount($count, $this->uses->all(['since' => '2026-10-02']));
        $this->assertSame($count + 1, $answer['json']['use_id']);
        $this->assertSame('The interaction with Posted Catan with 2 people was recorded'
            . ($count === 1 ? '.' : " $count times."), $answer['json']['message']);
    }

    public static function counts(): array
    {
        return [
            'missing' => [[], 1], 'blank' => [['useCount' => ''], 1],
            'not numeric' => [['useCount' => 'abc'], 1], 'zero' => [['useCount' => '0'], 1],
            'negative' => [['useCount' => '-3'], 1], 'two' => [['useCount' => '2'], 2],
            'maximum' => [['useCount' => '20'], 20], 'over maximum' => [['useCount' => '500'], 20],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('laterHistory')]
    public function test_a_backdated_ajax_save_keeps_a_later_use_or_legacy_play_as_last_use(string $history): void
    {
        $this->runSql($history);
        $answer = $this->recordUse->submit($this->post(['useDate' => '2026-01-02', 'useCount' => '1']), true);

        $this->assertSame('2026-01-02', $answer['json']['use_date']);
        $this->assertSame('2026-02-01', $answer['json']['most_recent_use_date']);
        $this->assertSame('2026-07-31', $answer['json']['new_use_by_date']);
        $this->assertTrue($answer['json']['is_overdue']);
        $this->assertSame('2026-01-02', $this->uses->find($answer['json']['use_id'])['use_date']);
        $this->assertSame([], $answer['session']);
    }

    public static function laterHistory(): array
    {
        return [
            'later Use' => ["DELETE FROM responses"],
            'later legacy play' => ["UPDATE uses SET use_date = '2026-01-01';
                INSERT INTO responses (Title, user_id, PlayDate) VALUES (10, 1, '2026-02-01')"],
        ];
    }

    public function test_ajax_refreshes_an_item_that_is_no_longer_kept_and_preserves_empty_payload_defaults(): void
    {
        $this->db->query('UPDATE games SET type_id = NULL, Acq = NULL WHERE id = 13');
        $answer = $this->recordUse->submit($this->post([
            'artifact' => ['id' => '13'], 'user' => [], 'useCount' => '1',
        ]), true);

        $this->assertSame([
            'ok' => true, 'message' => 'The interaction with  with 0 people was recorded.',
            'artifact_id' => 13, 'artifact_name' => '', 'artifact_type' => '', 'use_id' => 2,
            'use_date' => '2026-10-02', 'new_use_by_date' => '2027-03-31',
            'most_recent_use_date' => '2026-10-02', 'is_overdue' => false,
        ], $answer['json']);
        $this->assertSame([], $answer['session']);
        $this->assertSame([], $this->uses->find(2)['people']);
    }

    public function test_an_empty_group_replaces_the_previous_group_and_an_omitted_day_uses_the_app_day(): void
    {
        $dayBefore = app_today();
        $answer = (new RecordUse($this->db, 1))->submit($this->post(['user' => [], 'useCount' => '1']), false);
        $this->assertContains($answer['session']['record_use_group']['savedOn'], [$dayBefore, app_today()]);
        $this->assertSame([], $answer['session']['record_use_group']['people']);
        $this->assertSame('The interaction with Posted Catan with 0 people was recorded.', $answer['session']['message']);
    }

    public function test_a_queue_read_failure_propagates_after_the_uses_have_committed(): void
    {
        $this->db->query('DROP TABLE users');
        try {
            $this->recordUse->submit($this->post(), true);
            $this->fail('The failed queue read must propagate.');
        } catch (\mysqli_sql_exception $error) {
            $this->assertStringContainsString('users', $error->getMessage());
        }
        $this->assertCount(2, $this->uses->all(['since' => '2026-10-02']));
    }

    public function test_submit_reads_no_request_globals_and_does_not_mutate_the_session(): void
    {
        $previousPost = $_POST;
        $previousSession = $_SESSION;
        try {
            $_POST = $this->post(['artifact' => ['id' => 20]]);
            $_SESSION = ['user_id' => 2, 'record_use_group' => ['old']];
            foreach ([false, true] as $ajax) {
                $answer = $this->recordUse->submit($this->post(), $ajax);
                $this->assertSame($ajax ? 200 : 302, $answer['status']);
                $this->assertSame(['user_id' => 2, 'record_use_group' => ['old']], $_SESSION);
            }
            $this->assertSame([], (new Uses($this->db, 2))->all());
        } finally {
            $_POST = $previousPost;
            $_SESSION = $previousSession;
        }
    }

    public function test_the_http_emitter_sends_ajax_json_and_preserves_session_keys_on_success_and_failure(): void
    {
        $server = new LocalPhpServer($this->httpRouter());
        $headers = ['Cookie: PHPSESSID=recorduseajax', 'Content-Type: application/x-www-form-urlencoded',
            'X-Requested-With: XMLHttpRequest'];
        try {
            $post = $this->post(['useCount' => '1', 'user' => [['id' => 100, 'name' => 'Sam']]]);
            $response = $server->request('/submit', $headers, 'POST', http_build_query($post));
            $this->assertSame(200, $response['status']);
            $this->assertStringContainsString('Content-Type: application/json', $response['headers']);
            $this->assertSame([
                'ok' => true, 'message' => 'The interaction with Posted Catan with 1 person was recorded.',
                'artifact_id' => 10, 'artifact_name' => 'Posted Catan', 'artifact_type' => 'board-game',
                'use_id' => 2, 'use_date' => '2026-10-02', 'new_use_by_date' => '2027-03-31',
                'most_recent_use_date' => '2026-10-02', 'is_overdue' => false,
            ], json_decode($response['body'], true));
            $post['useDate'] = 'bad';
            $failure = $server->request('/submit', $headers, 'POST', http_build_query($post));
            $this->assertSame(400, $failure['status']);
            $this->assertSame(['ok' => false, 'message' => 'Enter a valid date in YYYY-MM-DD format.'], json_decode($failure['body'], true));
            $session = $server->request('/session', $headers);
            $this->assertSame(['record_use_group' => ['old'], 'message' => 'prior', 'unrelated' => 'kept'], json_decode($session['body'], true));
            $this->assertCount(1, $this->uses->all(['since' => '2026-10-02']));
        } finally {
            $server->stop();
        }
    }

    public function test_the_http_emitter_redirects_and_applies_only_returned_session_updates(): void
    {
        $server = new LocalPhpServer($this->httpRouter());
        $headers = ['Cookie: PHPSESSID=recorduseplain', 'Content-Type: application/x-www-form-urlencoded'];
        try {
            $response = $server->request('/submit', $headers, 'POST', http_build_query($this->post()));
            $this->assertSame(302, $response['status']);
            $this->assertStringContainsString('Location: /keeplore/uses/record-new.php', $response['headers']);
            $saved = json_decode($server->request('/session', $headers)['body'], true);
            $this->assertSame([
                'people' => [['id' => 100, 'name' => 'Sam Lee'], ['id' => 101, 'name' => 'Jo Smith']],
                'useDate' => '2026-10-02', 'Note' => "Grandma's", 'savedOn' => '2026-10-03',
            ], $saved['record_use_group']);
            $this->assertSame('The interaction with Posted Catan with 2 people was recorded 2 times.', $saved['message']);
            $this->assertSame('kept', $saved['unrelated']);
            foreach (['101', '0', '-1', null] as $returnId) {
                $post = $this->post(['return_to' => 'user-edit', 'return_player_id' => $returnId, 'user' => []]);
                $response = $server->request('/submit', $headers, 'POST', http_build_query($post));
                $this->assertSame(302, $response['status']);
                $this->assertStringContainsString('Location: /keeplore/' . ($returnId === '101' ? 'users/edit.php?id=101' : 'uses/record-new.php'), $response['headers']);
                $this->assertSame($saved['record_use_group'], json_decode($server->request('/session', $headers)['body'], true)['record_use_group']);
            }
            $failure = $server->request('/submit', $headers, 'POST', http_build_query($this->post(['useDate' => 'bad'])));
            $this->assertSame(302, $failure['status']);
            $this->assertStringContainsString('Location: /keeplore/uses/record-new.php', $failure['headers']);
            $after = json_decode($server->request('/session', $headers)['body'], true);
            $this->assertSame($saved['record_use_group'], $after['record_use_group']);
            $this->assertSame('Enter a valid date in YYYY-MM-DD format.', $after['message']);
        } finally {
            $server->stop();
        }
    }

    private function httpRouter(): string
    {
        $module = var_export(PRIVATE_PATH . '/record_use.php', true);
        $functions = var_export(PRIVATE_PATH . '/functions.php', true);
        $host = var_export(getenv('KEEPLORE_TEST_DB_HOST'), true);
        $user = var_export(getenv('KEEPLORE_TEST_DB_USER') ?: 'root', true);
        $password = var_export(getenv('KEEPLORE_TEST_DB_PASSWORD') ?: '', true);
        $port = (int) (getenv('KEEPLORE_TEST_DB_PORT') ?: 3306);
        $database = var_export($this->db->query('SELECT DATABASE()')->fetch_row()[0], true);
        return <<<PHP
<?php
define('WWW_ROOT', '/keeplore');
require_once $functions;
require_once $module;
session_start();
\$_SESSION += ['record_use_group' => ['old'], 'message' => 'prior', 'unrelated' => 'kept'];
if (parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/session') {
    header('Content-Type: application/json');
    echo json_encode(\$_SESSION);
    return;
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
\$db = new mysqli($host, $user, $password, $database, $port);
\$ajax = strtolower(\$_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
emit_record_use_response((new RecordUse(\$db, 1, '2026-10-03'))->submit(\$_POST, \$ajax));
PHP;
    }
}
