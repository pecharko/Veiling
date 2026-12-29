ALTER TABLE settings
  ADD COLUMN submission_deadline DATE NULL DEFAULT '2027-06-15',
  ADD COLUMN show_artist_invitation_tile TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN show_lot_invitation_tile TINYINT(1) NOT NULL DEFAULT 1;
