-- Add an optional private admin comment for artists and private sellers.
ALTER TABLE lot_sellers ADD COLUMN internal_comment VARCHAR(1000) NOT NULL DEFAULT '';
