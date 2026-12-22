ALTER TABLE lots
  ADD COLUMN popular_until DATETIME NULL,
  ADD COLUMN popular_views BIGINT UNSIGNED NULL,
  ADD KEY idx_lots_popular_until (popular_until);

CREATE TABLE catalog_popularity_refresh (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  last_success_at DATETIME NULL,
  last_attempt_at DATETIME NULL,
  last_attempt_status ENUM('running','success','failed') NULL,
  split_active BOOLEAN NOT NULL DEFAULT FALSE,
  days TINYINT UNSIGNED NOT NULL DEFAULT 7,
  CHECK (id = 1),
  CHECK (days IN (7, 14))
) ENGINE=InnoDB;

INSERT INTO catalog_popularity_refresh (id) VALUES (1);
