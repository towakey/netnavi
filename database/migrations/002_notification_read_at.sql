ALTER TABLE notifications ADD COLUMN read_at TEXT;
CREATE INDEX idx_notifications_user_read ON notifications (user_id, read_at);
