-- Permanently removes existing seller and artist addresses.
ALTER TABLE lot_sellers
  DROP COLUMN street,
  DROP COLUMN house_number,
  DROP COLUMN postal_code,
  DROP COLUMN municipality;
