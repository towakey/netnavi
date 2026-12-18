-- ツール権限管理・検索改善・LLM耐性強化

-- ユーザーごとのツール権限モード。sessionモードの実許可はPHPセッション内で管理し、
-- このテーブルには永続的なモード設定だけを保存する。
CREATE TABLE tool_permissions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    tool_key TEXT NOT NULL,
    mode TEXT NOT NULL CHECK (mode IN ('ask', 'session', 'always')),
    definition_hash TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (user_id, tool_key)
);
CREATE INDEX idx_tool_permissions_user ON tool_permissions (user_id, tool_key);

-- 権限変更履歴
CREATE TABLE tool_permission_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    tool_key TEXT NOT NULL,
    old_mode TEXT,
    new_mode TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_tool_permission_history_user ON tool_permission_history (user_id, created_at DESC);

-- 実行時の許可理由（常時許可/セッション許可/毎回確認/強制確認/デフォルト）
ALTER TABLE agent_run_steps ADD COLUMN authz_reason TEXT;

-- モデルフォールバック設定（用途別）
ALTER TABLE model_settings ADD COLUMN fallback_model_id TEXT;
ALTER TABLE model_settings ADD COLUMN fallback_enabled INTEGER NOT NULL DEFAULT 0;

-- リトライ・レート制限情報
ALTER TABLE api_usage ADD COLUMN retry_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE api_usage ADD COLUMN meta_json TEXT;
