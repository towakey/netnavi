ALTER TABLE agent_runs ADD COLUMN approval_expires_at TEXT;
CREATE INDEX idx_agent_runs_conversation ON agent_runs (conversation_id, status);
CREATE INDEX idx_agent_runs_user_trigger ON agent_runs (user_id, trigger_type, id);
