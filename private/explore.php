<?php

require_once __DIR__ . '/classes/Items.php';
require_once __DIR__ . '/validation_functions.php';

/** Items by characteristic's default order: [column, 'text' or 'number', 1 ascending or -1 descending]. */
const EXPLORE_CHARACTERISTIC_ORDER = [
  ['SS', 'text', 1],
  ['MxT', 'number', 1],
  ['MnT', 'number', 1],
  ['Age', 'number', 1],
  ['FavCt', 'number', -1],
  ['BGG_Rat', 'number', -1],
];

/**
 * The owner's items with a sweet spot, in EXPLORE_CHARACTERISTIC_ORDER.
 * $options may hold 'kept' (true lists only Kept items) and 'order'
 * ('fav_count' puts fav count, most first, ahead of the default order).
 */
function characteristic_items(mysqli $db, int $user_id, array $type_ids, array $options = []): array
{
  $filters = ['type_ids' => $type_ids];
  if (($options['kept'] ?? false) === true) {
    $filters['kept'] = true;
  }
  $rows = array_filter(
    (new Items($db, $user_id))->list($filters),
    fn (array $row) => !is_blank($row['SS'] ?? null)
  );
  $order = EXPLORE_CHARACTERISTIC_ORDER;
  if (($options['order'] ?? null) === 'fav_count') {
    array_unshift($order, ['FavCt', 'number', -1]);
  }
  return explore_sorted($rows, $order);
}

/**
 * $rows sorted by each [column, kind, direction] in turn, ties keeping
 * their order. Text compares ignoring case; a number that isn't numeric
 * counts as missing. Missing values come first ascending and last
 * descending, as in SQL.
 */
function explore_sorted(array $rows, array $order): array
{
  $rows = array_values($rows);
  usort($rows, function (array $a, array $b) use ($order) {
    foreach ($order as [$column, $kind, $direction]) {
      $x = explore_sort_value($a[$column] ?? null, $kind);
      $y = explore_sort_value($b[$column] ?? null, $kind);
      $compared = match (true) {
        $x === null || $y === null => ($x !== null) <=> ($y !== null),
        $kind === 'text' => strcmp($x, $y),
        default => $x <=> $y,
      };
      if ($compared !== 0) {
        return $compared * $direction;
      }
    }
    return 0;
  });
  return $rows;
}

function explore_sort_value($value, string $kind): string|float|null
{
  if ($kind === 'number') {
    return is_numeric($value) ? (float) $value : null;
  }
  return $value === null ? null : strtolower((string) $value);
}
