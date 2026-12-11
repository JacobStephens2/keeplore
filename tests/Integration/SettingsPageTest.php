<?php

namespace Tests\Integration;

use Accounts;
use DOMDocument;
use DOMXPath;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Preferences;
use RuntimeException;
use SettingsPage;
use Tests\Support\LocalPhpServer;
use Tests\Support\LocalUiRoute;
use Types;

require_once __DIR__ . '/MySqlTestCase.php';
require_once __DIR__ . '/RecordingMailer.php';
require_once __DIR__ . '/../Support/LocalUiRoute.php';

final class SettingsPageTest extends MySqlTestCase
{
    private const ROUTE = '/settings/edit.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->runSql(file_get_contents(PROJECT_PATH . '/database/local-schema.sql'));
        $this->runSql(<<<'SQL'
            INSERT INTO users (id, first_name, last_name, email, username, hashed_password,
                default_use_interval, default_setting, bgg_username, bgg_default_type_id) VALUES
                (1, 'Morgan', 'Vale', 'morgan@example.test', 'morganvale', '', 11.5, 'Porch', 'SavedReviewer', 10),
                (2, 'Private', 'Owner', 'other@example.test', 'privateowner', '', 35, 'Cabin', 'OtherReviewer', 20);
            INSERT INTO types (id, objectType, user_id) VALUES
                (10, 'Table & <em> game', 1), (11, 'Card game', 1), (20, 'Private Type', 2);
            SQL);
    }

    public function test_read_shows_the_owners_settings_and_import_panel(): void
    {
        $this->db->query("INSERT INTO bgg_import_jobs (user_id, bgg_username) VALUES (2, 'OtherReviewer')");

        $page = $this->settings()->page();

        $this->assertSame('Morgan', $page['profile']['first_name']);
        $this->assertSame('morgan@example.test', $page['profile']['email']);
        $this->assertSame(11.5, $page['preferences']['default_use_interval']);
        $this->assertSame('Porch', $page['preferences']['default_setting']);
        $this->assertTrue($page['preferences']['daily_email']);
        $this->assertSame('SavedReviewer', $page['reviewer_input']);
        $this->assertSame(10, $page['selected_type_id']);
        $this->assertSame(['Card game', 'Table & <em> game'], array_column($page['types'], 'name'));
        $this->assertSame([], $page['profile_errors']);
        $this->assertNull($page['profile_message']);
        $this->assertNull($page['reviewer_message']);
        $this->assertNull($page['type_message']);
        $this->assertSame('', $page['import']['text']);
        $this->assertFalse($page['import']['active']);
        $this->assertTrue($page['import']['can_queue']);
        $this->assertSame('Import all SavedReviewer ratings', $page['import']['button_label']);
    }

    public function test_submit_saves_all_four_sections_for_the_owner_in_order(): void
    {
        $this->db->query('UPDATE users SET default_snooze_days = 14 WHERE id = 1');
        $duringReviewerFetch = [];
        $settings = $this->settings(function () use (&$duringReviewerFetch): string {
            $duringReviewerFetch = [
                (new Accounts($this->db, new RecordingMailer()))->find(1)['first_name'],
                (new Preferences($this->db, 1))->get()['default_use_interval'],
                (new Types($this->db, 1))->bggDefault()['id'],
            ];
            return '[{"userid":31,"username":"NewReviewer"}]';
        });
        $otherBefore = $this->settings(ownerId: 2)->page();

        $page = $settings->page($this->post(['user_id' => 2, 'owner_id' => 2]));

        $this->assertSame('Morris', $page['profile']['first_name']);
        $this->assertSame('morris@example.test', $page['profile']['email']);
        $this->assertSame('Update successful', $page['profile_message']);
        $this->assertSame([], $page['profile_errors']);
        $this->assertSame(22.5, $page['preferences']['default_use_interval']);
        $this->assertSame(7, $page['preferences']['default_snooze_days']);
        $this->assertFalse($page['preferences']['daily_email']);
        $this->assertTrue($page['preferences']['native_notify_enabled']);
        $this->assertTrue($page['preferences']['native_notify_past_due']);
        $this->assertSame('NewReviewer', $page['reviewer_input']);
        $this->assertSame('Your BoardGameGeek reviewer is now NewReviewer.', $page['reviewer_message']);
        $this->assertSame(11, $page['selected_type_id']);
        $this->assertSame('Your type for BoardGameGeek items is now Card game.', $page['type_message']);
        $this->assertSame('Import all NewReviewer ratings', $page['import']['button_label']);
        $this->assertSame(['Morris', 22.5, 10], $duringReviewerFetch);

        $persisted = $this->settings()->page();
        foreach (['profile', 'preferences', 'reviewer_input', 'selected_type_id', 'import'] as $key) {
            $this->assertSame($page[$key], $persisted[$key], $key);
        }
        $this->assertSame($otherBefore, $this->settings(ownerId: 2)->page());
    }

    #[DataProvider('reviewerRefusals')]
    public function test_profile_and_reviewer_refusals_leave_the_other_saves_intact(?string $answer, string $error): void
    {
        $settings = $this->settings(static fn () => $answer ?? throw new RuntimeException('BGG is offline'));

        $page = $settings->page($this->post(['first_name' => '  Wrong & <em>  ', 'last_name' => ['Vale']]));

        $this->assertSame('  Wrong & <em>  ', $page['profile']['first_name']);
        $this->assertSame('', $page['profile']['last_name']);
        $this->assertSame(['Last name cannot be blank.'], $page['profile_errors']);
        $this->assertNull($page['profile_message']);
        $this->assertSame('  newreviewer  ', $page['reviewer_input']);
        $this->assertSame($error . ' Your BoardGameGeek reviewer did not change.', $page['reviewer_error']);
        $this->assertNull($page['reviewer_message']);
        $this->assertTrue($page['import']['can_queue']);
        $this->assertSame('Import all SavedReviewer ratings', $page['import']['button_label']);
        $this->assertSame('Porch & <em>', $page['preferences']['default_setting']);
        $this->assertSame(11, $page['selected_type_id']);
        $this->assertSame('Your type for BoardGameGeek items is now Card game.', $page['type_message']);

        $persisted = $this->settings()->page();
        $this->assertSame('Morgan', $persisted['profile']['first_name']);
        $this->assertSame('SavedReviewer', $persisted['reviewer_input']);
        $this->assertSame($page['preferences'], $persisted['preferences']);
        $this->assertSame(11, $persisted['selected_type_id']);
    }

    public static function reviewerRefusals(): array
    {
        return [
            'unknown reviewer' => ['[]', 'No BoardGameGeek user named newreviewer.'],
            'outage' => [null, 'Could not reach BoardGameGeek.'],
        ];
    }

    #[DataProvider('typeRefusals')]
    public function test_type_refusal_displays_the_saved_type_and_keeps_the_other_saves(string $type, string $error): void
    {
        $page = $this->settings(static fn () => '[{"userid":31,"username":"NewReviewer"}]')
            ->page($this->post(['bgg_default_type_id' => $type]));

        $this->assertSame('Morris', $page['profile']['first_name']);
        $this->assertSame('Update successful', $page['profile_message']);
        $this->assertSame(22.5, $page['preferences']['default_use_interval']);
        $this->assertSame('NewReviewer', $page['reviewer_input']);
        $this->assertSame('Your BoardGameGeek reviewer is now NewReviewer.', $page['reviewer_message']);
        $this->assertSame(10, $page['selected_type_id']);
        $this->assertSame($error . ' Your type for BoardGameGeek items did not change.', $page['type_error']);
        $this->assertNull($page['type_message']);

        $persisted = $this->settings()->page();
        $this->assertSame('Morris', $persisted['profile']['first_name']);
        $this->assertSame(22.5, $persisted['preferences']['default_use_interval']);
        $this->assertSame('NewReviewer', $persisted['reviewer_input']);
        $this->assertSame(10, $persisted['selected_type_id']);
    }

    public static function typeRefusals(): array
    {
        return [
            'unowned type' => ['20', 'That type is not one of yours.'],
            'malformed selection' => ['other', 'That is not a type.'],
        ];
    }

    public function test_a_database_refusal_of_the_type_write_gets_the_settings_fallback(): void
    {
        $this->db->query(<<<'SQL'
            CREATE TRIGGER refuse_type_change BEFORE UPDATE ON users FOR EACH ROW
            BEGIN
                IF NOT (NEW.bgg_default_type_id <=> OLD.bgg_default_type_id) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture refusal of Type update';
                END IF;
            END
            SQL);

        $page = $this->settings()->page($this->post(['bgg_username' => '']));

        $this->assertSame('Your type for BoardGameGeek items could not be saved. Please try again. '
            . 'Your type for BoardGameGeek items did not change.', $page['type_error']);
        $this->assertSame(10, $page['selected_type_id']);
        $persisted = $this->settings()->page();
        $this->assertSame(10, $persisted['selected_type_id']);
        $this->assertSame('Morris', $persisted['profile']['first_name']);
        $this->assertSame(22.5, $persisted['preferences']['default_use_interval']);
        $this->assertSame('', $persisted['reviewer_input']);
    }

    public function test_an_unexpected_preference_failure_leaves_the_profile_saved_and_later_sections_unwritten(): void
    {
        $this->db->query(<<<'SQL'
            CREATE TRIGGER refuse_interval_change BEFORE UPDATE ON users FOR EACH ROW
            BEGIN
                IF NEW.default_use_interval <> OLD.default_use_interval THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture refusal of Preferences update';
                END IF;
            END
            SQL);

        try {
            $this->settings()->page($this->post(['bgg_username' => '']));
            $this->fail('The Preferences failure should propagate.');
        } catch (mysqli_sql_exception $failure) {
            $this->assertSame('Fixture refusal of Preferences update', $failure->getMessage());
        }

        $persisted = $this->settings()->page();
        $this->assertSame('Morris', $persisted['profile']['first_name']);
        $this->assertSame(11.5, $persisted['preferences']['default_use_interval']);
        $this->assertSame('SavedReviewer', $persisted['reviewer_input']);
        $this->assertSame(10, $persisted['selected_type_id']);
    }

    public function test_unchanged_reviewer_and_type_have_no_message_and_blank_values_clear_both(): void
    {
        $settings = $this->settings(static fn () => throw new RuntimeException('Unexpected BGG fetch'));

        $unchanged = $settings->page($this->post(['bgg_username' => ' savedreviewer ', 'bgg_default_type_id' => ' 10 ']));
        $this->assertSame('SavedReviewer', $unchanged['reviewer_input']);
        $this->assertSame(10, $unchanged['selected_type_id']);
        $this->assertNull($unchanged['reviewer_message']);
        $this->assertNull($unchanged['reviewer_error']);
        $this->assertNull($unchanged['type_message']);

        $cleared = $settings->page($this->post(['bgg_username' => '', 'bgg_default_type_id' => '']));
        $this->assertSame('You no longer have a BoardGameGeek reviewer.', $cleared['reviewer_message']);
        $this->assertSame('You no longer have a type for BoardGameGeek items.', $cleared['type_message']);
        $this->assertSame('', $cleared['reviewer_input']);
        $this->assertNull($cleared['selected_type_id']);
        $this->assertSame('Name a reviewer above to import', $cleared['import']['button_label']);
        $this->assertFalse($cleared['import']['can_queue']);
        $persisted = $this->settings()->page();
        $this->assertSame('', $persisted['reviewer_input']);
        $this->assertNull($persisted['selected_type_id']);
    }

    public function test_an_empty_submission_uses_blank_fields_and_still_saves_the_accepted_sections(): void
    {
        $page = $this->settings()->page([]);

        $this->assertSame(['first_name' => '', 'last_name' => '', 'email' => '', 'username' => ''], $page['profile']);
        $this->assertSame(['First name cannot be blank.', 'Last name cannot be blank.',
            'Email cannot be blank.', 'Username cannot be blank.'], $page['profile_errors']);
        $this->assertSame(90.0, $page['preferences']['default_use_interval']);
        $this->assertFalse($page['preferences']['daily_email']);
        $this->assertSame('You no longer have a BoardGameGeek reviewer.', $page['reviewer_message']);
        $this->assertSame('You no longer have a type for BoardGameGeek items.', $page['type_message']);

        $persisted = $this->settings()->page();
        $this->assertSame('Morgan', $persisted['profile']['first_name']);
        $this->assertSame($page['preferences'], $persisted['preferences']);
        $this->assertSame('', $persisted['reviewer_input']);
        $this->assertNull($persisted['selected_type_id']);
    }

    public function test_the_signed_in_route_checks_csrf_and_renders_settings_and_import_state(): void
    {
        $this->db->query("UPDATE users SET first_name = 'Morgan & <em>', bgg_username = 'Saved & <em>' WHERE id = 1");
        $session = <<<'PHP'
            <?php
            define('SMTP_HOST', '127.0.0.1');
            define('SMTP_PORT', 25);
            define('SMTP_USER', '');
            define('SMTP_PASS', '');
            define('SMTP_FROM_EMAIL', 'app@example.test');
            define('APP_NAME', 'Keeplore');
            define('DEV_EMAIL', 'dev@example.test');
            define('DEV_NAME', 'Developer');
            if (($_SERVER['HTTP_X_TEST_LOGIN'] ?? '') === 'owner') {
                session_start();
                $_SESSION = ['user_id' => 1, 'user_group' => 1, 'player_id' => 100, 'logged_in' => true, 'username' => 'morganvale'];
                session_write_close();
            }
            PHP;
        LocalUiRoute::run(self::ROUTE, $this->db, $session, function (LocalPhpServer $server): void {
            $initial = $server->request(self::ROUTE . '?user_id=2', ['X-Test-Login: owner']);
            $this->assertSame(200, $initial['status'], $initial['body']);
            $this->assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID=[^;\r\n]+)/mi', $initial['headers'], $cookie));
            $headers = ['Cookie: ' . $cookie[1], 'Content-Type: application/x-www-form-urlencoded'];
            $form = $this->xpath($initial['body']);
            $this->assertSame('bgg_username', $form->evaluate('string(//main/form//input[@id="bgg_username"]/@name)'));
            $this->assertSame('bgg_default_type_id', $form->evaluate('string(//main/form//select[@id="bgg_default_type_id"]/@name)'));
            $token = $form->evaluate('string(//main/form//input[@name="csrf_token"]/@value)');
            $this->assertNotSame('', $token);
            $this->assertSame('Morgan & <em>', $form->evaluate('string(//*[@id="first_name"]/@value)'));
            $this->assertSame('11.5', $form->evaluate('string(//*[@id="default_use_interval"]/@value)'));
            $this->assertSame('Saved & <em>', $form->evaluate('string(//*[@id="bgg_username"]/@value)'));
            $this->assertSame('Table & <em> game', $form->evaluate('string(//*[@id="bgg_default_type_id"]/option[@selected])'));
            $this->assertSame(3, $form->query('//*[@id="bgg_default_type_id"]/option')->length);
            $this->assertSame('0', $form->evaluate('string(//*[@id="bgg_import_status"]/@data-active)'));
            $this->assertSame('/settings/bgg-import-status.php', $form->evaluate('string(//*[@id="bgg_import_status"]/@data-status-url)'));
            $this->assertSame('/settings/bgg-import.php', $form->evaluate('string(//*[@id="bgg_import"]/form/@action)'));
            $this->assertSame($token, $form->evaluate('string(//*[@id="bgg_import"]//input[@name="csrf_token"]/@value)'));
            $this->assertSame('Import all Saved & <em> ratings', $form->evaluate('normalize-space(//*[@id="bgg_import_start"])'));
            $this->assertSame(0, $form->query('//*[@id="bgg_import_start"]/@disabled | //main//em')->length);
            $this->assertSame(1, $form->query(
                '//script[@src="/settings/bgg-import.js" or starts-with(@src, "/settings/bgg-import.js?")]'
            )->length);

            $submittedReviewer = str_repeat('x', 64) . ' & <em>';
            $post = $this->post(['first_name' => 'New & <em>', 'username' => 'short', 'bgg_username' => $submittedReviewer, 'user_id' => 2]);
            $blocked = $server->request(self::ROUTE, $headers, 'POST', http_build_query($post));
            $this->assertSame(403, $blocked['status']);
            $this->assertSame(10, $this->settings()->page()['selected_type_id']);

            $this->db->query("INSERT INTO bgg_import_jobs (user_id, bgg_username) VALUES (1, 'Saved & <em>')");
            $posted = $server->request(self::ROUTE, $headers, 'POST', http_build_query($post + ['csrf_token' => $token]));
            $this->assertSame(200, $posted['status'], $posted['body']);
            $form = $this->xpath($posted['body']);
            $this->assertSame('New & <em>', $form->evaluate('string(//*[@id="first_name"]/@value)'));
            $this->assertSame('Porch & <em>', $form->evaluate('string(//*[@id="default_setting"]/@value)'));
            $this->assertSame(0, $form->query('//*[@id="daily_email"]/@checked')->length);
            $this->assertSame($submittedReviewer, $form->evaluate('string(//*[@id="bgg_username"]/@value)'));
            $this->assertSame('11', $form->evaluate('string(//*[@id="bgg_default_type_id"]/option[@selected]/@value)'));
            $this->assertStringContainsString('Username must be between 8 and 255 characters.', $posted['body']);
            $this->assertStringContainsString('A BoardGameGeek username is at most 64 characters. Your BoardGameGeek reviewer did not change.', $posted['body']);
            $this->assertSame('Your type for BoardGameGeek items is now Card game.', $form->evaluate('string(//*[@id="bgg_default_type_message"])'));
            $this->assertSame('1', $form->evaluate('string(//*[@id="bgg_import_status"]/@data-active)'));
            $this->assertSame('Import of Saved & <em> queued. It starts within a minute.', $form->evaluate('normalize-space(//*[@id="bgg_import_status"])'));
            $this->assertSame('Import all Saved & <em> ratings', $form->evaluate('normalize-space(//*[@id="bgg_import_start"])'));
            $this->assertSame(1, $form->query('//*[@id="bgg_import_start"]/@disabled')->length);
            $this->assertSame(0, $form->query('//main//em')->length);

            $persisted = $this->settings()->page();
            $this->assertSame('Morgan & <em>', $persisted['profile']['first_name']);
            $this->assertSame('Saved & <em>', $persisted['reviewer_input']);
            $this->assertSame(11, $persisted['selected_type_id']);
            $this->assertSame(20, $this->settings(ownerId: 2)->page()['selected_type_id']);
        });
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($document);
    }

    private function post(array $changes = []): array
    {
        return $changes + [
            'first_name' => '  Morris  ',
            'last_name' => 'Vale',
            'email' => 'morris@example.test',
            'username' => 'morrisvale',
            'default_use_interval' => '22.5',
            'default_snooze_days' => 'not a number',
            'default_setting' => 'Porch & <em>',
            'daily_email_hour' => '14',
            'native_notify_enabled' => '0',
            'native_notify_hour' => '10',
            'native_notify_lead_days' => '0',
            'native_notify_past_due' => '1',
            'bgg_username' => '  newreviewer  ',
            'bgg_default_type_id' => '11',
        ];
    }

    private function settings(?callable $fetch = null, int $ownerId = 1): SettingsPage
    {
        require_once PRIVATE_PATH . '/classes/SettingsPage.php';
        return new SettingsPage($this->db, $ownerId, new Accounts($this->db, new RecordingMailer()), $fetch);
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
}
