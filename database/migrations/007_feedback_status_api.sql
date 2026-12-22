ALTER TABLE improvement_feedback ADD COLUMN status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'resolved'));
ALTER TABLE improvement_feedback ADD COLUMN resolved_at TEXT;
CREATE INDEX idx_improvement_feedback_user_status ON improvement_feedback (user_id, status, id DESC);

ALTER TABLE users ADD COLUMN feedback_api_token_encrypted TEXT NOT NULL DEFAULT '';
