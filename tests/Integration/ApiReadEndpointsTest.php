<?php

namespace Tests\Integration;

use AccountAccessTokens;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\LocalPhpServer;
use Tests\Support\TestDatabase;

require_once __DIR__ . '/MySqlTestCase.php';
require_once __DIR__ . '/../Support/LocalPhpServer.php';
require_once PRIVATE_PATH . '/classes/AccountAccessTokens.php';

/** Seam: the HTTP routes that use POST to carry a read request. */
final class ApiReadEndpointsTest extends MySqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TestDatabase::runSql($this->db, file_get_contents(PROJECT_PATH . '/database/local-schema.sql'));
        TestDatabase::runSql($this->db, file_get_contents(PROJECT_PATH . '/database/local-seed.sql'));
    }

    public function test_the_collection_list_still_reads_with_a_cross_site_cookie_post(): void
    {
        $body = $this->postRead('/artifacts.php', '{"query":"Catan"}');

        $this->assertSame(['Catan'], array_column($body['artifacts'], 'Title'));
    }

    public function test_the_people_search_still_reads_with_a_cross_site_cookie_post(): void
    {
        $this->db->query("INSERT INTO players (user_id, FirstName, LastName, FullName)
            VALUES (1, 'Avery', 'Ray', 'Avery Ray')");
        $this->assertGreaterThan(1, count($this->postRead('/users.php', '{}')['users']));
        $body = $this->postRead('/users.php', '{"query":"Local Dev"}');

        $this->assertSame(['Local Dev'], array_column($body['users'], 'FullName'));
    }

    private function postRead(string $path, string $json): array
    {
        // The real API bootstrap loads sibling private files relative to its working directory.
        $root = sys_get_temp_dir() . '/keeplore-api-' . bin2hex(random_bytes(6));
        mkdir($root);
        $server = null;
        try {
            mkdir($root . '/api');
            mkdir($root . '/private');
            symlink(PROJECT_PATH . '/api/private', $root . '/api/private');
            symlink(PRIVATE_PATH . '/classes', $root . '/private/classes');
            symlink(PROJECT_PATH . '/vendor', $root . '/private/vendor');
            foreach (glob(PRIVATE_PATH . '/*.php') as $source) {
                if (basename($source) !== 'environment_variables.php') {
                    symlink($source, $root . '/private/' . basename($source));
                }
            }
            $config = [
                'PROJECT_PATH' => $root,
                'DB_SERVER' => getenv('KEEPLORE_TEST_DB_HOST'),
                'DB_USER' => getenv('KEEPLORE_TEST_DB_USER') ?: 'root',
                'DB_PASS' => getenv('KEEPLORE_TEST_DB_PASSWORD') ?: '',
                'DB_NAME' => $this->db->query('SELECT DATABASE()')->fetch_row()[0],
                'DB_PORT' => (int) (getenv('KEEPLORE_TEST_DB_PORT') ?: 3306),
                'JWT_SECRET' => JWT_SECRET,
                'ARTIFACTS_API_KEY' => ARTIFACTS_API_KEY,
            ];
            file_put_contents($root . '/private/environment_variables.php',
                '<?php foreach (' . var_export($config, true) . ' as $name => $value) define($name, $value);');
            $server = new LocalPhpServer('<?php chdir(' . var_export($root . '/api', true) . ');'
                . 'require ' . var_export(PROJECT_PATH . '/api' . $path, true) . ';');
            $token = AccountAccessTokens::issue(1, '127.0.0.1')['token'];

            $response = $server->request($path, [
                'Cookie: access_token=' . $token,
                'Sec-Fetch-Site: cross-site',
                'Content-Type: application/json',
            ], 'POST', $json);

            $this->assertSame(200, $response['status'], $response['body']);
            return json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        } finally {
            $server?->stop();
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                if ($file->isDir() && !$file->isLink()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($root);
        }
    }
}
