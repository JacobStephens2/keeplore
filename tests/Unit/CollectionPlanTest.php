<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once PRIVATE_PATH . '/collection_plan.php';

final class CollectionPlanTest extends TestCase
{
    private const JACOB_2022_2026_PLAYS = [
        1 => 111, // Must be ignored (unlogged co-players / solo excluded).
        2 => 132,
        3 => 69,
        4 => 97,
        5 => 42,
        6 => 34,
        7 => 10,
        8 => 12,
        9 => 10,
        10 => 3,
        11 => 1,
        15 => 1,
        16 => 1,
    ];

    public function test_play_shares_ignore_solo_and_roll_above_max_count(): void
    {
        $shares = \collection_play_shares(self::JACOB_2022_2026_PLAYS, 10);

        $this->assertSame(412, $shares['total']);
        $this->assertSame(132, $shares['counts'][2]);
        $this->assertSame(6, $shares['counts'][10]); // 3 + 1 + 1 + 1 rolled into 10p+.
        $this->assertEqualsWithDelta(132 / 412, $shares['shares'][2], 0.0001);
        $this->assertEqualsWithDelta(6 / 412, $shares['shares'][10], 0.0001);
    }

    public function test_play_shares_handle_empty_history(): void
    {
        $shares = \collection_play_shares([1 => 5], 6);

        $this->assertSame(0, $shares['total']);
        $this->assertSame([2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0], $shares['counts']);
        $this->assertSame(0.0, $shares['shares'][2]);
    }

    public function test_flat_min_sets_minimum_floor_for_every_count(): void
    {
        $shares = \collection_play_shares(self::JACOB_2022_2026_PLAYS, 12);
        $targets = \collection_plan_targets('flat_min', 3, 0, $shares, 12);

        $this->assertCount(11, $targets);
        for ($n = 2; $n <= 12; $n++) {
            $this->assertSame(3, $targets[$n]);
        }
    }

    public function test_proportional_topup_matches_event_2_hamilton_45_slots(): void
    {
        // Across 2p..10p+ (max_count = 10) with floor 1 on 45 slots:
        $shares = \collection_play_shares(self::JACOB_2022_2026_PLAYS, 10);
        $targets = \collection_plan_targets('proportional_topup', 1, 45, $shares, 10);

        $this->assertSame(
            [2 => 14, 3 => 7, 4 => 11, 5 => 5, 6 => 4, 7 => 1, 8 => 1, 9 => 1, 10 => 1],
            $targets
        );
        $this->assertSame(45, array_sum($targets));
    }

    public function test_proportional_topup_lifts_only_short_counts_without_rescaling(): void
    {
        $shares = \collection_play_shares(self::JACOB_2022_2026_PLAYS, 10);
        $targets = \collection_plan_targets('proportional_topup', 3, 45, $shares, 10);

        $this->assertSame(
            [2 => 14, 3 => 7, 4 => 11, 5 => 5, 6 => 4, 7 => 3, 8 => 3, 9 => 3, 10 => 3],
            $targets
        );
    }

    public function test_proportional_scaled_matches_floor_3_hamilton_75_slots(): void
    {
        $shares = \collection_play_shares(self::JACOB_2022_2026_PLAYS, 12);
        $targets = \collection_plan_targets('proportional_scaled', 3, 75, $shares, 12);

        $this->assertSame(
            [2 => 20, 3 => 11, 4 => 15, 5 => 6, 6 => 5, 7 => 3, 8 => 3, 9 => 3, 10 => 3, 11 => 3, 12 => 3],
            $targets
        );
        $this->assertSame(75, array_sum($targets));
    }

    public function test_proportional_targets_fall_back_to_uniform_when_no_plays_exist(): void
    {
        $shares = \collection_play_shares([], 5);
        $targets = \collection_plan_targets('proportional_scaled', 2, 12, $shares, 5);

        $this->assertSame([2 => 3, 3 => 3, 4 => 3, 5 => 3], $targets);
    }

    public function test_collection_plan_computes_coverage_pareto_acquire_and_cull_diff(): void
    {
        $chess = [
            'id' => 1, 'Title' => 'Chess', 'MnP' => 2, 'MxP' => 2, 'SS' => '02',
            'Age' => 6, 'MnT' => 10, 'MxT' => 40, 'is_kept' => true,
            'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
            'last_use' => '2026-12-25', 'tags' => ['main'], 'note' => '2p anchor',
        ];
        $agricola = [
            'id' => 2, 'Title' => 'Agricola', 'MnP' => 1, 'MxP' => 5, 'SS' => '03,04',
            'Age' => 12, 'MnT' => 30, 'MxT' => 150, 'is_kept' => true,
            'is_in_secondary_collection' => true, 'to_get_rid_of' => false,
            'last_use' => '2026-09-26', 'tags' => ['main'], 'note' => '',
        ];
        $wishlist = [
            'id' => 3, 'Title' => 'Blood Bound', 'MnP' => 6, 'MxP' => 12, 'SS' => '08,10,12',
            'Age' => 12, 'MnT' => 30, 'MxT' => 30, 'is_kept' => false,
            'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
            'last_use' => null, 'tags' => [], 'note' => 'proposal',
        ];
        $extraKept = [
            'id' => 4, 'Title' => 'Azul', 'MnP' => 2, 'MxP' => 4, 'SS' => '02',
            'Age' => 8, 'MnT' => 30, 'MxT' => 45, 'is_kept' => true,
            'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
            'last_use' => '2026-01-10', 'tags' => ['casual'], 'note' => '',
        ];
        $extraKeptOld = [
            'id' => 5, 'Title' => 'Old Box', 'MnP' => 2, 'MxP' => 4, 'SS' => '04',
            'Age' => 10, 'MnT' => 60, 'MxT' => 60, 'is_kept' => true,
            'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
            'last_use' => '2020-01-01', 'tags' => [], 'note' => '',
        ];

        $collection = [
            'name' => 'Core',
            'items' => [$chess, $agricola, $wishlist],
            'is_live_kept' => false,
            'target_mode' => 'flat_min',
            'min_per_count' => 1,
            'slot_budget' => 0,
            'max_count' => 4,
        ];
        $keptGames = [$chess, $agricola, $extraKept, $extraKeptOld];
        $playSummary = [
            'by_player_count' => [2 => 10, 3 => 5, 4 => 5],
            'by_item' => [1 => 6, 2 => 4, 4 => 2, 5 => 0],
        ];

        $plan = \collection_plan($collection, $keptGames, $playSummary, ['order' => 'desc']);

        // Pareto counts only kept items in coverage numerator/denominator.
        $this->assertSame(3, $plan['pareto']['total_boxes']);
        $this->assertSame(2, $plan['pareto']['kept_boxes']);
        $this->assertSame(1, $plan['pareto']['to_acquire_boxes']);
        $this->assertSame(1, $plan['pareto']['secondary_boxes']);
        $this->assertSame(3, $plan['pareto']['total_slots']); // 2p:1, 3p:1, 4p:1 (Blood Bound > max_count=4)
        $this->assertSame(10, $plan['pareto']['plays_covered']);
        $this->assertSame(12, $plan['pareto']['total_kept_plays']);
        $this->assertEqualsWithDelta(83.3, $plan['pareto']['play_coverage_pct'], 0.1);
        $this->assertEqualsWithDelta(5.0, $plan['pareto']['plays_per_kept_box'], 0.01);

        // Acquisition list holds only unkept items.
        $this->assertSame(['Blood Bound'], array_column($plan['to_acquire']['items'], 'Title'));
        $this->assertStringContainsString('- [ ] Blood Bound', $plan['to_acquire']['text']);

        // Cull candidates exclude items already in collection and sort by plays desc.
        $this->assertSame(['Azul', 'Old Box'], array_column($plan['cull_candidates'], 'Title'));

        // Order desc puts 12p/10p/8p before 4p/3p/2p.
        $labels = array_column($plan['groups'], 'label');
        $this->assertSame('12 players', $labels[0]);
        $this->assertSame('2 players', $labels[count($labels) - 1]);
        $this->assertStringContainsString('# 12 players', $plan['text']);
    }

    public function test_live_kept_collection_has_no_cull_candidates(): void
    {
        $game = [
            'id' => 1, 'Title' => 'Chess', 'MnP' => 2, 'MxP' => 2, 'SS' => '02',
            'Age' => 6, 'MnT' => 10, 'MxT' => 40, 'is_kept' => true,
            'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
            'last_use' => '2026-12-25', 'tags' => [], 'note' => '',
        ];
        $plan = \collection_plan(
            ['name' => 'My Kept Collection', 'items' => [$game], 'is_live_kept' => true],
            [$game],
            ['by_player_count' => [], 'by_item' => []]
        );

        $this->assertSame([], $plan['cull_candidates']);
    }

    public function test_view_normalizes_invalid_dates_and_auto_subgroups_by_tag(): void
    {
        $view = \collection_plan_view([
            'by' => 'players',
            'then' => 'none',
            'tags' => 'Casual, Main, casual',
            'shelf' => 'front',
            'play_since' => '2026-02-30',
            'order' => 'sideways',
        ]);

        $this->assertSame('tag', $view['then']);
        $this->assertSame('casual, main', $view['tags']);
        $this->assertSame('front', $view['shelf']);
        $this->assertSame('', $view['play_since']);
        $this->assertSame('asc', $view['order']);
    }

    public function test_coverage_tracks_per_count_roles_and_front_shelf_without_banding(): void
    {
        $items = [
            [
                'id' => 1, 'Title' => 'Chess', 'MnP' => 2, 'MxP' => 2, 'SS' => '02',
                'Age' => 6, 'MnT' => 10, 'MxT' => 40, 'is_kept' => true,
                'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
                'last_use' => '2026-12-25', 'tags' => ['main'], 'shelf' => 'front', 'note' => '',
            ],
            [
                'id' => 2, 'Title' => 'Hot Streak', 'MnP' => 2, 'MxP' => 9, 'SS' => '05,06',
                'Age' => 8, 'MnT' => 15, 'MxT' => 30, 'is_kept' => true,
                'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
                'last_use' => '2026-10-03', 'tags' => ['casual'], 'shelf' => 'front', 'note' => '',
            ],
            [
                'id' => 3, 'Title' => 'Clocktower', 'MnP' => 7, 'MxP' => 15, 'SS' => '09,10',
                'Age' => 14, 'MnT' => 60, 'MxT' => 120, 'is_kept' => true,
                'is_in_secondary_collection' => true, 'to_get_rid_of' => false,
                'last_use' => '2026-08-29', 'tags' => ['main'], 'shelf' => 'bench', 'note' => '',
            ],
            [
                'id' => 4, 'Title' => 'Here Fishy', 'MnP' => 2, 'MxP' => 4, 'SS' => '',
                'Age' => 4, 'MnT' => 10, 'MxT' => 15, 'is_kept' => true,
                'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
                'last_use' => '2026-10-03', 'tags' => ['kids'], 'shelf' => 'exception', 'note' => 'kids',
            ],
        ];
        $plays = ['by_player_count' => [1 => 9, 2 => 5, 5 => 2, 6 => 1, 9 => 2], 'by_item' => [1 => 5, 2 => 3, 3 => 2, 4 => 1]];

        // A stale remembered 'by' => 'band' falls back safely to 'players'.
        $plan = \collection_plan(['name' => 'PerCount', 'items' => $items, 'max_count' => 10], $items, $plays, ['by' => 'band', 'shelf' => 'front']);
        $this->assertSame('players', $plan['view']['by']);
        $this->assertArrayNotHasKey('context_matrix', $plan);

        $byCount = array_column($plan['coverage'], null, 'players');
        $this->assertSame([2, 3, 4, 5, 6, 7, 8, 9, 10], array_keys($byCount));
        $this->assertSame(1, $byCount[2]['actual']);
        $this->assertSame(1, $byCount[2]['main']);
        $this->assertSame(1, $byCount[2]['front']);
        $this->assertSame(1, $byCount[5]['actual']);
        $this->assertSame(1, $byCount[5]['casual']);
        $this->assertSame(20.0, $byCount[5]['play_share']);
        $this->assertSame(1, $byCount[6]['actual']);
        $this->assertSame(1, $byCount[6]['casual']);
        $this->assertSame(10.0, $byCount[6]['play_share']);
        $this->assertSame(1, $byCount[9]['actual']);
        $this->assertSame(0, $byCount[9]['front']);
        $this->assertSame(20.0, $byCount[9]['play_share']);
        $this->assertSame(1, $byCount[10]['actual']);

        // Shelf filter narrows groups/filtered_count/text while preserving full-collection pareto & coverage.
        $this->assertSame(4, $plan['pareto']['total_boxes']);
        $this->assertSame(2, $plan['pareto']['front_boxes']);
        $this->assertSame(1, $plan['pareto']['bench_boxes']);
        $this->assertSame(1, $plan['pareto']['exception_boxes']);
        $this->assertTrue($plan['pareto']['has_shelves']);
        $this->assertSame(2, $plan['filtered_count']);
        $this->assertSame(['2 players', '5 players', '6 players'], array_column($plan['groups'], 'label'));
        $this->assertStringContainsString('Front shelf', $plan['text']);
        $this->assertStringNotContainsString('Clocktower', $plan['text']);
    }

    public function test_shelf_grouping_orders_front_bench_exception_then_unassigned(): void
    {
        $base = [
            'MnP' => 2, 'MxP' => 4, 'SS' => '02', 'Age' => 8, 'MnT' => 20, 'MxT' => 40,
            'is_kept' => true, 'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
            'last_use' => null, 'tags' => [], 'note' => '',
        ];
        $items = [
            ['id' => 1, 'Title' => 'Unset', 'shelf' => ''] + $base,
            ['id' => 2, 'Title' => 'Grail', 'shelf' => 'exception'] + $base,
            ['id' => 3, 'Title' => 'Spare', 'shelf' => 'bench'] + $base,
            ['id' => 4, 'Title' => 'Daily', 'shelf' => 'front'] + $base,
        ];
        $plan = \collection_plan(['name' => 'Shelves', 'items' => $items], $items, ['by_player_count' => [], 'by_item' => []], ['by' => 'shelf']);

        $this->assertSame(['Front shelf', 'Bench', 'Exception', 'Unassigned'], array_column($plan['groups'], 'label'));
    }

    public function test_buy_links_parse_and_validate_http_urls_only(): void
    {
        $raw = "BGG Market ($60) | https://boardgamegeek.com/market/product/4142660\n\nhttps://www.kickstarter.com/projects/maydaygames/wolf-street\n";
        $normalized = \collection_validate_buy_links($raw);
        $parsed = \collection_parse_buy_links($normalized);

        $this->assertCount(2, $parsed);
        $this->assertSame('BGG Market ($60)', $parsed[0]['label']);
        $this->assertSame('https://boardgamegeek.com/market/product/4142660', $parsed[0]['url']);
        $this->assertSame('www.kickstarter.com/projects/maydaygames/wolf-street', $parsed[1]['label']);
        $this->assertSame('https://www.kickstarter.com/projects/maydaygames/wolf-street', $parsed[1]['url']);

        foreach (['javascript:alert(1)', 'not a url', 'Label | ftp://example.com/file'] as $bad) {
            try {
                \collection_validate_buy_links($bad);
                $this->fail('Accepted invalid buy link: ' . $bad);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_occasion_buys_are_excluded_from_active_counts_targets_and_matrix(): void
    {
        $active = [
            'id' => 1, 'Title' => 'Chess', 'MnP' => 2, 'MxP' => 2, 'SS' => '02',
            'Age' => 6, 'MnT' => 10, 'MxT' => 40, 'is_kept' => true,
            'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
            'last_use' => '2026-12-25', 'tags' => ['main'], 'shelf' => 'front', 'note' => '', 'buy_links' => '',
        ];
        $occasion = [
            'id' => 2, 'Title' => 'Panic on Wall Street', 'MnP' => 5, 'MxP' => 11, 'SS' => '07,08,09,10,11',
            'Age' => 10, 'MnT' => 30, 'MxT' => 45, 'is_kept' => false,
            'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
            'last_use' => null, 'tags' => ['main'], 'shelf' => 'occasion', 'note' => 'Before 7-11p',
            'buy_links' => 'BGG Market | https://boardgamegeek.com/market/product/4142660',
        ];
        $plan = \collection_plan(
            ['name' => 'Core', 'items' => [$active, $occasion], 'target_mode' => 'flat_min', 'min_per_count' => 1, 'max_count' => 10],
            [$active],
            ['by_player_count' => [2 => 5], 'by_item' => [1 => 5]]
        );

        $this->assertSame(1, $plan['active_count']);
        $this->assertSame(1, $plan['pareto']['total_boxes']);
        $this->assertSame(1, $plan['pareto']['kept_boxes']);
        $this->assertSame(0, $plan['pareto']['to_acquire_boxes']);
        $this->assertSame(1, $plan['pareto']['occasion_boxes']);
        $this->assertSame(1, $plan['pareto']['total_slots']); // only Chess (2p)
        $this->assertSame([], $plan['to_acquire']['items']);
        $this->assertSame([2], array_column($plan['occasion_buys']['items'], 'id'));
        $this->assertSame('BGG Market', $plan['occasion_buys']['items'][0]['links'][0]['label']);
        $this->assertStringContainsString('Panic on Wall Street', $plan['occasion_buys']['text']);
        $this->assertStringContainsString('https://boardgamegeek.com/market/product/4142660', $plan['occasion_buys']['text']);
        $this->assertStringNotContainsString('Panic on Wall Street', $plan['text']);
    }

    public function test_custom_targets_mode_and_formula_overrides_including_zero_clear(): void
    {
        $shares = \collection_play_shares(self::JACOB_2022_2026_PLAYS, 6);

        // Standalone custom mode
        $custom = \collection_plan_targets('custom', 0, 0, $shares, 6, [2 => 10, 5 => 4]);
        $this->assertSame([2 => 10, 5 => 4], $custom);

        // Formula mode with override (2 => 11) and explicit clear (6 => 0)
        $base = \collection_plan_targets('flat_min', 3, 0, $shares, 6);
        $overridden = \collection_plan_targets('flat_min', 3, 0, $shares, 6, [2 => 11, 6 => 0]);
        $this->assertSame(3, $base[2]);
        $this->assertSame([2 => 11, 3 => 3, 4 => 3, 5 => 3], $overridden);

        // Validate & reject invalid inputs
        $this->assertSame('{"2":10,"5":4}', \collection_validate_custom_targets(['5' => '4', '2' => '10', '3' => '']));
        $this->assertNull(\collection_validate_custom_targets(['2' => '  ', '3' => null]));
        foreach ([['2' => '-1'], ['2' => '100'], ['2' => 'abc'], ['1' => '3'], ['21' => '3']] as $bad) {
            try {
                \collection_validate_custom_targets($bad);
                $this->fail('Accepted invalid custom targets: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Full collection_plan exposes formula_target, is_custom_target, and has_targets
        $plan = \collection_plan(
            ['name' => 'Custom', 'items' => [], 'target_mode' => 'flat_min', 'min_per_count' => 3, 'max_count' => 4, 'custom_targets' => ['2' => 11, '4' => 0]],
            [],
            ['by_player_count' => [], 'by_item' => []]
        );
        $byCount = array_column($plan['coverage'], null, 'players');
        $this->assertTrue($plan['has_targets']);
        $this->assertSame(11, $byCount[2]['target']);
        $this->assertSame(3, $byCount[2]['formula_target']);
        $this->assertTrue($byCount[2]['is_custom_target']);
        $this->assertSame(3, $byCount[3]['target']);
        $this->assertFalse($byCount[3]['is_custom_target']);
        $this->assertNull($byCount[4]['target']);
        $this->assertSame(3, $byCount[4]['formula_target']);
        $this->assertTrue($byCount[4]['is_custom_target']);
        $this->assertStringContainsString('2 custom', $plan['target_label']);
    }

    public function test_played_in_window_lists_only_played_kept_games_with_shares_and_status(): void
    {
        $base = [
            'MnP' => 2, 'MxP' => 4, 'SS' => '02', 'Age' => 8, 'MnT' => 20, 'MxT' => 40,
            'is_kept' => true, 'is_in_secondary_collection' => false, 'to_get_rid_of' => false,
            'tags' => [], 'note' => '', 'buy_links' => '',
        ];
        $front = ['id' => 1, 'Title' => 'Chess', 'shelf' => 'front', 'last_use' => '2026-12-01'] + $base;
        $unassigned = ['id' => 2, 'Title' => 'Beta', 'shelf' => '', 'last_use' => '2026-10-01'] + $base;
        $outsideRecent = ['id' => 3, 'Title' => 'Delta', 'shelf' => '', 'last_use' => '2026-11-01'] + $base;
        $outsideAlpha = ['id' => 4, 'Title' => 'Alpha', 'shelf' => '', 'last_use' => '2026-11-01'] + $base;
        $occasion = ['id' => 5, 'Title' => 'Occasion Game', 'shelf' => 'occasion', 'last_use' => '2026-09-01'] + $base;
        $zeroPlays = ['id' => 6, 'Title' => 'Unplayed', 'shelf' => '', 'last_use' => '2020-01-01'] + $base;
        $unkeptPlayed = ['id' => 7, 'Title' => 'Borrowed', 'is_kept' => false, 'shelf' => 'front', 'last_use' => '2026-12-10'] + $base;

        $plan = \collection_plan(
            ['name' => 'Window', 'items' => [$front, $unassigned, $occasion, $unkeptPlayed], 'play_since' => '2022-01-01'],
            [$front, $unassigned, $outsideRecent, $outsideAlpha, $occasion, $zeroPlays],
            ['by_player_count' => [2 => 10], 'by_item' => [1 => 5, 2 => 2, 3 => 2, 4 => 2, 5 => 1, 6 => 0, 7 => 9]]
        );

        $played = $plan['played_in_window'];
        // Excludes unkept (id=7) and zero-play kept (id=6); sorts by plays DESC, last_use DESC, Title ASC.
        $this->assertSame(['Chess', 'Alpha', 'Delta', 'Beta', 'Occasion Game'], array_column($played, 'Title'));

        // Sums reconcile exactly with play coverage numerator and denominator.
        $totalPlayed = array_sum(array_column($played, 'plays_in_window'));
        $inCollectionPlayed = array_sum(array_column(
            array_filter($played, fn (array $g): bool => !empty($g['in_collection'])),
            'plays_in_window'
        ));
        $this->assertSame(12, $totalPlayed);
        $this->assertSame($plan['pareto']['total_kept_plays'], $totalPlayed);
        $this->assertSame(7, $inCollectionPlayed);
        $this->assertSame($plan['pareto']['plays_covered'], $inCollectionPlayed);

        $byId = array_column($played, null, 'id');
        $this->assertEqualsWithDelta(41.7, $byId[1]['play_share'], 0.01);
        $this->assertTrue($byId[1]['in_collection']);
        $this->assertSame('front', $byId[1]['shelf']);

        $this->assertTrue($byId[2]['in_collection']);
        $this->assertSame('', $byId[2]['shelf']);

        $this->assertFalse($byId[3]['in_collection']);
        $this->assertSame('', $byId[3]['shelf']);

        $this->assertFalse($byId[5]['in_collection']);
        $this->assertSame('occasion', $byId[5]['shelf']);
        $this->assertEqualsWithDelta(8.3, $byId[5]['play_share'], 0.01);
    }
}
