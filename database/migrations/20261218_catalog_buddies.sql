ALTER TABLE lot_sellers ADD COLUMN buddy_admin_id INT UNSIGNED NULL,
  ADD CONSTRAINT fk_sellers_buddy FOREIGN KEY (buddy_admin_id) REFERENCES admins(id) ON DELETE RESTRICT;
ALTER TABLE lots ADD COLUMN buddy_admin_id INT UNSIGNED NULL,
  ADD CONSTRAINT fk_lots_buddy FOREIGN KEY (buddy_admin_id) REFERENCES admins(id) ON DELETE RESTRICT;

UPDATE lot_sellers s JOIN admins a ON a.id=s.created_by_admin_id AND a.is_active=1
SET s.buddy_admin_id=a.id WHERE s.buddy_admin_id IS NULL;
UPDATE lots l JOIN admins a ON a.id=l.created_by_admin_id AND a.is_active=1
SET l.buddy_admin_id=a.id WHERE l.seller_id IS NULL AND l.buddy_admin_id IS NULL;
