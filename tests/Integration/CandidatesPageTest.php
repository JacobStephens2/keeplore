<?php

namespace Tests\Integration;

use DOMDocument;
use DOMXPath;
use Tests\Support\LocalPhpServer;
use Tests\Support\LocalUiRoute;

require_once __DIR__ . '/MySqlTestCase.php';
require_once __DIR__ . '/../Support/LocalUiRoute.php';

/**
 * Seam: the rendered Candidates page. Values stored in the database show
 * exactly as typed, as on the other Item lists.
 */
final class CandidatesPageTest extends MySqlTestCase
{
    private const ROUTE = '/explore/candidates.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->runSql(file_get_contents(PROJECT_PATH . '/database/local-schema.sql'));
        $this->runSql("INSERT INTO users (id, first_name, last_name, email, username, hashed_password)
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
        $candidate = 'A&<B> "group"';
        $groupDate = '2026-01-02';
        $sweetSpot = '3 & <em>';
        $stmt->bind_param('ssss', $title, $candidate, $groupDate, $sweetSpot);
        $stmt->execute();
        $stmt->close();
        $this->runSql("INSERT INTO uses (artifact_id, user_id, use_date) VALUES (10, 1, '2026-02-03')");
    }

    public function test_stored_values_show_exactly_as_typed(): void
    {
        $session = <<<'PHP'
            <?php
            define('DEFAULT_TYPE', 10);
            if (($_SERVER['HTTP_X_TEST_LOGIN'] ?? '') === 'owner') {
                session_start();
                $_SESSION = ['user_id' => 1, 'user_group' => 1, 'player_id' => 100, 'logged_in' => true, 'username' => 'Owner'];
                session_write_close();
            }
            PHP;
        LocalUiRoute::run(self::ROUTE, $this->db, $session, function (LocalPhpServer $server): void {
            $response = $server->request(self::ROUTE, ['X-Test-Login: owner']);
            $this->assertSame(200, $response['status'], $response['body']);
            $this->assertStringContainsString('Tom &amp; &quot;Jerry&quot; &lt;Classic&gt;', $response['body']);

            $page = $this->xpath($response['body']);
            $row = '//table[@id="candidates"]/tbody/tr[1]';
            $this->assertSame('Table & <em> game', trim($page->evaluate("string($row/td[@class='type'])")));
            $this->assertSame('A&<', trim($page->evaluate("string($row/td[@class='users'])")));
            $this->assertSame('B> "group"', trim($page->evaluate("string($row/td[@class='group_and_setting'])")));
            $this->assertSame('2026-01-02', trim($page->evaluate("string($row/td[contains(@class,'group_date')])")));
            $this->assertSame('Tom & "Jerry" <Classic>', trim($page->evaluate("string($row/td[@class='artifact']/a)")));
            $this->assertSame('/artifacts/edit.php?id=10', $page->evaluate("string($row/td[@class='artifact']/a/@href)"));
            $this->assertSame('2026-02-03', trim($page->evaluate("string($row/td[contains(@class,'mostRecentUse')])")));
            $this->assertSame('3 & <em>', trim($page->evaluate("string($row/td[@class='sweet_spot'])")));
            $this->assertSame('2', trim($page->evaluate("string($row/td[@class='minimum_players'])")));
            $this->assertSame('4', trim($page->evaluate("string($row/td[@class='maximum_players'])")));
            $this->assertSame('45', trim($page->evaluate("string($row/td[@class='average_time'])")));
            $this->assertSame('Table & <em> game', trim($page->evaluate('string(//select[@id="typeOptions"]/option)')));
            $this->assertSame(0, $page->query('//main//em | //main//classic')->length);
        });
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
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
