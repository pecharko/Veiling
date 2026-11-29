ALTER TABLE lot_sellers
  ADD COLUMN submission_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN creator_role VARCHAR(24) NOT NULL DEFAULT '',
  ADD UNIQUE INDEX uq_artist_submission (submission_hash);

ALTER TABLE seller_images
  ADD COLUMN submission_webp MEDIUMTEXT CHARACTER SET ascii NULL,
  ADD INDEX idx_seller_image_path (path);

CREATE TABLE artist_submission_refusals (
  submission_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY
) ENGINE=InnoDB;
