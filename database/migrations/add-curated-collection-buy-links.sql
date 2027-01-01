-- Optional newline-separated buy links ('Label | https://...' or bare URL)
-- on curated collection items, primarily for shelf='occasion' watchlist
-- entries. Safe to rerun.
SET @keeplore_collection_buy_links_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'curated_collection_items'
    AND COLUMN_NAME = 'buy_links'
);
SET @keeplore_collection_buy_links_sql := IF(
  @keeplore_collection_buy_links_exists = 0,
  'ALTER TABLE curated_collection_items ADD COLUMN buy_links TEXT NULL DEFAULT NULL AFTER note',
  'SELECT 1'
);
PREPARE keeplore_collection_buy_links_stmt FROM @keeplore_collection_buy_links_sql;
EXECUTE keeplore_collection_buy_links_stmt;
DEALLOCATE PREPARE keeplore_collection_buy_links_stmt;
