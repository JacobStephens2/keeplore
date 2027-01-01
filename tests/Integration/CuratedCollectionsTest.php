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
        $this->collections()->updateItem($id, 10, ['note' => '2p anchor', 'shelf' => 'front']);

        $items = $this->collections()->find($id)['items'];
        $this->assertCount(2, $items);
        $byId = array_column($items, null, 'id');
        $this->assertSame('2p anchor', $byId[10]['note']);
        $this->assertSame('front', $byId[10]['shelf']);

        $this->collections()->updateItem($id, 10, ['shelf' => 'exception']);
        $byId = array_column($this->collections()->find($id)['items'], null, 'id');
        $this->assertSame('2p anchor', $byId[10]['note']); // note preserved when omitted
        $this->assertSame('exception', $byId[10]['shelf']);

        try {
            $this->collections()->updateItem($id, 10, ['shelf' => 'attic']);
            $this->fail('Accepted invalid shelf tier.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->collections()->removeItem($id, 11);
        $this->assertCount(1, $this->collections()->find($id)['items']);

        $this->expectException(\InvalidArgumentException::class);
        $this->collections()->addItems($id, [20]); // belongs to user 2
    }

    public function test_occasion_buys_save_update_promote_and_stay_out_of_active_counts(): void
    {
        $api = $this->collections();
        $id = $api->save(['name' => 'Core']);
        $api->addItems($id, [10]);
        $api->saveOccasionBuy($id, 11, 'Before big party', "Market | https://example.com/wolf\nhttps://example.com/ks");

        $summary = $api->all()[0];
        $this->assertSame(1, $summary['item_count']);
        $this->assertSame(1, $summary['kept_count']);
        $this->assertSame(1, $summary['occasion_count']);

        $page = $api->page($id, [], []);
        $this->assertSame(1, $page['plan']['active_count']);
        $this->assertSame([11], array_column($page['plan']['occasion_buys']['items'], 'id'));
        $this->assertCount(2, $page['plan']['occasion_buys']['items'][0]['links']);

        try {
            $api->saveOccasionBuy($id, 11, 'Bad', 'javascript:alert(1)');
            $this->fail('Accepted javascript URL.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Promote to Front shelf without wiping note.
        $api->updateItem($id, 11, ['shelf' => 'front']);
        $byId = array_column($api->find($id)['items'], null, 'id');
        $this->assertSame('front', $byId[11]['shelf']);
        $this->assertSame('Before big party', $byId[11]['note']);
        $this->assertSame(2, $api->all()[0]['item_count']);
        $this->assertSame(0, $api->all()[0]['occasion_count']);
    }

    public function test_custom_targets_save_preserve_clear_and_reject_invalid_values(): void
    {
        $api = $this->collections();
        $id = $api->save([
            'name' => 'Custom Shelf',
            'target_mode' => 'flat_min',
            'min_per_count' => 3,
            'max_count' => 5,
            'custom_targets' => ['2' => '6', '4' => '0'],
        ]);

        $col = $api->find($id);
        $this->assertSame([2 => 6, 4 => 0], $col['custom_targets']);

        // Updating header without custom_targets preserves existing overrides.
        $api->save(['name' => 'Custom Shelf 2', 'target_mode' => 'flat_min', 'min_per_count' => 3, 'max_count' => 5], $id);
        $this->assertSame([2 => 6, 4 => 0], $api->find($id)['custom_targets']);

        // Inline saveCustomTargets replaces overrides and feeds collection_plan targets.
        $api->saveCustomTargets($id, [2 => 5, 3 => 2]);
        $page = $api->page($id, [], []);
        $byCount = array_column($page['plan']['coverage'], null, 'players');
        $this->assertSame(5, $byCount[2]['target']);
        $this->assertTrue($byCount[2]['is_custom_target']);
        $this->assertSame(3, $byCount[2]['formula_target']);
        $this->assertSame(2, $byCount[3]['target']);
        $this->assertSame(3, $byCount[4]['target']);
        $this->assertFalse($byCount[4]['is_custom_target']);

        try {
            $api->saveCustomTargets($id, [2 => 'abc']);
            $this->fail('Accepted invalid custom target.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Clearing removes all overrides.
        $api->saveCustomTargets($id, []);
        $this->assertSame([], $api->find($id)['custom_targets']);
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

    public function test_kept_page_compares_the_visible_games_including_remembered_flagged_games(): void
    {
        $this->runSql("INSERT INTO uses (artifact_id, user_id, use_date) VALUES
            (11, 1, '2026-02-02'), (12, 1, '2026-02-02'), (20, 2, '2026-02-02')");
        $api = $this->collections();
        $page = $api->keptPage([], []);
        $this->assertSame('Sweet spot', $page['dimensions']['players']);
        $this->assertSame('At least N per count', $page['target_modes']['flat_min']);
        $this->assertTrue($page['collection']['is_live_kept']);
        $this->assertSame([10], array_column($page['collection']['items'], 'id'));
        $this->assertSame(1, $page['plan']['pareto']['total_kept_plays']);
        $this->assertSame([], $page['plan']['cull_candidates']);

        $included = $api->keptPage(['include_to_get_rid_of' => 'on', 'max_count' => '30'], []);
        $this->assertSame($included['plan']['view'], $included['remember']);
        $again = $api->keptPage([], $included['remember']);
        $this->assertSame(20, $again['plan']['view']['max_count']);
        $this->assertSame([11, 10], array_column($again['collection']['items'], 'id'));
        $this->assertSame(2, $again['plan']['pareto']['plays_covered']);
        $this->assertSame(2, $again['plan']['pareto']['total_kept_plays']);
        $this->assertSame([], $again['plan']['cull_candidates']);

        $recent = $api->keptPage(['play_since' => '2026-02-02', 'by' => 'none'], $again['remember']);
        $this->assertSame([1, 0], array_column($recent['plan']['groups'][0]['items'], 'plays_in_window'));
        $this->assertSame(1, $recent['plan']['pareto']['total_kept_plays']);
        $excluded = $api->keptPage(['include_to_get_rid_of' => '0'], $recent['remember']);
        $this->assertSame([10], array_column($excluded['collection']['items'], 'id'));
        $this->assertSame(0, $excluded['plan']['pareto']['total_kept_plays']);

        $this->runSql("UPDATE games SET is_kept = 0 WHERE user_id = 1");
        $empty = $api->keptPage([], $again['remember']);
        $this->assertSame([], $empty['collection']['items']);
        $this->assertSame(0, $empty['plan']['pareto']['total_kept_plays']);
    }

    public function test_snapshot_kept_filters_to_games(): void
    {
        $snapId = $this->collections()->snapshotKept('Jan Snapshot', false);
        $snap = $this->collections()->find($snapId);
        $this->assertFalse($snap['is_live_kept']);
        $this->assertSame([10], array_column($snap['items'], 'id'));
    }

    public function test_saved_page_keeps_membership_and_picker_separate_from_the_kept_comparison(): void
    {
        $api = $this->collections();
        $id = $api->save(['name' => 'Core shelf']);
        $this->assertNull($this->collections(2)->page($id, [], []));
        $this->assertNull($api->page(999, [], []));
        $empty = $api->page($id, [], []);
        $this->assertSame([], $empty['collection']['items']);
        $this->assertSame([12, 11, 10, 13], array_column($empty['items_to_add'], 'id'));
        $this->assertSame([10], array_column($empty['plan']['cull_candidates'], 'id'));
        $this->assertSame('Tag', $empty['dimensions']['tag']);
        $this->assertFalse($empty['by_tag']);

        $this->runSql("UPDATE games SET Title = 'Azul', is_kept = 1 WHERE id = 13;
            INSERT INTO games (id, user_id, Title, type_id, is_kept) VALUES
                (14, 1, 'Carcassonne', 1, 0), (15, 1, 'Catan', 1, 0);
            INSERT INTO item_tags (user_id, artifact_id, tag) VALUES (1, 10, 'casual');
            INSERT INTO curated_collection_items (collection_id, artifact_id, note) VALUES
                ($id, 20, 'Private'), ($id, 15, ''), ($id, 14, 'Try first'), ($id, 10, '')");
        $page = $api->page($id, ['by' => 'tag'], []);
        $this->assertTrue($page['by_tag']);
        $this->assertSame([14, 10, 15], array_column($page['collection']['items'], 'id'));
        $this->assertSame([12, 11, 13], array_column($page['items_to_add'], 'id'));
        $this->assertSame([false, true, true], array_column($page['items_to_add'], 'is_game'));
        $this->assertSame([14, 15], array_column($page['plan']['to_acquire']['items'], 'id'));
        $this->assertContains('casual', array_column($page['plan']['groups'], 'label'));
        $this->assertSame('Try first', $page['plan']['to_acquire']['items'][0]['note']);
        $this->assertStringContainsString('Try first', $page['plan']['to_acquire']['text']);
        $this->assertStringContainsString('Catan', $page['plan']['text']);
        $this->assertSame([13], array_column($page['plan']['cull_candidates'], 'id'));
        $this->assertSame(1, $page['plan']['pareto']['total_kept_plays']);
    }

    public function test_saved_page_applies_one_play_window_to_all_plays_and_multiplayer_targets(): void
    {
        $api = $this->collections();
        $id = $api->save([
            'name' => 'Two or three',
            'target_mode' => 'proportional_scaled',
            'slot_budget' => 6,
            'max_count' => 3,
            'play_since' => '2020-01-01',
        ]);
        $api->addItems($id, [10]);
        $this->runSql("DELETE FROM uses;
            INSERT INTO uses (id, artifact_id, user_id, use_date) VALUES
                (10, 10, 1, '2026-06-01'), (11, 10, 1, '2026-06-02'),
                (12, 10, 1, '2026-05-31'), (13, 12, 1, '2026-06-03'),
                (14, 13, 1, '2026-06-02'), (15, 20, 2, '2026-06-01');
            INSERT INTO uses_players (use_id, player_id, user_id) VALUES
                (10, 100, 1), (10, 101, 1), (11, 100, 1),
                (12, 100, 1), (12, 101, 1), (12, 102, 1),
                (13, 100, 1), (13, 101, 1),
                (14, 100, 1), (14, 101, 1), (14, 102, 1),
                (15, 200, 2), (15, 201, 2)");

        $page = $api->page($id, [
            'by' => 'none', 'order' => 'desc', 'play_since' => '2026-06-01',
        ], ['max_count' => 8]);
        $this->assertSame([
            'by' => 'none', 'then' => 'none', 'tags' => '', 'shelf' => '', 'order' => 'desc', 'play_since' => '2026-06-01',
        ], $page['remember']);
        $plan = $page['plan'];
        $this->assertSame('2026-06-01', $plan['view']['play_since']);
        $this->assertSame(2, $plan['groups'][0]['items'][0]['plays_in_window']);
        $this->assertSame(2, $plan['pareto']['plays_covered']);
        $this->assertSame(2, $plan['pareto']['total_kept_plays']);
        $this->assertSame([2 => 1, 3 => 1], $plan['play_shares']['counts']);
        $this->assertSame([3, 3], array_column($plan['coverage'], 'target'));

        $again = $api->page($id, [], $page['remember']);
        $this->assertSame('none', $again['plan']['view']['by']);
        $this->assertSame('2020-01-01', $again['plan']['view']['play_since']);
        $this->assertSame(3, $again['plan']['pareto']['plays_covered']);
        $this->assertSame([2, 4], array_column($again['plan']['coverage'], 'target'));

        $override = $api->page($id, ['target_mode' => 'flat_min', 'min_per_count' => '5'], $again['remember']);
        $this->assertSame([5, 5], array_column($override['plan']['coverage'], 'target'));
        $restored = $api->page($id, [], $override['remember']);
        $this->assertSame([2, 4], array_column($restored['plan']['coverage'], 'target'));
    }
}
