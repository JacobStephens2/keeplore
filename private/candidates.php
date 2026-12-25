<?php

require_once __DIR__ . '/app_day.php';
require_once __DIR__ . '/explore.php';
require_once __DIR__ . '/item_facts.php';
require_once __DIR__ . '/type_filter.php';
require_once __DIR__ . '/classes/Preferences.php';

/** The owner's Candidates page, including the shared Type selection. */
final class CandidatesPage
{
    private string $today;

    public function __construct(private mysqli $db, private int $userId, ?string $today = null)
    {
        $this->today = $today ?? app_today();
    }

    /** Only a POST remembers Types. Storage failures propagate. */
    public function read(string $method, array $post, array &$session): array
    {
        $typeFilter = type_filter($this->db, $this->userId, $method, $post, $session);
        $search = strtoupper($method) === 'POST';
        $post = $search ? $post : [];
        $filters = [];
        foreach (['showOnline', 'removeUserByName', 'removeUserByNameTwo'] as $field) {
            $filters[$field] = is_string($post[$field] ?? null) ? $post[$field] : '';
        }

        $items = (new Items($this->db, $this->userId))->list(['type_ids' => $typeFilter['selected']]);
        $matches = array_filter($items, fn (array $item) => $this->matches($item, $filters));
        $ordered = explore_sorted($matches, [['type_name', 'text', 1], ['Candidate', 'text', 1], ['Title', 'text', 1]]);
        $interval = (new Preferences($this->db, $this->userId))->get()['default_use_interval'];
        $cutoff = app_days_before($this->today, $interval);
        return [
            'type_filter' => $typeFilter,
            'search' => $search,
            'filters' => $filters,
            'rows' => array_map(fn (array $item) => $this->row($item, $cutoff), $ordered),
        ];
    }

    private function matches(array $item, array $filters): bool
    {
        if (!item_is_candidate($item)) {
            return false;
        }
        $note = $item['Candidate'];
        $online = stripos($note, 'online') !== false;
        if (($filters['showOnline'] === 'showOnlyOnline' && !$online)
            || ($filters['showOnline'] === 'hideOnline' && $online)) {
            return false;
        }
        foreach ([$filters['removeUserByName'], $filters['removeUserByNameTwo']] as $name) {
            if ($name !== '' && mb_stripos($note, $name) !== false) {
                return false;
            }
        }
        return true;
    }

    private function row(array $item, string $cutoff): array
    {
        $note = $item['Candidate'];
        $groupDate = (string) $item['CandidateGroupDate'];
        $lastUse = $item['last_use'] ?? '';
        return [
            'id' => $item['id'],
            'title' => $item['Title'],
            'type_name' => $item['type_name'],
            'users' => mb_substr($note, 0, 3, 'UTF-8'),
            'group_and_setting' => mb_substr($note, 3, null, 'UTF-8'),
            'group_date' => substr($groupDate, 0, 10),
            'mark_group_date' => $this->marked($groupDate, $cutoff),
            'last_use' => $lastUse,
            'mark_last_use' => $this->marked($lastUse, $cutoff),
            'sweet_spot' => $item['SS'],
            'minimum_players' => $item['MnP'],
            'maximum_players' => $item['MxP'],
            'average_time' => (($item['MnT'] ?? 0) + ($item['MxT'] ?? 0)) / 2,
        ];
    }

    private function marked(string $date, string $cutoff): bool
    {
        $day = substr(trim($date), 0, 10);
        return $day <= $cutoff
            && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $day, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
