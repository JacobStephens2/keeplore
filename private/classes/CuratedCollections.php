<?php

require_once dirname(__DIR__) . '/app_day.php';
require_once dirname(__DIR__) . '/collection_plan.php';
require_once dirname(__DIR__) . '/item_facts.php';
require_once dirname(__DIR__) . '/item_types.php';
require_once dirname(__DIR__) . '/kept_status.php';
require_once __DIR__ . '/EventPlans.php';
require_once __DIR__ . '/Items.php';

/**
 * The owner's curated collections (`curated_collections` and
 * `curated_collection_items`), separate from Events and from the legacy
 * imported `collections` / `collectiontitles` survey tables.
 *
 * Every read and write is scoped to the owner. Another owner's collection
 * or event reads as absent and throws OutOfBoundsException on change; bad
 * input throws InvalidArgumentException.
 */
final class CuratedCollections
{
    private Items $items;
    private EventPlans $events;

    public function __construct(private mysqli $db, private int $userId)
    {
        $this->items = new Items($db, $userId);
        $this->events = new EventPlans($db, $userId);
    }

    /** Every saved collection owned by this user, with active item/kept/to-acquire and occasion-buy counts. */
    public function all(): array
    {
        $rows = $this->rows(
            "SELECT c.id, c.name, c.notes, c.target_mode, c.min_per_count, c.slot_budget,
                c.max_count, c.play_since, c.custom_targets,
                COALESCE(SUM(CASE WHEN g.id IS NOT NULL AND ci.shelf <> 'occasion' THEN 1 ELSE 0 END), 0) AS item_count,
                COALESCE(SUM(CASE WHEN g.id IS NOT NULL AND ci.shelf <> 'occasion' AND COALESCE(g.is_kept, 0) = 1 THEN 1 ELSE 0 END), 0) AS kept_count,
                COALESCE(SUM(CASE WHEN g.id IS NOT NULL AND ci.shelf <> 'occasion' AND COALESCE(g.is_kept, 0) <> 1 THEN 1 ELSE 0 END), 0) AS to_acquire_count,
                COALESCE(SUM(CASE WHEN g.id IS NOT NULL AND ci.shelf = 'occasion' THEN 1 ELSE 0 END), 0) AS occasion_count
             FROM curated_collections c
             LEFT JOIN curated_collection_items ci ON ci.collection_id = c.id
             LEFT JOIN games g ON g.id = ci.artifact_id AND g.user_id = c.user_id
             WHERE c.user_id = ?
             GROUP BY c.id, c.name, c.notes, c.target_mode, c.min_per_count, c.slot_budget,
                c.max_count, c.play_since, c.custom_targets
             ORDER BY c.name ASC, c.id ASC",
            'i', [$this->userId]
        );
        foreach ($rows as &$row) {
            $row = $this->normalizeHeader($row);
            $row['item_count'] = (int) $row['item_count'];
            $row['kept_count'] = (int) $row['kept_count'];
            $row['to_acquire_count'] = (int) $row['to_acquire_count'];
            $row['occasion_count'] = (int) $row['occasion_count'];
        }
        return $rows;
    }

    /** One saved collection with its items enriched through Items, or null if absent/unowned. */
    public function find(int $id): ?array
    {
        $row = $this->header($id);
        if ($row === null) {
            return null;
        }
        $planned = $this->storedItems($id);
        $items = $planned === [] ? [] : array_map(
            fn (array $item): array => $this->enrichedItem(
                $item,
                $planned[$item['id']]['note'] ?? '',
                $planned[$item['id']]['shelf'] ?? '',
                (string) ($planned[$item['id']]['buy_links'] ?? '')
            ),
            $this->items->list(['ids' => array_keys($planned)])
        );
        $row['items'] = $items;
        $row['is_live_kept'] = false;
        return $row;
    }

    /** A saved collection, its Add games choices and its comparison with Kept games. */
    public function page(int $id, array $request, array $remembered): ?array
    {
        $collection = $this->header($id);
        if ($collection === null) {
            return null;
        }
        $view = collection_plan_view($request, array_merge($remembered, $collection));
        $membership = $this->storedItems($id);
        $collection['is_live_kept'] = false;
        $collection['items'] = [];
        $keptGames = $this->keptGames(false);
        $keptById = array_column($keptGames, null, 'id');
        $missingIds = array_values(array_diff(array_keys($membership), array_keys($keptById)));
        $extraById = $missingIds === [] ? [] : array_column($this->items->list(['ids' => $missingIds]), null, 'id');
        foreach ($membership as $artifactId => $meta) {
            $item = $keptById[$artifactId] ?? $extraById[$artifactId] ?? null;
            if ($item !== null) {
                $collection['items'][] = $this->enrichedItem($item, $meta['note'], $meta['shelf'], (string) ($meta['buy_links'] ?? ''));
            }
        }
        $collection['items'] = collection_sorted_by_title($collection['items']);
        $toAdd = $this->itemsToAddRows($id);

        return $this->plannedPage($collection, $keptGames, $view) + [
            'remember' => array_intersect_key($view, array_flip(['by', 'then', 'tags', 'shelf', 'order', 'play_since'])),
            'items_to_add' => $toAdd,
        ];
    }

    /** Compare the live shelf against exactly the games displayed on it. */
    public function keptPage(array $request, array $remembered): array
    {
        $view = collection_plan_view($request, $remembered);
        $items = array_map(
            fn (array $item): array => $this->enrichedItem($item, ''),
            $this->keptGames($view['include_to_get_rid_of'])
        );
        $collection = [
            'id' => null,
            'name' => 'My Kept Collection',
            'notes' => 'Live view of your kept game items compared against your recorded multiplayer plays.',
            'target_mode' => 'none',
            'min_per_count' => 0,
            'slot_budget' => 0,
            'max_count' => 12,
            'play_since' => '',
            'items' => $items,
            'is_live_kept' => true,
        ];
        return $this->plannedPage($collection, $items, $view) + [
            'remember' => $view,
            'target_modes' => collection_plan_target_modes(),
        ];
    }

    private function plannedPage(array $collection, array $keptGames, array $view): array
    {
        $plays = $this->playSummary($view['play_since']);
        return [
            'collection' => $collection,
            'plan' => collection_plan($collection, $keptGames, $plays, $view),
            'dimensions' => collection_plan_dimensions(),
            'by_tag' => $view['by'] === 'tag' || $view['then'] === 'tag',
        ];
    }

    /** The owner's kept items whose type counts as a game (per item_type_is_game). */
    public function keptGames(bool $includeToGetRidOf = false): array
    {
        $gameTypeIds = $this->keptGameTypeIds();
        if ($gameTypeIds === []) {
            return [];
        }
        $filters = ['kept' => true, 'type_ids' => $gameTypeIds];
        if (!$includeToGetRidOf) {
            $filters['to_get_rid_of'] = false;
        }
        return array_values(array_filter(
            $this->items->list($filters),
            fn (array $item): bool => $this->isKeptGame($item, $includeToGetRidOf)
        ));
    }

    private function keptGameTypeIds(): array
    {
        $rows = $this->rows(
            'SELECT DISTINCT t.id, t.objectType
             FROM games g
             JOIN types t ON t.id = g.type_id
             WHERE g.user_id = ? AND COALESCE(g.is_kept, 0) = 1',
            'i', [$this->userId]
        );
        $ids = [];
        foreach ($rows as $row) {
            if (item_type_is_game($row['objectType'] ?? '')) {
                $ids[] = (string) $row['id'];
            }
        }
        return $ids;
    }

    /** Lightweight picker query for items not yet in a collection (skips use/tag joins). */
    private function itemsToAddRows(int $collectionId): array
    {
        $rows = $this->rows(
            'SELECT g.id, g.Title, g.MnP, g.MxP, g.SS, g.MnT, g.MxT, g.Age, g.is_kept,
                t.objectType AS type_name
             FROM games g
             LEFT JOIN types t ON t.id = g.type_id
             LEFT JOIN curated_collection_items ci ON ci.collection_id = ? AND ci.artifact_id = g.id
             WHERE g.user_id = ? AND ci.artifact_id IS NULL
             ORDER BY g.Title, g.id',
            'ii', [$collectionId, $this->userId]
        );
        return array_map(fn (array $item): array => [
            'id' => (int) $item['id'],
            'Title' => $item['Title'],
            'facts' => item_play_facts($item, false),
            'is_kept' => artifact_is_kept($item),
            'is_game' => item_type_is_game($item['type_name'] ?? ''),
        ], $rows);
    }

    private function isKeptGame(array $item, bool $includeToGetRidOf): bool
    {
        return artifact_is_kept($item)
            && ($includeToGetRidOf || (int) $item['to_get_rid_of'] !== 1)
            && item_type_is_game($item['type_name'] ?? '');
    }

    /** Creates or updates a saved collection. Returns its id. */
    public function save(array $input, ?int $id = null): int
    {
        $data = $this->validateHeader($input);
        $hasCustomTargets = array_key_exists('custom_targets', $input);
        $customTargetsJson = $hasCustomTargets
            ? collection_validate_custom_targets($input['custom_targets'])
            : null;
        if ($id === null) {
            $this->statement(
                'INSERT INTO curated_collections
                    (user_id, name, notes, target_mode, min_per_count, slot_budget, max_count, play_since, custom_targets)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'isssiiiss',
                [
                    $this->userId,
                    $data['name'],
                    $data['notes'],
                    $data['target_mode'],
                    $data['min_per_count'],
                    $data['slot_budget'],
                    $data['max_count'],
                    $data['play_since'],
                    $customTargetsJson,
                ]
            )->close();
            return (int) $this->db->insert_id;
        }

        $this->requireCollection($id);
        if ($hasCustomTargets) {
            $this->statement(
                'UPDATE curated_collections
                 SET name = ?, notes = ?, target_mode = ?, min_per_count = ?,
                     slot_budget = ?, max_count = ?, play_since = ?, custom_targets = ?
                 WHERE id = ? AND user_id = ?',
                'sssiiissii',
                [
                    $data['name'],
                    $data['notes'],
                    $data['target_mode'],
                    $data['min_per_count'],
                    $data['slot_budget'],
                    $data['max_count'],
                    $data['play_since'],
                    $customTargetsJson,
                    $id,
                    $this->userId,
                ]
            )->close();
        } else {
            $this->statement(
                'UPDATE curated_collections
                 SET name = ?, notes = ?, target_mode = ?, min_per_count = ?,
                     slot_budget = ?, max_count = ?, play_since = ?
                 WHERE id = ? AND user_id = ?',
                'sssiiisii',
                [
                    $data['name'],
                    $data['notes'],
                    $data['target_mode'],
                    $data['min_per_count'],
                    $data['slot_budget'],
                    $data['max_count'],
                    $data['play_since'],
                    $id,
                    $this->userId,
                ]
            )->close();
        }
        return $id;
    }

    /** Save per-player-count custom target overrides (empty array clears all overrides). */
    public function saveCustomTargets(int $collectionId, array $targets, ?string $targetMode = null): void
    {
        $this->requireCollection($collectionId);
        $json = collection_validate_custom_targets($targets);
        if ($targetMode !== null) {
            $modes = collection_plan_target_modes();
            if (!isset($modes[$targetMode])) {
                throw new InvalidArgumentException('Choose a valid target mode.');
            }
            $this->statement(
                'UPDATE curated_collections SET custom_targets = ?, target_mode = ? WHERE id = ? AND user_id = ?',
                'ssii', [$json, $targetMode, $collectionId, $this->userId]
            )->close();
            return;
        }
        $this->statement(
            'UPDATE curated_collections SET custom_targets = ? WHERE id = ? AND user_id = ?',
            'sii', [$json, $collectionId, $this->userId]
        )->close();
    }

    /** Deletes one saved collection owned by this user. */
    public function delete(int $id): void
    {
        $this->requireCollection($id);
        $this->statement('DELETE FROM curated_collections WHERE id = ? AND user_id = ?', 'ii', [$id, $this->userId])->close();
    }

    /** Adds owner's items to the collection, ignoring duplicates. Returns count added. */
    public function addItems(int $collectionId, array $itemIds): int
    {
        $this->requireCollection($collectionId);
        $itemIds = $this->distinctIds($itemIds);
        if ($itemIds === []) {
            return 0;
        }
        if (count($this->items->list(['ids' => $itemIds])) !== count($itemIds)) {
            throw new InvalidArgumentException('Choose items from your own items in Keeplore.');
        }
        return $this->insertItems($collectionId, array_fill_keys($itemIds, ''));
    }

    /** Add or update an item as an Occasion-buy (shelf='occasion') with optional note and buy links. */
    public function saveOccasionBuy(int $collectionId, int $itemId, string $note = '', string $buyLinks = ''): void
    {
        $this->requireCollection($collectionId);
        if ($itemId <= 0 || count($this->items->list(['ids' => [$itemId]])) !== 1) {
            throw new InvalidArgumentException('Choose an item from your own items in Keeplore.');
        }
        $note = trim($note);
        if (mb_strlen($note) > 255) {
            throw new InvalidArgumentException('Keep the note to 255 characters or fewer.');
        }
        $normalizedLinks = collection_validate_buy_links($buyLinks);
        $linksDb = $normalizedLinks === '' ? null : $normalizedLinks;

        $this->statement(
            "INSERT INTO curated_collection_items (collection_id, artifact_id, shelf, note, buy_links)
             VALUES (?, ?, 'occasion', ?, ?)
             ON DUPLICATE KEY UPDATE shelf = 'occasion', note = VALUES(note), buy_links = VALUES(buy_links)",
            'iiss', [$collectionId, $itemId, $note, $linksDb]
        )->close();
    }

    /** Updates per-item note (<=255 chars), shelf tier, and/or buy links on a collection item. */
    public function updateItem(int $collectionId, int $itemId, array $changes): void
    {
        $this->requireCollection($collectionId);
        $sets = [];
        $types = '';
        $params = [];
        if (array_key_exists('note', $changes)) {
            $note = trim((string) $changes['note']);
            if (mb_strlen($note) > 255) {
                throw new InvalidArgumentException('Keep the note to 255 characters or fewer.');
            }
            $sets[] = 'note = ?';
            $types .= 's';
            $params[] = $note;
        }
        if (array_key_exists('shelf', $changes)) {
            $shelf = trim((string) $changes['shelf']);
            if (!array_key_exists($shelf, collection_plan_shelves())) {
                throw new InvalidArgumentException('Choose a valid shelf tier.');
            }
            $sets[] = 'shelf = ?';
            $types .= 's';
            $params[] = $shelf;
        }
        if (array_key_exists('buy_links', $changes)) {
            $normalizedLinks = collection_validate_buy_links((string) $changes['buy_links']);
            $sets[] = 'buy_links = ?';
            $types .= 's';
            $params[] = $normalizedLinks === '' ? null : $normalizedLinks;
        }
        if ($sets === []) {
            return;
        }
        $types .= 'ii';
        $params[] = $collectionId;
        $params[] = $itemId;
        $this->statement(
            'UPDATE curated_collection_items SET ' . implode(', ', $sets) . ' WHERE collection_id = ? AND artifact_id = ?',
            $types, $params
        )->close();
    }

    /** Removes one item from a collection. */
    public function removeItem(int $collectionId, int $itemId): void
    {
        $this->requireCollection($collectionId);
        $this->statement(
            'DELETE FROM curated_collection_items WHERE collection_id = ? AND artifact_id = ?',
            'ii', [$collectionId, $itemId]
        )->close();
    }

    /** Copies an owner's Event (name, notes, items, and per-item notes) into a new Collection. */
    public function copyFromEvent(int $eventId, ?string $name = null): int
    {
        $event = $this->events->find($eventId);
        if ($event === null) {
            throw new OutOfBoundsException('Event not found.');
        }
        $targetName = trim((string) ($name ?? ''));
        if ($targetName === '') {
            $targetName = $event['name'];
        }
        $itemsWithNotes = [];
        foreach ($event['items'] as $item) {
            $itemsWithNotes[(int) $item['id']] = trim((string) ($item['note'] ?? ''));
        }

        return $this->transaction(function () use ($targetName, $event, $itemsWithNotes): int {
            $id = $this->save([
                'name' => $targetName,
                'notes' => $event['notes'],
                'target_mode' => 'none',
            ]);
            $this->insertItems($id, $itemsWithNotes);
            return $id;
        });
    }

    /** Saves the owner's current kept games as a new collection snapshot. */
    public function snapshotKept(string $name, bool $includeToGetRidOf = false): int
    {
        $games = $this->keptGames($includeToGetRidOf);
        $itemsWithNotes = [];
        foreach ($games as $game) {
            $itemsWithNotes[(int) $game['id']] = '';
        }
        return $this->transaction(function () use ($name, $itemsWithNotes): int {
            $id = $this->save([
                'name' => $name,
                'notes' => 'Snapshot of kept games saved on ' . app_today() . '.',
                'target_mode' => 'none',
            ]);
            $this->insertItems($id, $itemsWithNotes);
            return $id;
        });
    }

    /** Owner's events available for one-click Copy from Event. */
    public function eventsToCopy(): array
    {
        return $this->events->all();
    }

    /**
     * Play summary for the owner's game items on or after $since (or all history
     * when blank):
     * - 'by_player_count': [participant_count => use_count] strictly for uses
     *   with >=2 recorded participants (avoids 1-player unlogged-co-player noise).
     * - 'by_item': [artifact_id => use_count] across all recorded uses in window.
     */
    private function playSummary(string $since): array
    {
        $dateSql = $since !== '' ? ' AND u.use_date >= ?' : '';
        $types = $since !== '' ? 'iis' : 'ii';
        $params = $since !== '' ? [$this->userId, $this->userId, $since] : [$this->userId, $this->userId];

        // Pre-aggregate uses_players once so MySQL avoids a Block Nested Loop scan per use row.
        $rows = $this->rows(
            "SELECT u.artifact_id, t.objectType AS type_name,
                COALESCE(up.participant_count, 0) AS participant_count
             FROM uses u
             JOIN games g ON g.id = u.artifact_id AND g.user_id = u.user_id
             LEFT JOIN types t ON t.id = g.type_id
             LEFT JOIN (
                 SELECT use_id, COUNT(DISTINCT player_id) AS participant_count
                 FROM uses_players
                 WHERE user_id = ?
                 GROUP BY use_id
             ) up ON up.use_id = u.id
             WHERE u.user_id = ?{$dateSql}",
            $types, $params
        );

        $byPlayerCount = [];
        $byItem = [];
        foreach ($rows as $row) {
            if (!item_type_is_game($row['type_name'] ?? '')) {
                continue;
            }
            $artifactId = (int) $row['artifact_id'];
            $byItem[$artifactId] = ($byItem[$artifactId] ?? 0) + 1;

            $participants = (int) $row['participant_count'];
            if ($participants >= 2) {
                $byPlayerCount[$participants] = ($byPlayerCount[$participants] ?? 0) + 1;
            }
        }
        ksort($byPlayerCount, SORT_NUMERIC);

        return [
            'by_player_count' => $byPlayerCount,
            'by_item' => $byItem,
        ];
    }

    private function header(int $id): ?array
    {
        $row = $this->rows(
            'SELECT id, name, notes, target_mode, min_per_count, slot_budget, max_count, play_since, custom_targets
             FROM curated_collections WHERE id = ? AND user_id = ?',
            'ii', [$id, $this->userId]
        )[0] ?? null;
        return $row === null ? null : $this->normalizeHeader($row);
    }

    private function normalizeHeader(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['notes'] = (string) ($row['notes'] ?? '');
        $row['target_mode'] = (string) ($row['target_mode'] ?? 'none');
        $row['min_per_count'] = (int) ($row['min_per_count'] ?? 0);
        $row['slot_budget'] = (int) ($row['slot_budget'] ?? 0);
        $row['max_count'] = max(2, min(20, (int) ($row['max_count'] ?? 12)));
        $row['play_since'] = (string) ($row['play_since'] ?? '');
        $row['custom_targets'] = collection_parse_custom_targets($row['custom_targets'] ?? null, $row['max_count']);
        return $row;
    }

    private function validateHeader(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 255) {
            throw new InvalidArgumentException('Name the collection in 255 characters or fewer.');
        }

        $notes = trim((string) ($input['notes'] ?? ''));
        $modes = collection_plan_target_modes();
        $targetMode = trim((string) ($input['target_mode'] ?? 'none'));
        if (!isset($modes[$targetMode])) {
            throw new InvalidArgumentException('Choose a valid target mode.');
        }

        $minPerCount = $this->optionalInt($input['min_per_count'] ?? 0, 0, 20, 'Minimum per count');
        $slotBudget = $this->optionalInt($input['slot_budget'] ?? 0, 0, 500, 'Slot budget');
        $maxCount = $this->optionalInt($input['max_count'] ?? 12, 2, 20, 'Maximum player count');
        $playSince = $this->optionalDate($input['play_since'] ?? '');

        return [
            'name' => $name,
            'notes' => $notes,
            'target_mode' => $targetMode,
            'min_per_count' => $minPerCount,
            'slot_budget' => $slotBudget,
            'max_count' => $maxCount,
            'play_since' => $playSince,
        ];
    }

    private function optionalInt($value, int $min, int $max, string $label): int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $min === 2 ? 12 : 0;
        }
        if (is_int($value) || (is_string($value) && preg_match('/^\s*\d+\s*$/', $value))) {
            $int = (int) $value;
            if ($int >= $min && $int <= $max) {
                return $int;
            }
        }
        throw new InvalidArgumentException("{$label} must be between {$min} and {$max}.");
    }

    private function optionalDate($value): ?string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }
        $normalized = collection_normalize_date($raw);
        if ($normalized === '') {
            throw new InvalidArgumentException('Use a valid YYYY-MM-DD date for play history start.');
        }
        return $normalized;
    }

    private function enrichedItem(array $item, string $note, string $shelf = '', string $buyLinks = ''): array
    {
        $number = fn ($value) => $value === null ? null : (int) $value;
        return [
            'id' => (int) $item['id'],
            'Title' => $item['Title'],
            'type_name' => (string) ($item['type_name'] ?? ''),
            'MnP' => $number($item['MnP'] ?? null),
            'MxP' => $number($item['MxP'] ?? null),
            'SS' => (string) ($item['SS'] ?? ''),
            'Age' => $number($item['Age'] ?? null),
            'MnT' => $number($item['MnT'] ?? null),
            'MxT' => $number($item['MxT'] ?? null),
            'is_kept' => artifact_is_kept($item),
            'is_in_secondary_collection' => artifact_is_in_secondary_collection($item),
            'to_get_rid_of' => ((int) ($item['to_get_rid_of'] ?? 0)) === 1,
            'last_use' => $item['last_use'] ?? null,
            'tags' => (array) ($item['tags'] ?? []),
            'shelf' => $shelf,
            'note' => $note,
            'buy_links' => $buyLinks,
        ];
    }

    private function storedItems(int $collectionId): array
    {
        return array_column($this->rows(
            'SELECT artifact_id, shelf, note, buy_links FROM curated_collection_items WHERE collection_id = ?',
            'i', [$collectionId]
        ), null, 'artifact_id');
    }

    private function insertItems(int $collectionId, array $notesByItemId): int
    {
        $added = 0;
        foreach ($notesByItemId as $itemId => $note) {
            $itemId = (int) $itemId;
            if ($itemId <= 0) {
                continue;
            }
            $note = mb_substr(trim((string) $note), 0, 255);
            $stmt = $this->statement(
                'INSERT IGNORE INTO curated_collection_items (collection_id, artifact_id, note) VALUES (?, ?, ?)',
                'iis', [$collectionId, $itemId, $note]
            );
            $added += max(0, $stmt->affected_rows);
            $stmt->close();
        }
        return $added;
    }

    private function distinctIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)));
    }

    private function requireCollection(int $id): void
    {
        if ($this->header($id) === null) {
            throw new OutOfBoundsException('Collection not found.');
        }
    }

    private function transaction(callable $work)
    {
        $this->db->begin_transaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }

    private function rows(string $sql, string $types = '', array $params = []): array
    {
        $stmt = $this->statement($sql, $types, $params);
        $result = $stmt->get_result();
        $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
        return $rows;
    }

    private function statement(string $sql, string $types, array $params): mysqli_stmt
    {
        $stmt = $this->db->prepare($sql);
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        return $stmt;
    }
}
