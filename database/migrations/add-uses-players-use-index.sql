-- Add covering index on uses_players (user_id, use_id, player_id) so
-- per-use participant counts avoid full-table Block Nested Loop scans.
-- Safe to rerun.
SET @keeplore_up_idx_exists := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'uses_players'
    AND INDEX_NAME = 'idx_uses_players_user_use'
);
SET @keeplore_up_idx_sql := IF(
  @keeplore_up_idx_exists = 0,
  'ALTER TABLE uses_players ADD INDEX idx_uses_players_user_use (user_id, use_id, player_id)',
  'SELECT 1'
);
PREPARE keeplore_up_idx_stmt FROM @keeplore_up_idx_sql;
EXECUTE keeplore_up_idx_stmt;
DEALLOCATE PREPARE keeplore_up_idx_stmt;
