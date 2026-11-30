ALTER TABLE artist_publication_mail_history
  ADD COLUMN mail_kind ENUM('publication','profile_update','receipt','refusal') NULL DEFAULT NULL;
