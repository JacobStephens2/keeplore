-- Optional shelf tier ('', 'front', 'bench', 'exception') per item in a
-- curated collection so owners can split everyday shelves from bench rotation
-- and capped real-life exceptions. Safe to rerun.
SET @keeplore_collection_shelf_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'curated_collection_items'
    AND COLUMN_NAME = 'shelf'
);
SET @keeplore_collection_shelf_sql := IF(
  @keeplore_collection_shelf_exists = 0,
  "ALTER TABLE curated_collection_items ADD COLUMN shelf VARCHAR(16) NOT NULL DEFAULT '' AFTER artifact_id",
  'SELECT 1'
);
PREPARE keeplore_collection_shelf_stmt FROM @keeplore_collection_shelf_sql;
EXECUTE keeplore_collection_shelf_stmt;
DEALLOCATE PREPARE keeplore_collection_shelf_stmt;
