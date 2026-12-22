<?php

namespace Tests\Integration;

use Accounts;
use AgentKeys;
use DOMDocument;
use DOMXPath;
use Tests\Support\LocalPhpServer;
use Tests\Support\LocalUiRoute;

require_once __DIR__ . '/MySqlTestCase.php';
require_once __DIR__ . '/RecordingMailer.php';
require_once __DIR__ . '/../Support/LocalUiRoute.php';

/**
 * Seam: the reset-password page. Submitting a valid reset link with a new
 * password confirms the reset, says the Account's Agent keys were revoked
 * and that new ones can be created, and those keys no longer authenticate.
 * The password-reset pages render no analytics tag, and an ordinary page
 * still renders it.
 */
final class ResetPasswordPageTest extends MySqlTestCase
{
    private const ROUTE = '/reset-password/reset-password.php';
    private const EMAIL = 'faux@example.test';
    private const KEY = 'faux-reset-key-for-the-reset-page-test';
    private const NEW_PASSWORD = 'New-password-12';

    protected function setUp(): void
    {
        parent::setUp();
        $this->runSql(file_get_contents(PROJECT_PATH . '/database/local-schema.sql'));
        $this->runSql(<<<'SQL'
            INSERT INTO users (id, first_name, last_name, email, username, hashed_password) VALUES
                (1, 'Faux', 'Owner', 'faux@example.test', 'fauxowner368', 'x'),
                (2, 'Other', 'Owner', 'other@example.test', 'otherowner368', 'x');
            INSERT INTO password_reset_temp (email, `key`, expDate, selector, token, expires) VALUES
                ('faux@example.test', 'faux-reset-key-for-the-reset-page-test',
                 DATE_ADD(NOW(), INTERVAL 1 DAY), 'sel368', 'tok368',
                 UNIX_TIMESTAMP(DATE_ADD(NOW(), INTERVAL 1 DAY)));
            SQL);
        require_once PRIVATE_PATH . '/classes/Accounts.php';
        require_once PRIVATE_PATH . '/classes/AgentKeys.php';
    }

    public function test_a_completed_reset_says_agent_keys_were_revoked_and_revokes_them(): void
    {
        $mine = (new AgentKeys($this->db, 1))->issue('faux agent');
        $theirs = (new AgentKeys($this->db, 2))->issue('other agent');
        $this->assertSame(1, AgentKeys::userForToken($this->db, $mine['token']));

        LocalUiRoute::run(self::ROUTE, $this->db, $this->bootstrap(), function (LocalPhpServer $server): void {
            $link = self::ROUTE . '?' . http_build_query([
                'key' => self::KEY, 'email' => self::EMAIL, 'action' => 'reset',
            ]);
            $form = $server->request($link);
            $this->assertSame(200, $form['status'], $form['body']);
            $this->assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID=[^;\r\n]+)/mi', $form['headers'], $cookie));
            $token = $this->xpath($form['body'])->evaluate('string(//form//input[@name="csrf_token"]/@value)');
            $this->assertNotSame('', $token);

            $headers = ['Cookie: ' . $cookie[1], 'Content-Type: application/x-www-form-urlencoded'];
            $done = $server->request(self::ROUTE, $headers, 'POST', http_build_query([
                'action' => 'update',
                'email' => self::EMAIL,
                'key' => self::KEY,
                'new_password' => self::NEW_PASSWORD,
                'new_password_check' => self::NEW_PASSWORD,
                'csrf_token' => $token,
            ]));

            $this->assertSame(200, $done['status'], $done['body']);
            $this->assertStringContainsString('Your password has been updated successfully.', $done['body']);
            $this->assertStringContainsString('Your Agent keys have been revoked.', $done['body']);
            $this->assertStringContainsString('you can create new ones', $done['body']);
        });

        $this->assertNull(AgentKeys::userForToken($this->db, $mine['token']));
        $this->assertSame(2, AgentKeys::userForToken($this->db, $theirs['token']));
        $accounts = new Accounts($this->db, new RecordingMailer());
        $this->assertSame(1, $accounts->logIn('fauxowner368', self::NEW_PASSWORD)['id'] ?? null);
    }

    public function test_the_password_reset_pages_load_no_analytics_and_an_ordinary_page_still_does(): void
    {
        LocalUiRoute::run(self::ROUTE, $this->db, $this->bootstrap(), function (LocalPhpServer $server): void {
            $link = self::ROUTE . '?' . http_build_query([
                'key' => self::KEY, 'email' => self::EMAIL, 'action' => 'reset',
            ]);
            $page = $server->request($link);
            $this->assertSame(200, $page['status'], $page['body']);
            $this->assertStringNotContainsString('googletagmanager.com', $page['body']);
            $this->assertStringNotContainsString('gtag', $page['body']);
        });

        LocalUiRoute::run('/reset-password/index.php', $this->db, $this->bootstrap(), function (LocalPhpServer $server): void {
            $page = $server->request('/reset-password/index.php');
            $this->assertSame(200, $page['status'], $page['body']);
            $this->assertStringNotContainsString('googletagmanager.com', $page['body']);
            $this->assertStringNotContainsString('gtag', $page['body']);
        });

        LocalUiRoute::run('/api-docs.php', $this->db, $this->bootstrap(), function (LocalPhpServer $server): void {
            $page = $server->request('/api-docs.php');
            $this->assertSame(200, $page['status'], $page['body']);
            $this->assertStringContainsString('googletagmanager.com', $page['body']);
            $this->assertStringContainsString("gtag('config'", $page['body']);
        });
    }

    private function bootstrap(): string
    {
        return <<<'PHP'
            <?php
            defined('DOMAIN') || define('DOMAIN', 'keeplore.app');
            defined('APP_NAME') || define('APP_NAME', 'Keeplore');
            defined('DEV_EMAIL') || define('DEV_EMAIL', 'dev@keeplore.app');
            defined('DEV_NAME') || define('DEV_NAME', 'Dev');
            defined('SMTP_HOST') || define('SMTP_HOST', 'localhost');
            defined('SMTP_PORT') || define('SMTP_PORT', 587);
            defined('SMTP_USER') || define('SMTP_USER', 'user');
            defined('SMTP_PASS') || define('SMTP_PASS', 'pass');
            defined('SMTP_FROM_EMAIL') || define('SMTP_FROM_EMAIL', 'dev@keeplore.app');
            defined('JWT_SECRET') || define('JWT_SECRET', 'test-jwt-secret-of-at-least-thirty-two-bytes');
            defined('ARTIFACTS_API_KEY') || define('ARTIFACTS_API_KEY', 'test-master-key');
            defined('DEMO_USER_ID') || define('DEMO_USER_ID', 1);
            PHP;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($document);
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
