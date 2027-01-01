-- Optional JSON map of custom per-player-count targets (e.g. {"2":10,"5":4,"9":0})
-- stored on curated_collections. Safe to rerun.
SET @keeplore_custom_targets_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'curated_collections'
    AND COLUMN_NAME = 'custom_targets'
);
SET @keeplore_custom_targets_sql := IF(
  @keeplore_custom_targets_exists = 0,
  'ALTER TABLE curated_collections ADD COLUMN custom_targets TEXT NULL DEFAULT NULL AFTER play_since',
  'SELECT 1'
);
PREPARE keeplore_custom_targets_stmt FROM @keeplore_custom_targets_sql;
EXECUTE keeplore_custom_targets_stmt;
DEALLOCATE PREPARE keeplore_custom_targets_stmt;
