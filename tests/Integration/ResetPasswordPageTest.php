<?php

namespace Tests\Integration;

use Accounts;
use AgentKeys;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LocalPhpServer;
use Tests\Support\LocalUiRoute;
use Tests\Support\TestDatabase;

require_once __DIR__ . '/MySqlTestCase.php';
require_once __DIR__ . '/RecordingMailer.php';
require_once __DIR__ . '/../Support/LocalUiRoute.php';

/**
 * Seam: the reset-password page. Submitting a valid reset link with a new
 * password confirms the reset, says the Account's Agent keys were revoked
 * and that new ones can be created, and those keys no longer authenticate.
 * The password-reset pages render with no referrer and only local resources.
 */
final class ResetPasswordPageTest extends MySqlTestCase
{
    private const ROUTE = '/reset-password/reset-password.php';
    private const LOGIN_ROUTE = '/reset-password/login.php';
    private const EMAIL = 'faux@example.test';
    private const KEY = 'faux-reset-key-for-the-reset-page-test';
    private const NEW_PASSWORD = 'New-password-12';

    protected function setUp(): void
    {
        parent::setUp();
        TestDatabase::runSql($this->db, file_get_contents(PROJECT_PATH . '/database/local-schema.sql'));
        TestDatabase::runSql($this->db, <<<'SQL'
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

            $headers = ['Cookie: ' . $cookie[1], 'Content-Type: application/x-www-form-urlencoded', 'Origin: null'];
            $fields = [
                'action' => 'update',
                'email' => self::EMAIL,
                'key' => self::KEY,
                'new_password' => self::NEW_PASSWORD,
                'new_password_check' => self::NEW_PASSWORD,
                'csrf_token' => $token,
            ];

            foreach (['cross-site', 'same-site'] as $site) {
                $refused = $server->request(self::ROUTE, [...$headers, 'Sec-Fetch-Site: ' . $site], 'POST', http_build_query($fields));
                $this->assertSame(403, $refused['status'], $site . ' reset submission');
                $this->assertMatchesRegularExpression('/^Referrer-Policy: no-referrer\r?$/mi', $refused['headers']);
            }

            $sameOrigin = [...$headers, 'Sec-Fetch-Site: same-origin'];
            $invalid = $server->request(self::ROUTE, $sameOrigin, 'POST', http_build_query([
                ...$fields, 'csrf_token' => 'invalid',
            ]));
            $this->assertSame(403, $invalid['status']);

            $done = $server->request(self::ROUTE, $sameOrigin, 'POST', http_build_query($fields));

            $this->assertSame(200, $done['status'], $done['body']);
            $this->assertMatchesRegularExpression('/^Referrer-Policy: no-referrer\r?$/mi', $done['headers']);
            $this->assertStringContainsString('Your password has been updated successfully.', $done['body']);
            $this->assertStringContainsString('Your Agent keys have been revoked.', $done['body']);
            $this->assertStringContainsString('you can create new ones', $done['body']);
        });

        $this->assertNull(AgentKeys::userForToken($this->db, $mine['token']));
        $this->assertSame(2, AgentKeys::userForToken($this->db, $theirs['token']));
        $accounts = new Accounts($this->db, new RecordingMailer());
        $this->assertSame(1, $accounts->logIn('fauxowner368', self::NEW_PASSWORD)['id'] ?? null);
    }

    public static function resetPages(): array
    {
        return [
            'reset request' => ['/reset-password/index.php'],
            'reset request alias' => ['/reset-password/index.php', '/reset-password/'],
            'emailed reset form' => [self::ROUTE, self::ROUTE . '?' . http_build_query([
                'key' => self::KEY, 'email' => self::EMAIL, 'action' => 'reset',
            ])],
            'invalid link' => [self::ROUTE, self::ROUTE . '?action=reset&key=invalid'],
            'reset form alias' => [self::ROUTE, '/reset-password/reset-password?action=reset&key=invalid'],
            'reset-area login' => [self::LOGIN_ROUTE],
            'reset-area login alias' => [self::LOGIN_ROUTE, '/reset-password/login'],
        ];
    }

    #[DataProvider('resetPages')]
    public function test_a_rendered_reset_page_sends_no_referrer_and_loads_only_local_resources(
        string $route,
        ?string $requestPath = null
    ): void
    {
        $requestPath ??= $route;
        LocalUiRoute::run($route, $this->db, $this->bootstrap(), function (LocalPhpServer $server) use ($requestPath): void {
            $page = $server->request($requestPath);
            $this->assertSame(200, $page['status'], $page['body']);
            $externalResources = [];
            foreach ($this->xpath($page['body'])->query('//*[@src]/@src | //link/@href') as $resource) {
                if (parse_url($resource->nodeValue, PHP_URL_HOST) !== null) {
                    $externalResources[] = $resource->nodeValue;
                }
            }
            preg_match('/^Referrer-Policy:\h*(.+)\r?$/mi', $page['headers'], $policy);
            $this->assertSame(
                ['referrerPolicy' => 'no-referrer', 'externalResources' => []],
                ['referrerPolicy' => trim($policy[1] ?? ''), 'externalResources' => $externalResources]
            );
            $this->assertStringNotContainsString("gtag('config'", $page['body']);
        }, fromDocumentRoot: parse_url($requestPath, PHP_URL_PATH) !== $route);
    }

    public function test_an_ordinary_page_still_loads_its_fonts_and_analytics(): void
    {
        $route = '/api-docs.php';
        LocalUiRoute::run($route, $this->db, $this->bootstrap(), function (LocalPhpServer $server) use ($route): void {
            $page = $server->request($route);
            $this->assertSame(200, $page['status'], $page['body']);
            $this->assertStringNotContainsString('Referrer-Policy: no-referrer', $page['headers']);
            $this->assertStringContainsString('fonts.googleapis.com/css2?family=Inter', $page['body']);
            $this->assertStringContainsString('googletagmanager.com', $page['body']);
            $this->assertStringContainsString("gtag('config'", $page['body']);
        });
    }

    public function test_a_concrete_post_origin_must_match_even_without_fetch_metadata(): void
    {
        $route = '/reset-password/index.php';
        LocalUiRoute::run($route, $this->db, $this->bootstrap(), function (LocalPhpServer $server) use ($route): void {
            $form = $server->request($route);
            $this->assertSame(200, $form['status']);
            $this->assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID=[^;\r\n]+)/mi', $form['headers'], $cookie));
            $token = $this->xpath($form['body'])->evaluate('string(//form//input[@name="csrf_token"]/@value)');
            $this->assertNotSame('', $token);

            $currentOrigin = $server->url('');
            foreach ([
                'http://127.0.0.1:1' => 403,
                'https://' . substr($currentOrigin, strlen('http://')) => 403,
                $currentOrigin => 200,
            ] as $origin => $status) {
                $response = $server->request($route, [
                    'Cookie: ' . $cookie[1], 'Content-Type: application/x-www-form-urlencoded',
                    'Origin: ' . $origin,
                ], 'POST', http_build_query(['csrf_token' => $token]));
                $this->assertSame($status, $response['status'], 'Origin: ' . $origin);
                $this->assertMatchesRegularExpression('/^Referrer-Policy: no-referrer\r?$/mi', $response['headers']);
            }
        });
    }

    public function test_an_invalid_reset_email_can_return_to_the_request_form_from_the_slashless_alias(): void
    {
        $path = '/reset-password';
        LocalUiRoute::run('/reset-password/index.php', $this->db, $this->bootstrap(), function (LocalPhpServer $server) use ($path): void {
            $form = $server->request($path);
            $this->assertSame(200, $form['status']);
            $this->assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID=[^;\r\n]+)/mi', $form['headers'], $cookie));
            $token = $this->xpath($form['body'])->evaluate('string(//form//input[@name="csrf_token"]/@value)');
            $this->assertNotSame('', $token);

            $response = $server->request($path, [
                'Cookie: ' . $cookie[1], 'Content-Type: application/x-www-form-urlencoded',
            ], 'POST', http_build_query(['email' => 'person@example', 'csrf_token' => $token]));
            $this->assertSame(200, $response['status']);
            $this->assertStringContainsString('Invalid email address', $response['body']);
            $retry = $this->xpath($response['body'])->evaluate('string(//a[normalize-space()="Go Back"]/@href)');
            $this->assertSame('/reset-password/index.php', $retry);
        }, fromDocumentRoot: true);
    }

    public function test_a_failed_reset_area_login_renders_the_self_contained_form_again(): void
    {
        LocalUiRoute::run(self::LOGIN_ROUTE, $this->db, $this->bootstrap(), function (LocalPhpServer $server): void {
            $form = $server->request(self::LOGIN_ROUTE);
            $this->assertSame(200, $form['status']);
            $this->assertSame(1, preg_match('/^Set-Cookie: (PHPSESSID=[^;\r\n]+)/mi', $form['headers'], $cookie));
            $token = $this->xpath($form['body'])->evaluate('string(//form//input[@name="csrf_token"]/@value)');
            $this->assertNotSame('', $token);

            $response = $server->request(self::LOGIN_ROUTE, [
                'Cookie: ' . $cookie[1], 'Content-Type: application/x-www-form-urlencoded',
                'Origin: null', 'Sec-Fetch-Site: same-origin',
            ], 'POST', http_build_query([
                'username' => 'fauxowner368', 'password' => 'Wrong-password-42', 'csrf_token' => $token,
            ]));
            $this->assertSame(200, $response['status']);
            $this->assertStringContainsString('Log in was unsuccessful.', $response['body']);
            $this->assertMatchesRegularExpression('/^Referrer-Policy: no-referrer\r?$/mi', $response['headers']);
            $this->assertStringNotContainsString('fonts.googleapis.com', $response['body']);
            $this->assertStringNotContainsString('googletagmanager.com', $response['body']);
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
}
