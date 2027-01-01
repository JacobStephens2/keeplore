-- Curated collections for planning and culling an owner's game library
-- separately from Events and the legacy imported `collections` /
-- `collectiontitles` survey tables. Safe to rerun.
CREATE TABLE IF NOT EXISTS curated_collections (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  name VARCHAR(255) NOT NULL,
  notes TEXT NULL,
  target_mode VARCHAR(32) NOT NULL DEFAULT 'none',
  min_per_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
  slot_budget SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  max_count TINYINT UNSIGNED NOT NULL DEFAULT 12,
  play_since DATE NULL DEFAULT NULL,
  custom_targets TEXT NULL DEFAULT NULL,
  KEY idx_curated_collections_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS curated_collection_items (
  collection_id INT UNSIGNED NOT NULL,
  artifact_id INT NOT NULL,
  shelf VARCHAR(16) NOT NULL DEFAULT '',
  note VARCHAR(255) NOT NULL DEFAULT '',
  buy_links TEXT NULL DEFAULT NULL,
  PRIMARY KEY (collection_id, artifact_id),
  KEY idx_curated_collection_items_artifact (artifact_id),
  CONSTRAINT fk_curated_collection_items_collection FOREIGN KEY (collection_id)
    REFERENCES curated_collections (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
