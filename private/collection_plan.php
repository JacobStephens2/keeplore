<?php

/**
 * Pure domain module for Curated Collections: turns a collection's items,
 * the owner's kept games, and the owner's play summary into sweet-spot
 * coverage targets, play-coverage Pareto stats, acquisition & cull diffs,
 * grouped lists, and plain-text Markdown exports.
 *
 * Public interface:
 * - collection_plan_target_modes()
 * - collection_plan_shelves()
 * - collection_plan_table_bands()
 * - collection_plan_dimensions()
 * - collection_plan_view()
 * - collection_parse_buy_links()
 * - collection_validate_buy_links()
 * - collection_play_shares()
 * - collection_plan_targets()
 * - collection_plan()
 *
 * Every other function here is internal to the module.
 */

require_once __DIR__ . '/item_facts.php';

/** Target modes supported on a curated collection or the live Kept view. */
function collection_plan_target_modes(): array
{
    return [
        'none' => 'No target',
        'flat_min' => 'At least N per count',
        'proportional_topup' => 'Play-proportional + min floor',
        'proportional_scaled' => 'Play-proportional (scaled to floor)',
    ];
}

/** Shelf tiers supported per item inside a curated collection. */
function collection_plan_shelves(): array
{
    return [
        '' => 'Unassigned',
        'front' => 'Front shelf',
        'bench' => 'Bench',
        'exception' => 'Exception',
        'occasion' => 'Occasion-buy',
    ];
}

/**
 * Parse newline-separated buy links ('Label | https://...' or bare URL) into
 * [['label' => string, 'url' => string], ...], keeping only valid http(s) URLs.
 */
function collection_parse_buy_links(string $raw): array
{
    $links = [];
    foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $parsed = collection_parse_buy_link_line($line);
        if ($parsed !== null) {
            $links[] = $parsed;
        }
    }
    return $links;
}

/**
 * Validate and normalize newline-separated buy links (<=2000 chars).
 * Throws InvalidArgumentException if any non-blank line lacks a valid http(s) URL.
 */
function collection_validate_buy_links(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (mb_strlen($raw) > 2000) {
        throw new InvalidArgumentException('Keep buy links to 2,000 characters or fewer.');
    }
    $normalized = [];
    foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $parsed = collection_parse_buy_link_line($line);
        if ($parsed === null) {
            throw new InvalidArgumentException('Enter one http(s) link per line (optional "Label | https://...").');
        }
        $normalized[] = str_contains($line, '|')
            ? $parsed['label'] . ' | ' . $parsed['url']
            : $parsed['url'];
    }
    return implode("\n", $normalized);
}

/** Internal. Parse one non-blank buy-link line or return null if invalid. */
function collection_parse_buy_link_line(string $line): ?array
{
    $label = '';
    $url = $line;
    if (str_contains($line, '|')) {
        [$rawLabel, $rawUrl] = explode('|', $line, 2);
        $label = trim($rawLabel);
        $url = trim($rawUrl);
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return null;
    }
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = (string) ($parts['host'] ?? '');
    if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
        return null;
    }
    if ($label === '') {
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        $label = $path !== '' ? $host . $path : $host;
        if (mb_strlen($label) > 64) {
            $label = mb_substr($label, 0, 61) . '...';
        }
    }
    return ['label' => $label, 'url' => $url];
}

/** Five table bands collapsing individual player counts into practical game-night groups. */
function collection_plan_table_bands(): array
{
    return [
        ['key' => '2p', 'label' => '2 players', 'min' => 2, 'max' => 2],
        ['key' => '3p', 'label' => '3 players', 'min' => 3, 'max' => 3],
        ['key' => '4p', 'label' => '4 players', 'min' => 4, 'max' => 4],
        ['key' => '5-6p', 'label' => '5–6 players', 'min' => 5, 'max' => 6],
        ['key' => '7p+', 'label' => '7+ players', 'min' => 7, 'max' => null],
    ];
}

/** Grouping dimensions supported on a collection page. */
function collection_plan_dimensions(): array
{
    return [
        'players' => 'Sweet spot',
        'band' => 'Table band (2p–7p+)',
        'shelf' => 'Shelf tier',
        'tag' => 'Tag',
        'none' => 'Nothing',
    ];
}

/**
 * Normalize view and optional target overrides from a request + saved row.
 * Invalid dates become '' (all recorded uses). Sweet spot order defaults to asc.
 */
function collection_plan_view(array $request, array $saved = []): array
{
    $dimensions = collection_plan_dimensions();
    $modes = collection_plan_target_modes();

    $saved += [
        'by' => 'players',
        'then' => 'none',
        'tags' => '',
        'shelf' => '',
        'order' => 'asc',
        'play_since' => '',
        'include_to_get_rid_of' => false,
        'target_mode' => 'none',
        'min_per_count' => 0,
        'slot_budget' => 0,
        'max_count' => 12,
    ];

    $pickDim = function (string $key) use ($request, $saved, $dimensions): string {
        $value = $request[$key] ?? null;
        if (is_string($value) && isset($dimensions[$value])) {
            return $value;
        }
        return isset($dimensions[$saved[$key]]) ? $saved[$key] : ($key === 'by' ? 'players' : 'none');
    };

    $by = $pickDim('by');
    $then = $pickDim('then');
    $tags = is_string($request['tags'] ?? null) ? $request['tags'] : (string) $saved['tags'];
    $tags = implode(', ', collection_chosen_tags($tags));
    if ($tags !== '' && $by !== 'tag' && $then === 'none') {
        $then = 'tag';
    }
    $allowedShelves = ['', 'front', 'bench', 'exception', 'unassigned'];
    $rawShelf = array_key_exists('shelf', $request) ? $request['shelf'] : $saved['shelf'];
    $shelf = (is_string($rawShelf) && in_array($rawShelf, $allowedShelves, true)) ? $rawShelf : '';

    $order = ($request['order'] ?? $saved['order']) === 'desc' ? 'desc' : 'asc';

    $rawSince = array_key_exists('play_since', $request) ? $request['play_since'] : $saved['play_since'];
    $playSince = collection_normalize_date(is_string($rawSince) ? $rawSince : '');

    $rawRid = array_key_exists('include_to_get_rid_of', $request) ? $request['include_to_get_rid_of'] : $saved['include_to_get_rid_of'];
    $includeRid = $rawRid === true || $rawRid === 1 || $rawRid === '1' || $rawRid === 'on';

    $modeCandidate = $request['target_mode'] ?? $saved['target_mode'];
    $targetMode = (is_string($modeCandidate) && isset($modes[$modeCandidate])) ? $modeCandidate : 'none';

    $minPerCount = collection_clamp_int(
        array_key_exists('min_per_count', $request) ? $request['min_per_count'] : $saved['min_per_count'],
        0, 20, 0
    );
    $slotBudget = collection_clamp_int(
        array_key_exists('slot_budget', $request) ? $request['slot_budget'] : $saved['slot_budget'],
        0, 500, 0
    );
    $maxCount = collection_clamp_int(
        array_key_exists('max_count', $request) ? $request['max_count'] : $saved['max_count'],
        2, 20, 12
    );

    return [
        'by' => $by,
        'then' => $then,
        'tags' => $tags,
        'shelf' => $shelf,
        'order' => $order,
        'play_since' => $playSince,
        'include_to_get_rid_of' => $includeRid,
        'target_mode' => $targetMode,
        'min_per_count' => $minPerCount,
        'slot_budget' => $slotBudget,
        'max_count' => $maxCount,
    ];
}

/**
 * Map raw multiplayer (>=2 participant) play counts into buckets 2..$max_count.
 * Counts above $max_count roll into $max_count; counts < 2 are ignored.
 *
 * Returns ['total' => int, 'counts' => [n => int], 'shares' => [n => float]].
 */
function collection_play_shares(array $plays_by_player_count, int $max_count = 12): array
{
    $max_count = max(2, min(20, $max_count));
    $counts = [];
    for ($n = 2; $n <= $max_count; $n++) {
        $counts[$n] = 0;
    }

    foreach ($plays_by_player_count as $playerCount => $uses) {
        $p = (int) $playerCount;
        $u = max(0, (int) $uses);
        if ($p < 2 || $u === 0) {
            continue;
        }
        $bucket = min($p, $max_count);
        $counts[$bucket] += $u;
    }

    $total = array_sum($counts);
    $shares = [];
    foreach ($counts as $n => $u) {
        $shares[$n] = $total > 0 ? ($u / $total) : 0.0;
    }

    return [
        'total' => $total,
        'counts' => $counts,
        'shares' => $shares,
    ];
}

/**
 * Compute per-player-count slot targets for 2..$max_count under $mode.
 * Every target is a minimum floor, never a maximum cap.
 */
function collection_plan_targets(
    string $mode,
    int $min_per_count,
    int $slot_budget,
    array $play_shares,
    int $max_count = 12
): array {
    $max_count = max(2, min(20, $max_count));
    $bucketCount = $max_count - 1;

    if ($mode === 'none') {
        return [];
    }

    if ($mode === 'flat_min') {
        $floor = max(1, $min_per_count);
        $targets = [];
        for ($n = 2; $n <= $max_count; $n++) {
            $targets[$n] = $floor;
        }
        return $targets;
    }

    // Build weights from multiplayer play counts, falling back to uniform when none are logged.
    $weights = [];
    for ($n = 2; $n <= $max_count; $n++) {
        $weights[$n] = max(0, (int) ($play_shares['counts'][$n] ?? 0));
    }
    if (array_sum($weights) === 0) {
        for ($n = 2; $n <= $max_count; $n++) {
            $weights[$n] = 1;
        }
    }

    if ($mode === 'proportional_topup') {
        $budget = $slot_budget > 0 ? $slot_budget : 45;
        $base = collection_hamilton_apportion($weights, max($bucketCount, $budget), 1);
        $floor = max(0, $min_per_count);
        if ($floor > 1) {
            foreach ($base as $n => $val) {
                if ($val < $floor) {
                    $base[$n] = $floor;
                }
            }
        }
        return $base;
    }

    if ($mode === 'proportional_scaled') {
        $floor = max(1, $min_per_count);
        $defaultBudget = max($floor * $bucketCount, $floor >= 3 ? 75 : 45);
        $budget = $slot_budget > 0 ? $slot_budget : $defaultBudget;
        $budget = max($budget, $floor * $bucketCount);
        return collection_hamilton_apportion($weights, $budget, $floor);
    }

    return [];
}

/**
 * Compute the full view model for a curated collection or live Kept shelf.
 *
 * $collection: ['name', 'items', 'is_live_kept' => bool, optional target fields]
 * $kept_games: owner's kept game items (for Pareto play denominator & cull diff)
 * $play_summary: ['by_player_count' => [p => n], 'by_item' => [artifact_id => n]]
 */
function collection_plan(array $collection, array $kept_games, array $play_summary, array $view = []): array
{
    $view = collection_plan_view($view, $collection);
    $maxCount = $view['max_count'];
    $targetMode = $view['target_mode'];
    $minPerCount = $view['min_per_count'];
    $slotBudget = $view['slot_budget'];

    $allItems = collection_sorted_by_title($collection['items'] ?? []);
    $byItem = $play_summary['by_item'] ?? [];
    $items = [];
    $occasionItems = [];
    $inCollectionIds = [];
    foreach ($allItems as $item) {
        $item['plays_in_window'] = (int) ($byItem[$item['id']] ?? 0);
        $item['shelf'] = (string) ($item['shelf'] ?? '');
        $item['buy_links'] = (string) ($item['buy_links'] ?? '');
        $inCollectionIds[$item['id']] = true;
        if ($item['shelf'] === 'occasion') {
            $item['links'] = collection_parse_buy_links($item['buy_links']);
            $occasionItems[] = $item;
        } else {
            $items[] = $item;
        }
    }

    $playShares = collection_play_shares($play_summary['by_player_count'] ?? [], $maxCount);
    $targets = collection_plan_targets($targetMode, $minPerCount, $slotBudget, $playShares, $maxCount);

    // Count actual sweet-spot appearances in 2..$maxCount (multi-SS games count in each).
    $actual = [];
    for ($n = 2; $n <= $maxCount; $n++) {
        $actual[$n] = 0;
    }
    foreach ($items as $item) {
        foreach (item_sweet_spot_counts($item) as $n) {
            if ($n >= 2 && $n <= $maxCount) {
                $actual[$n]++;
            }
        }
    }
    $totalSlots = array_sum($actual);

    $coverage = [];
    $shortCount = 0;
    for ($n = 2; $n <= $maxCount; $n++) {
        $target = $targets[$n] ?? null;
        if ($target === null) {
            $status = 'none';
        } elseif ($actual[$n] < $target) {
            $status = 'short';
            $shortCount++;
        } elseif ($actual[$n] === $target) {
            $status = 'met';
        } else {
            $status = 'above';
        }
        $coverage[] = [
            'players' => $n,
            'label' => $n . ' players',
            'actual' => $actual[$n],
            'target' => $target,
            'status' => $status,
            'slot_share' => $totalSlots > 0 ? round(100.0 * $actual[$n] / $totalSlots, 1) : 0.0,
            'play_count' => $playShares['counts'][$n],
            'play_share' => round(100.0 * $playShares['shares'][$n], 1),
        ];
    }

    // Pareto stats across active kept games and shelf tiers (occasion-buys stay separate).
    $keptBoxes = 0;
    $toAcquireItems = [];
    $secondaryBoxes = 0;
    $frontBoxes = 0;
    $benchBoxes = 0;
    $exceptionBoxes = 0;
    $playsCovered = 0;
    foreach ($items as $item) {
        if (!empty($item['is_kept'])) {
            $keptBoxes++;
            $playsCovered += $item['plays_in_window'];
        } else {
            $toAcquireItems[] = $item;
        }
        if (!empty($item['is_in_secondary_collection'])) {
            $secondaryBoxes++;
        }
        if ($item['shelf'] === 'front') {
            $frontBoxes++;
        } elseif ($item['shelf'] === 'bench') {
            $benchBoxes++;
        } elseif ($item['shelf'] === 'exception') {
            $exceptionBoxes++;
        }
    }

    $totalKeptPlays = 0;
    foreach ($kept_games as $game) {
        $totalKeptPlays += (int) ($byItem[$game['id']] ?? 0);
    }

    $pareto = [
        'total_boxes' => count($items),
        'kept_boxes' => $keptBoxes,
        'to_acquire_boxes' => count($toAcquireItems),
        'secondary_boxes' => $secondaryBoxes,
        'front_boxes' => $frontBoxes,
        'bench_boxes' => $benchBoxes,
        'exception_boxes' => $exceptionBoxes,
        'occasion_boxes' => count($occasionItems),
        'has_shelves' => ($frontBoxes + $benchBoxes + $exceptionBoxes) > 0,
        'total_slots' => $totalSlots,
        'short_counts' => $shortCount,
        'plays_covered' => $playsCovered,
        'total_kept_plays' => $totalKeptPlays,
        'play_coverage_pct' => $totalKeptPlays > 0 ? round(100.0 * $playsCovered / $totalKeptPlays, 1) : 0.0,
        'plays_per_kept_box' => $keptBoxes > 0 ? round($playsCovered / $keptBoxes, 2) : 0.0,
    ];

    $contextMatrix = collection_context_matrix($items, $play_summary['by_player_count'] ?? []);

    $toAcquireText = implode('', array_map(function (array $item): string {
        return '- [ ] ' . collection_item_line($item) . "\n";
    }, $toAcquireItems));

    $occasionText = implode('', array_map(function (array $item): string {
        $line = '- [ ] ' . collection_item_line($item) . "\n";
        foreach ($item['links'] ?? [] as $link) {
            $line .= '  - ' . $link['label'] . ': ' . $link['url'] . "\n";
        }
        return $line;
    }, $occasionItems));

    // Kept games outside this collection (empty on the live Kept view).
    $cullCandidates = [];
    if (empty($collection['is_live_kept'])) {
        foreach ($kept_games as $game) {
            if (isset($inCollectionIds[$game['id']])) {
                continue;
            }
            $game['plays_in_window'] = (int) ($byItem[$game['id']] ?? 0);
            $cullCandidates[] = $game;
        }
        usort($cullCandidates, function (array $a, array $b): int {
            $playCmp = $b['plays_in_window'] <=> $a['plays_in_window'];
            if ($playCmp !== 0) {
                return $playCmp;
            }
            $dateA = (string) ($a['last_use'] ?? '');
            $dateB = (string) ($b['last_use'] ?? '');
            if ($dateA !== $dateB) {
                return $dateB <=> $dateA;
            }
            return strcasecmp((string) $a['Title'], (string) $b['Title']) ?: ((int) $a['id'] <=> (int) $b['id']);
        });
    }

    $displayItems = $items;
    if ($view['shelf'] !== '') {
        $displayItems = array_values(array_filter($items, function (array $item) use ($view): bool {
            return $view['shelf'] === 'unassigned'
                ? $item['shelf'] === ''
                : $item['shelf'] === $view['shelf'];
        }));
    }

    $groupView = [
        'by' => $view['by'],
        'then' => $view['then'] === $view['by'] ? 'none' : $view['then'],
        'order' => $view['order'],
        'tags' => collection_chosen_tags($view['tags']),
    ];
    $groups = collection_build_groups($displayItems, $groupView);

    return [
        'view' => $view,
        'target_label' => collection_target_label($targetMode, $minPerCount, $slotBudget, $maxCount),
        'groups' => $groups,
        'active_count' => count($items),
        'filtered_count' => count($displayItems),
        'coverage' => $coverage,
        'context_matrix' => $contextMatrix,
        'play_shares' => $playShares,
        'pareto' => $pareto,
        'to_acquire' => [
            'items' => $toAcquireItems,
            'text' => $toAcquireText,
        ],
        'occasion_buys' => [
            'items' => $occasionItems,
            'text' => $occasionText,
        ],
        'cull_candidates' => $cullCandidates,
        'text' => collection_plan_text($groups),
    ];
}

/** Internal. Iterative floor-k Hamilton (largest-remainder) apportionment. */
function collection_hamilton_apportion(array $weights, int $total_slots, int $floor): array
{
    $floor = max(0, $floor);
    $fixed = [];
    $remaining = $weights;
    $remainingSlots = $total_slots;

    while ($remaining !== []) {
        $weightSum = array_sum($remaining);
        if ($weightSum <= 0) {
            foreach (array_keys($remaining) as $key) {
                $remaining[$key] = 1;
            }
            $weightSum = count($remaining);
        }

        $under = [];
        foreach ($remaining as $key => $weight) {
            if (($remainingSlots * $weight / $weightSum) < $floor) {
                $under[] = $key;
            }
        }
        if ($under === []) {
            break;
        }
        foreach ($under as $key) {
            $fixed[$key] = $floor;
            $remainingSlots -= $floor;
            unset($remaining[$key]);
        }
    }

    $alloc = $fixed;
    if ($remaining !== []) {
        $weightSum = array_sum($remaining);
        $exact = [];
        $remainders = [];
        foreach ($remaining as $key => $weight) {
            $quota = $remainingSlots * $weight / $weightSum;
            $lower = (int) floor($quota);
            $alloc[$key] = $lower;
            $exact[$key] = $quota;
            $remainders[$key] = $quota - $lower;
        }

        $leftover = $total_slots - array_sum($alloc);
        $keys = array_keys($remaining);
        usort($keys, function ($a, $b) use ($remainders, $weights): int {
            $remCmp = $remainders[$b] <=> $remainders[$a];
            if (abs($remainders[$b] - $remainders[$a]) > 1e-12 && $remCmp !== 0) {
                return $remCmp;
            }
            $weightCmp = $weights[$b] <=> $weights[$a];
            if ($weightCmp !== 0) {
                return $weightCmp;
            }
            return $a <=> $b;
        });
        for ($i = 0; $i < $leftover && $i < count($keys); $i++) {
            $alloc[$keys[$i]]++;
        }
    }

    ksort($alloc, SORT_NUMERIC);
    return $alloc;
}

/** Internal. Human-readable label for a collection's target rule. */
function collection_target_label(string $mode, int $min_per_count, int $slot_budget, int $max_count): string
{
    if ($mode === 'flat_min') {
        $floor = max(1, $min_per_count);
        return "At least {$floor} per count (2p–{$max_count}p)";
    }
    if ($mode === 'proportional_topup') {
        $budget = $slot_budget > 0 ? $slot_budget : 45;
        $floor = max(0, $min_per_count);
        return $floor > 1
            ? "Play-proportional ({$budget} slots) + ≥{$floor} floor (2p–{$max_count}p)"
            : "Play-proportional ({$budget} slots, floor ≥1, 2p–{$max_count}p)";
    }
    if ($mode === 'proportional_scaled') {
        $floor = max(1, $min_per_count);
        $bucketCount = $max_count - 1;
        $defaultBudget = max($floor * $bucketCount, $floor >= 3 ? 75 : 45);
        $budget = max($floor * $bucketCount, $slot_budget > 0 ? $slot_budget : $defaultBudget);
        return "Play-proportional scaled ({$budget} slots, floor ≥{$floor}, 2p–{$max_count}p)";
    }
    return 'No target';
}

/** Internal. Build nested groups (by, then). */
function collection_build_groups(array $items, array $view): array
{
    $groups = [];
    foreach (collection_split_items($items, $view['by'], $view, false) as $group) {
        $group['groups'] = $view['then'] === 'none' ? [] : array_map(function (array $sub): array {
            return $sub + ['groups' => []];
        }, collection_split_items($group['items'], $view['then'], $view, true));
        $groups[] = $group;
    }
    return $groups;
}

/** Internal. Collapse collection items and >=2p play history into the 5 table bands by role. */
function collection_context_matrix(array $items, array $plays_by_player_count): array
{
    $bands = collection_plan_table_bands();
    $bandPlays = array_fill(0, count($bands), 0);
    $totalPlays = 0;
    foreach ($plays_by_player_count as $playerCount => $uses) {
        $p = (int) $playerCount;
        $u = max(0, (int) $uses);
        if ($p < 2 || $u === 0) {
            continue;
        }
        $totalPlays += $u;
        foreach ($bands as $i => $band) {
            if ($p >= $band['min'] && ($band['max'] === null || $p <= $band['max'])) {
                $bandPlays[$i] += $u;
                break;
            }
        }
    }

    $rows = [];
    foreach ($bands as $i => $band) {
        $total = 0;
        $front = 0;
        $casual = 0;
        $main = 0;
        $other = 0;
        foreach ($items as $item) {
            $matches = false;
            foreach (item_sweet_spot_counts($item) as $n) {
                if ($n >= $band['min'] && ($band['max'] === null || $n <= $band['max'])) {
                    $matches = true;
                    break;
                }
            }
            if (!$matches) {
                continue;
            }
            $total++;
            if (($item['shelf'] ?? '') === 'front') {
                $front++;
            }
            $tagsLower = array_map(fn ($t): string => mb_strtolower(trim((string) $t)), (array) ($item['tags'] ?? []));
            $hasCasual = in_array('casual', $tagsLower, true);
            $hasMain = in_array('main', $tagsLower, true);
            if ($hasCasual) {
                $casual++;
            }
            if ($hasMain) {
                $main++;
            }
            if (!$hasCasual && !$hasMain) {
                $other++;
            }
        }
        $rows[] = [
            'key' => $band['key'],
            'label' => $band['label'],
            'total' => $total,
            'front' => $front,
            'casual' => $casual,
            'main' => $main,
            'other' => $other,
            'play_count' => $bandPlays[$i],
            'play_share' => $totalPlays > 0 ? round(100.0 * $bandPlays[$i] / $totalPlays, 1) : 0.0,
        ];
    }
    return $rows;
}

/** Internal. Split items in title order into groups by one dimension. */
function collection_split_items(array $items, string $by, array $view, bool $is_sub): array
{
    if ($by === 'none') {
        return [['label' => '', 'items' => $items]];
    }
    $groups = [];
    $missing = [];
    foreach ($items as $item) {
        $keys = collection_item_keys($item, $by, $view['tags']);
        if ($keys === []) {
            $missing[] = $item;
        }
        foreach ($keys as $sort => $label) {
            if (!isset($groups[$sort])) {
                $groups[$sort] = ['label' => $label, 'items' => []];
            }
            $groups[$sort]['items'][] = $item;
        }
    }
    if (($by === 'players' || $by === 'band') && $view['order'] === 'desc') {
        krsort($groups, SORT_NUMERIC);
    } elseif ($by === 'players' || $by === 'band' || $by === 'shelf') {
        ksort($groups, SORT_NUMERIC);
    } else {
        ksort($groups, SORT_STRING);
    }
    $groups = array_values($groups);
    if ($missing !== [] && $is_sub && $by !== 'players' && $by !== 'band') {
        array_unshift($groups, ['label' => '', 'items' => $missing]);
    } elseif ($missing !== []) {
        $label = $is_sub ? '' : (($by === 'players' || $by === 'band') ? 'No sweet spot' : ($by === 'shelf' ? 'Unassigned' : 'Untagged'));
        $groups[] = ['label' => $label, 'items' => $missing];
    }
    return $groups;
}

/** Internal. Keys one item belongs to by $by. */
function collection_item_keys(array $item, string $by, array $chosen_tags): array
{
    if ($by === 'players') {
        $keys = [];
        foreach (item_sweet_spot_counts($item) as $n) {
            $keys[$n] = $n . ($n === 1 ? ' player' : ' players');
        }
        return $keys;
    }
    if ($by === 'band') {
        $keys = [];
        $counts = item_sweet_spot_counts($item);
        foreach (collection_plan_table_bands() as $i => $band) {
            foreach ($counts as $n) {
                if ($n >= $band['min'] && ($band['max'] === null || $n <= $band['max'])) {
                    $keys[$i] = $band['label'];
                    break;
                }
            }
        }
        return $keys;
    }
    if ($by === 'shelf') {
        $shelf = (string) ($item['shelf'] ?? '');
        $order = ['front' => 0, 'bench' => 1, 'exception' => 2];
        $labels = collection_plan_shelves();
        return isset($order[$shelf]) ? [$order[$shelf] => $labels[$shelf]] : [];
    }
    $keys = [];
    foreach ((array) ($item['tags'] ?? []) as $value) {
        $value = trim((string) $value);
        if ($value === '') {
            continue;
        }
        $lower = mb_strtolower($value);
        if ($chosen_tags !== []) {
            $pos = array_search($lower, $chosen_tags, true);
            if ($pos === false) {
                continue;
            }
            $key = sprintf('k%04d', $pos);
        } else {
            $key = 'k' . $lower;
        }
        if (!isset($keys[$key])) {
            $keys[$key] = $value;
        }
    }
    return $keys;
}

/** Internal. Plain-text Markdown export of grouped collection items. */
function collection_plan_text(array $groups): string
{
    $blocks = [];
    foreach ($groups as $group) {
        $lines = [];
        if ($group['label'] !== '') {
            $lines[] = '# ' . $group['label'];
        }
        if ($group['groups'] === []) {
            $lines = array_merge($lines, collection_item_bullets($group['items']));
        }
        foreach ($group['groups'] as $sub) {
            if ($sub['label'] !== '') {
                $lines[] = '## ' . $sub['label'];
            }
            $lines = array_merge($lines, collection_item_bullets($sub['items']));
        }
        $blocks[] = implode("\n", $lines) . "\n";
    }
    return implode("\n", $blocks);
}

/** Internal. Bullet lines for a plain-text list. */
function collection_item_bullets(array $items): array
{
    return array_map(function (array $item): string {
        return '- ' . collection_item_line($item);
    }, $items);
}

/** Internal. One item line: "Title, 2–4 (3), 10 yrs, 45 min, note, not kept". */
function collection_item_line(array $item): string
{
    $title = (string) ($item['Title'] ?? '');
    $parts = [$title, substr(item_copy_text($item), strlen($title))];
    $time = item_play_time($item);
    if ($time !== '') {
        $parts[] = ', ' . $time;
    }
    $shelf = (string) ($item['shelf'] ?? '');
    $shelves = collection_plan_shelves();
    if ($shelf !== '' && isset($shelves[$shelf])) {
        $parts[] = ', ' . $shelves[$shelf];
    }
    $note = trim((string) ($item['note'] ?? ''));
    if ($note !== '') {
        $parts[] = ', ' . $note;
    }
    if (array_key_exists('is_kept', $item) && !$item['is_kept']) {
        $parts[] = ', not kept';
    }
    return implode('', $parts);
}

/** Internal. Sort items by title, ties by id. */
function collection_sorted_by_title(array $items): array
{
    usort($items, function (array $a, array $b): int {
        return strcasecmp((string) $a['Title'], (string) $b['Title']) ?: ((int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));
    });
    return $items;
}

/** Internal. Normalize comma-separated tag list. */
function collection_chosen_tags($tags): array
{
    $chosen = [];
    foreach (is_array($tags) ? $tags : explode(',', (string) $tags) as $tag) {
        $tag = mb_strtolower(trim((string) $tag));
        if ($tag !== '' && !in_array($tag, $chosen, true)) {
            $chosen[] = $tag;
        }
    }
    return $chosen;
}

/** Internal. Validate YYYY-MM-DD date string or return ''. */
function collection_normalize_date(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    if (!$dt || $dt->format('Y-m-d') !== $raw) {
        return '';
    }
    return $raw;
}

/** Internal. Clamp integer-like input safely. */
function collection_clamp_int($value, int $min, int $max, int $default): int
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return $default;
    }
    if (is_int($value) || (is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value))) {
        return max($min, min($max, (int) $value));
    }
    return $default;
}
