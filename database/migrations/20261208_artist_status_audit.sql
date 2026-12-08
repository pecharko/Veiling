-- Additive migration. Existing artist status changes cannot be reconstructed.
CREATE TABLE artist_status_audit (
  seller_id INT UNSIGNED NOT NULL PRIMARY KEY,
  previous_status TINYINT UNSIGNED NOT NULL,
  new_status TINYINT UNSIGNED NOT NULL,
  changed_by_name VARCHAR(254) NOT NULL,
  changed_at DATETIME NOT NULL,
  CONSTRAINT fk_artist_status_audit_seller FOREIGN KEY (seller_id)
    REFERENCES lot_sellers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
