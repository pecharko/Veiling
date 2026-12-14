-- Additive schema. Historical day totals are compacted by the separately deployed cron.
CREATE TABLE IF NOT EXISTS visitor_stats_week_totals (
  week_start DATE NOT NULL PRIMARY KEY,
  day_mask TINYINT UNSIGNED NOT NULL,
  visitor_days BIGINT UNSIGNED NOT NULL,
  views BIGINT UNSIGNED NOT NULL,
  lot_views BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS visitor_stats_week_lot_totals (
  week_start DATE NOT NULL,
  lot_id BIGINT UNSIGNED NOT NULL,
  visitor_days BIGINT UNSIGNED NOT NULL,
  views BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (week_start, lot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS visitor_stats_popularity_state (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  days TINYINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO visitor_stats_popularity_state (id, days) VALUES (1, 7);
