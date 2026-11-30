ALTER TABLE artist_publication_mail_queue
  ADD COLUMN profile_update_approved TINYINT(1) NOT NULL DEFAULT 0;
