CREATE TABLE IF NOT EXISTS marketplace_access (
  id TINYINT UNSIGNED PRIMARY KEY,
  enabled BOOLEAN NOT NULL DEFAULT FALSE,
  assistant_ids JSON NOT NULL,
  CHECK (id = 1),
  CHECK (JSON_TYPE(assistant_ids) = 'ARRAY')
) ENGINE=InnoDB;

INSERT IGNORE INTO marketplace_access (id, assistant_ids) VALUES (1, JSON_ARRAY());

-- Keep history after deleting a lot or an administrator account.
CREATE TABLE IF NOT EXISTS marketplace_sale_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  lot_id INT UNSIGNED NOT NULL,
  lot_number INT UNSIGNED NOT NULL,
  event_type ENUM('sale', 'correction', 'reversal') NOT NULL,
  previous_price DECIMAL(12,0) NULL,
  sale_price DECIMAL(12,0) NULL,
  actor_id INT UNSIGNED NOT NULL,
  actor_name VARCHAR(120) NOT NULL,
  occurred_at DATETIME NOT NULL,
  KEY marketplace_lot_history (lot_id, id),
  CHECK (previous_price IS NULL OR previous_price BETWEEN 1 AND 9999999999),
  CHECK (sale_price IS NULL OR sale_price BETWEEN 1 AND 9999999999),
  CHECK ((event_type = 'reversal' AND sale_price IS NULL)
    OR (event_type IN ('sale', 'correction') AND sale_price IS NOT NULL))
) ENGINE=InnoDB;
