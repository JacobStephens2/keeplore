<?php

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Seam: type_filter(), which answers which of the owner's Types a page shows
 * and remembers the choice in the session. Owner 1 has board-game (1) and
 * film (2); owner 2 has card game (4) and table game (3).
 */
final class TypeFilterTest extends TestCase
{
    private ?\mysqli $db = null;
    private string $databaseName;

    protected function setUp(): void
    {
        if (!getenv('KEEPLORE_TEST_DB_HOST')) {
            $this->markTestSkipped('Set KEEPLORE_TEST_DB_HOST to run MySQL integration tests.');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->db = new \mysqli(
            getenv('KEEPLORE_TEST_DB_HOST'),
            getenv('KEEPLORE_TEST_DB_USER') ?: 'root',
            getenv('KEEPLORE_TEST_DB_PASSWORD') ?: '',
            '',
            (int) (getenv('KEEPLORE_TEST_DB_PORT') ?: 3306)
        );
        $this->databaseName = 'keeplore_test_' . bin2hex(random_bytes(6));
        $this->db->query('CREATE DATABASE ' . $this->databaseName);
        $this->db->select_db($this->databaseName);
        $this->db->set_charset('utf8mb4');
        $this->runSql(file_get_contents(__DIR__ . '/fixtures/proposals.sql'));
        $this->db->query('ALTER TABLE types MODIFY id INT AUTO_INCREMENT, ADD COLUMN user_id INT NULL');
        $this->db->query('UPDATE types SET user_id = 1');
        $this->db->query("INSERT INTO types (id, objectType, user_id) VALUES (3, 'table game', 2), (4, 'card game', 2)");
        require_once PRIVATE_PATH . '/type_filter.php';
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->db->query('DROP DATABASE ' . $this->databaseName);
            $this->db->close();
        }
    }

    public function test_a_post_selects_the_ticked_types_that_are_the_owners_and_remembers_them(): void
    {
        $session = [];

        $filter = type_filter($this->db, 2, 'POST', ['type' => ['3' => '3', '1' => '1', '4' => '4']], $session);

        $this->assertSame(['card game' => 4, 'table game' => 3], $filter['types']);
        $this->assertSame(['4', '3'], $filter['selected']);
        $this->assertSame(['4', '3'], $session['type']);
    }

    public function test_a_post_with_nothing_ticked_selects_none_and_remembers_that(): void
    {
        $session = ['type' => ['3']];

        $filter = type_filter($this->db, 2, 'POST', ['csrf_token' => 'x'], $session);

        $this->assertSame([], $filter['selected']);
        $this->assertSame([], $session['type']);
    }

    public function test_a_get_uses_the_remembered_selection(): void
    {
        $session = ['type' => ['3']];

        $filter = type_filter($this->db, 2, 'GET', [], $session);

        $this->assertSame(['3'], $filter['selected']);
    }

    public function test_a_get_drops_a_remembered_type_that_has_since_been_deleted(): void
    {
        $session = ['type' => ['3', '4']];
        $this->db->query('DELETE FROM types WHERE id = 4');

        $filter = type_filter($this->db, 2, 'GET', [], $session);

        $this->assertSame(['3'], $filter['selected']);
    }

    public function test_a_get_selects_all_when_nothing_remembered_survives(): void
    {
        $session = ['type' => ['4']];
        $this->db->query('DELETE FROM types WHERE id = 4');

        $filter = type_filter($this->db, 2, 'GET', [], $session);

        $this->assertSame(['3'], $filter['selected']);
    }

    public function test_a_get_reads_a_legacy_name_to_id_map_as_its_ids(): void
    {
        $session = ['type' => ['table game' => 3]];

        $filter = type_filter($this->db, 2, 'GET', [], $session);

        $this->assertSame(['3'], $filter['selected']);
    }

    public function test_a_get_treats_the_legacy_1_as_nothing_remembered(): void
    {
        $session = ['type' => '1'];

        $filter = type_filter($this->db, 2, 'GET', [], $session);

        $this->assertSame(['4', '3'], $filter['selected']);
    }

    public function test_a_get_with_nothing_remembered_selects_all_the_owners_types(): void
    {
        $session = [];

        $filter = type_filter($this->db, 2, 'GET', [], $session);

        $this->assertSame(['4', '3'], $filter['selected']);
    }

    public function test_a_get_remembers_nothing_so_a_type_created_later_is_selected_too(): void
    {
        $session = [];
        type_filter($this->db, 2, 'GET', [], $session);
        $this->db->query("INSERT INTO types (id, objectType, user_id) VALUES (5, 'book', 2)");

        $filter = type_filter($this->db, 2, 'GET', [], $session);

        $this->assertSame([], $session);
        $this->assertSame(['5', '4', '3'], $filter['selected']);
    }

    public function test_a_get_never_selects_another_owners_remembered_type(): void
    {
        $session = ['type' => ['1', '2']];

        $filter = type_filter($this->db, 2, 'GET', [], $session);

        $this->assertSame(['4', '3'], $filter['selected']);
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
