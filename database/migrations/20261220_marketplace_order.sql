ALTER TABLE lots ADD COLUMN market_position INT UNSIGNED NULL,
  ADD CONSTRAINT chk_lots_market_position CHECK (market_position IS NULL OR market_position > 0),
  ADD KEY idx_lots_market_position (sale_location, market_position, lot_number);

-- The old switch controlled only assistant access. Start sales explicitly.
UPDATE marketplace_access SET enabled=0, assistant_ids=JSON_ARRAY() WHERE id=1;
