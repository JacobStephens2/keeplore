<?php

namespace Tests\Integration;

require_once __DIR__ . '/MySqlTestCase.php';

/**
 * Seam: CuratedCollections, the owner's saved collections, live Kept view,
 * copy-from-event, snapshot-kept, and multiplayer play summary.
 */
final class CuratedCollectionsTest extends MySqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->runSql(file_get_contents(__DIR__ . '/fixtures/proposals.sql'));
        $this->runSql($this->schemaTable('uses_players'));
        $this->runSql(file_get_contents(PROJECT_PATH . '/database/migrations/add-item-tags.sql'));
        $this->runSql(file_get_contents(PROJECT_PATH . '/database/migrations/add-events.sql'));
        $this->runSql(file_get_contents(PROJECT_PATH . '/database/migrations/add-event-players.sql'));
        $this->runSql(file_get_contents(PROJECT_PATH . '/database/migrations/add-curated-collections.sql'));
        $this->runSql('ALTER TABLE players ADD COLUMN birth_year INT NULL');
        $this->runSql('ALTER TABLE games RENAME COLUMN mnp TO MnP, RENAME COLUMN mxp TO MxP, RENAME COLUMN ss TO SS,
            RENAME COLUMN mnt TO MnT, RENAME COLUMN mxt TO MxT');
        $this->runSql("UPDATE types SET objectType = 'table game' WHERE id = 1; UPDATE types SET objectType = 'book' WHERE id = 2;");
        $this->runSql("UPDATE games SET type_id = 1, is_kept = 1, SS = '02,04', MnP = 2, MxP = 4 WHERE id = 10");
        $this->runSql("UPDATE games SET type_id = 1, is_kept = 1, SS = '03', MnP = 2, MxP = 4, to_get_rid_of = 1 WHERE id = 11");
        $this->runSql("UPDATE games SET type_id = 2, is_kept = 1 WHERE id = 12");
        $this->runSql("UPDATE games SET type_id = 1, is_kept = 1 WHERE id = 20");
        require_once PRIVATE_PATH . '/classes/CuratedCollections.php';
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

    private function schemaTable(string $table): string
    {
        $schema = file_get_contents(PROJECT_PATH . '/database/local-schema.sql');
        preg_match('/CREATE TABLE IF NOT EXISTS ' . $table . ' \(.*?\) ENGINE=[^;]*;/s', $schema, $match);
        return $match[0];
    }

    private function collections(int $userId = 1): \CuratedCollections
    {
        return new \CuratedCollections($this->db, $userId);
    }

    public function test_owner_can_create_update_and_delete_a_collection(): void
    {
        $id = $this->collections()->save([
            'name' => ' Core Shelf ',
            'notes' => 'Main room',
            'target_mode' => 'proportional_topup',
            'min_per_count' => '3',
            'slot_budget' => '45',
            'max_count' => '12',
            'play_since' => '2022-01-01',
        ]);

        $col = $this->collections()->find($id);
        $this->assertSame('Core Shelf', $col['name']);
        $this->assertSame('proportional_topup', $col['target_mode']);
        $this->assertSame(3, $col['min_per_count']);
        $this->assertSame(45, $col['slot_budget']);
        $this->assertSame(12, $col['max_count']);
        $this->assertSame('2022-01-01', $col['play_since']);
        $this->assertFalse($col['is_live_kept']);

        $this->collections()->save(['name' => 'Apartment Shelf', 'target_mode' => 'flat_min', 'min_per_count' => 2], $id);
        $this->assertSame('Apartment Shelf', $this->collections()->find($id)['name']);

        $this->collections()->delete($id);
        $this->assertNull($this->collections()->find($id));
    }

    public function test_invalid_inputs_are_rejected(): void
    {
        foreach ([
            ['name' => '   '],
            ['name' => 'Bad mode', 'target_mode' => 'magic'],
            ['name' => 'Bad min', 'min_per_count' => 99],
            ['name' => 'Bad max', 'max_count' => 1],
            ['name' => 'Bad date', 'play_since' => '2026-02-30'],
        ] as $input) {
            try {
                $this->collections()->save($input);
                $this->fail('Accepted invalid input: ' . json_encode($input));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_collections_are_owner_scoped(): void
    {
        $id = $this->collections(1)->save(['name' => 'Mine']);

        $this->assertNull($this->collections(2)->find($id));
        $this->assertSame([], $this->collections(2)->all());

        $this->expectException(\OutOfBoundsException::class);
        $this->collections(2)->delete($id);
    }

    public function test_add_update_and_remove_items_with_owner_check(): void
    {
        $id = $this->collections()->save(['name' => 'Tier 1']);

        $this->assertSame(2, $this->collections()->addItems($id, [10, 11, 10]));
        $this->collections()->updateItem($id, 10, ['note' => '2p anchor']);

        $items = $this->collections()->find($id)['items'];
        $this->assertCount(2, $items);
        $byId = array_column($items, null, 'id');
        $this->assertSame('2p anchor', $byId[10]['note']);

        $this->collections()->removeItem($id, 11);
        $this->assertCount(1, $this->collections()->find($id)['items']);

        $this->expectException(\InvalidArgumentException::class);
        $this->collections()->addItems($id, [20]); // belongs to user 2
    }

    public function test_copy_from_event_copies_name_notes_items_and_item_notes(): void
    {
        $this->runSql("INSERT INTO events (id, user_id, name, notes) VALUES (1, 1, 'Sweet Spots', 'Event notes');
            INSERT INTO event_items (event_id, artifact_id, note) VALUES (1, 10, 'core'), (1, 11, 'flex');
            INSERT INTO events (id, user_id, name) VALUES (2, 2, 'Their Event');");

        $colId = $this->collections()->copyFromEvent(1, 'Sweet Spots Collection');
        $col = $this->collections()->find($colId);
        $this->assertSame('Sweet Spots Collection', $col['name']);
        $this->assertSame('Event notes', $col['notes']);
        $byId = array_column($col['items'], null, 'id');
        $this->assertSame('core', $byId[10]['note']);
        $this->assertSame('flex', $byId[11]['note']);

        $this->expectException(\OutOfBoundsException::class);
        $this->collections()->copyFromEvent(2);
    }

    public function test_kept_collection_and_snapshot_kept_filter_to_games(): void
    {
        $live = $this->collections()->keptCollection(false);
        $this->assertTrue($live['is_live_kept']);
        $this->assertSame([10], array_column($live['items'], 'id')); // skips to_get_rid_of (#11) & book (#12)

        $withRid = $this->collections()->keptCollection(true);
        $this->assertSame([11, 10], array_column($withRid['items'], 'id')); // sorted by title: Azul (#11), Catan (#10)

        $snapId = $this->collections()->snapshotKept('Jan Snapshot', false);
        $snap = $this->collections()->find($snapId);
        $this->assertFalse($snap['is_live_kept']);
        $this->assertSame([10], array_column($snap['items'], 'id'));
    }

    public function test_play_summary_filters_to_games_date_and_multiplayer_player_counts(): void
    {
        // Fixture already has use id=1 on item 10. Replace with explicit uses:
        $this->runSql("DELETE FROM uses;
            INSERT INTO uses (id, artifact_id, user_id, use_date) VALUES
                (10, 10, 1, '2026-06-01'), -- 2p game play (in window)
                (11, 10, 1, '2026-06-02'), -- 1p game play (excluded from by_player_count, counted in by_item)
                (12, 10, 1, '2020-01-01'), -- old 3p game play (filtered out by since)
                (13, 12, 1, '2026-06-03'); -- book use (excluded from both)
            INSERT INTO uses_players (use_id, player_id, user_id) VALUES
                (10, 100, 1), (10, 101, 1),
                (11, 100, 1),
                (12, 100, 1), (12, 101, 1), (12, 102, 1),
                (13, 100, 1), (13, 101, 1);");

        $recent = $this->collections()->playSummary('2022-01-01');
        $this->assertSame([2 => 1], $recent['by_player_count']);
        $this->assertSame([10 => 2], $recent['by_item']);

        $allTime = $this->collections()->playSummary(null);
        $this->assertSame([2 => 1, 3 => 1], $allTime['by_player_count']);
        $this->assertSame([10 => 3], $allTime['by_item']);
    }
}
