CREATE TABLE improvement_feedback (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    operation TEXT NOT NULL DEFAULT 'unknown' CHECK (operation IN ('chat', 'agent', 'unknown')),
    observed_issue TEXT NOT NULL,
    suspected_cause TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_improvement_feedback_user_created ON improvement_feedback (user_id, created_at DESC);
