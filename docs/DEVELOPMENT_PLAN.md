# NETNAVI 開発計画書

作成日: 2026-12-14
対象: Phase 0 設計および Phase 1 実装基盤

## 1. 環境調査結果

開発環境（XAMPP / Windows 11）で以下を確認済みです。

| 項目 | 結果 |
|---|---|
| PHP | 8.2.4 |
| PDO_SQLite | 利用可能 |
| sqlite3拡張 | 利用可能 |
| SQLiteライブラリ | 3.39.2 |
| FTS5 | 利用可能 |
| WALモード | ファイルDBで利用可能 |
| cURL / OpenSSL | 利用可能 |
| 本番PHP | 8.3系を想定し、PHP 8.2でも動く構文に限定 |

Windows開発環境にCronは存在しないため、定期実行は `cron/run.php` を共通入口とし、開発時は手動またはタスクスケジューラ、本番ではさくらのCronから実行する設計にします。

## 2. 基本方針

- フレームワークとComposer依存を使わず、PHP 8.2+ とSQLiteで動作させる。
- Webリクエスト、CLI、Cronから同じ `app/` 配下のロジックを呼び出す。
- DBアクセスはRepositoryへ集約し、業務ロジックはServiceへ置く。
- LLMは `ChatModelInterface` 経由で利用し、OpenRouter固有処理を `OpenRouterService` に閉じ込める。
- すべての秘密情報は `config/env.php` または環境変数に置き、Gitへ含めない。
- Phase 1で必要な基盤だけを実装し、後続フェーズのテーブルと責務分界だけ先に確定する。

## 3. 前提とした安全な判断

1. 初期ユーザーは管理者1名を想定するが、DB構造は複数ユーザーに対応する。
2. LLMプロバイダはOpenRouterを標準とし、初期モデルは `openrouter/auto` とする。料金が不明なため無料扱いにはしない。
3. Webセットアップは誤公開を避けるため既定で無効とし、通常はCLIでユーザーを作成する。
4. チャット本文はプレーンテキストとして表示し、HTML/Markdownレンダリングは行わない。XSSリスクを抑えるためである。
5. Windows開発環境ではCronの実動作確認ができないため、Phase 4で本番Cronを検証する。

## 4. モジュール構成と責務

| モジュール | Phase | 責務 |
|---|---:|---|
| Chat Engine | 1 | 会話受付、履歴構築、LLM呼び出し、応答保存 |
| Personality Manager | 1 | NETNAVI人格の取得・編集、システムプロンプト生成材料の提供 |
| Model Manager | 1 | 用途別モデルID、有効/無効、無料/有料、単価情報管理 |
| API Usage Recorder | 1 | トークン数、推定料金、成功/失敗の記録 |
| Memory Manager | 2 | 記憶抽出、候補、重複検出、更新履歴、FTS5/代替検索 |
| Skill Center | 3/6 | Agent Skills形式の検出、段階的読込、導入/更新/権限管理 |
| Schedule Manager | 4 | 予定CRUD、定期予定、会話からの予定候補 |
| Task Scheduler | 4 | タスクキュー、排他制御、Cron実行 |
| Notification Manager | 4 | Web/メール/Webhook通知、重複送信防止 |
| Agent Engine | 5 | Tool Calling、複数ステップ実行、承認フロー、実行履歴 |
| Tool Manager | 5 | Tool定義、入力スキーマ、権限、実行管理 |
| MCP Manager | 6 | 外部MCPサーバー登録、接続、Tool公開 |

直接依存を避けるため、各ManagerはRepositoryを介してDBへアクセスし、LLM・外部通信はServiceに限定します。

## 5. ディレクトリ設計

```text
netnavi/
├── public/              # Web公開側。本番ではこの中身だけを公開できる
├── app/
│   ├── Contracts/       # LLM等の交換可能インターフェース
│   ├── Controllers/     # 画面/API入口
│   ├── Core/            # App, DB, Auth, CSRF, Migration, Logger
│   ├── Repositories/    # SQLiteアクセス
│   ├── Services/        # OpenRouter, Conversation等の業務ロジック
│   ├── Agents/          # Phase 5
│   ├── Skills/          # Phase 3
│   ├── Marketplace/     # Phase 6
│   ├── Tools/           # Phase 5
│   ├── MCP/             # Phase 6
│   └── Jobs/            # Phase 4
├── config/
├── database/migrations/
├── storage/             # DB, backup, logs, cache, skills（非公開）
├── cron/
├── tests/
└── docs/
```

本番では原則としてアプリケーション本体を非公開の `~/netnavi` に置き、公開側には `public/` の内容だけを配置します。詳細はREADMEのデプロイ手順に記載します。

## 6. データベース設計

Phase 1で必要な表に加え、後続フェーズで必要な表を初期マイグレーションへ定義済みです。

### Phase 1で使用

- `users`: ログインユーザー
- `login_attempts`: ログイン失敗のレート制限
- `conversations`: 会話単位
- `messages`: 会話メッセージ
- `agent_personality`: NETNAVI人格
- `model_settings`: 用途別モデル
- `api_usage`: トークン・料金・エラー記録
- `system_settings`: FTS5利用可否など
- `schema_migrations`: マイグレーション履歴

### Phase 2以降で使用

- `memories`, `memory_relations`, `memory_history`
- `memory_fts`（FTS5利用可能時のみ動的作成）
- `schedules`
- `scheduled_tasks`, `task_executions`
- `agent_runs`, `agent_run_steps`
- `skills`, `skill_permissions`, `skill_install_history`
- `tool_definitions`
- `mcp_servers`
- `notifications`

### SQLite運用方針

- 接続時に `foreign_keys=ON`、`busy_timeout=5000`、`journal_mode=WAL`、`synchronous=NORMAL`。
- 書き込みトランザクションはDB更新のみに限定し、LLM通信中に保持しない。
- FTS5は利用可否を動的判定し、利用不可なら `memory_fts_enabled=0` にしてLIKE検索へフォールバックする。
- バックアップは `VACUUM INTO` を使うCLIコマンドで作成する。

## 7. Phase 1実装範囲

実装済みまたは実装対象:

- ログイン認証、セッション再生成、ログイン試行制限
- CSRFトークン
- SQLiteマイグレーション
- OpenRouter Chat Completions API（通常/ストリーミング）
- チャット画面、会話一覧、会話履歴
- 人格設定編集
- 用途別モデル設定編集
- Settings画面からのOpenRouter APIキー登録・更新・削除（AES-256-GCMで暗号化保存）
- API使用量・推定料金記録
- CLI（migrate / create-user / backup / verify）
- 簡易テストランナー
- PET風の近未来UI

## 8. セキュリティ設計

| 領域 | 対策 |
|---|---|
| 認証 | `password_hash`/`password_verify`、セッションID再生成、失敗回数制限 |
| CSRF | 全POSTフォームとAPIでトークン検証 |
| XSS | 出力時に `htmlspecialchars`、チャットはtextContent/escaped text |
| SQLi | PDOプリペアドステメント |
| APIキー | Settingsから登録時はAES-256-GCMで暗号化し、復号キーは `storage/app.key`、暗号文はSQLiteへ分離保存。`config/env.php`はフォールバック。JS/HTMLへキーを埋め込まない |
| DB/ログ | `storage/`を非公開化し、Apache直アクセスは `.htaccess` で拒否 |
| ログ | BearerトークンとOpenRouterキーのパターンをマスク |
| LLM/外部スキル | 指示を信用しない。後続Phaseでは承認・権限を必須化 |

## 9. 後続フェーズ計画

### Phase 2: 長期記憶（実装済み）

1. MemoryRepositoryとFTS補助・代替スコアリング検索を実装済み。
2. 会話応答後に `memory` 用途モデルで記憶抽出を実行する。抽出失敗はチャット本体を失敗させない。
3. 重要度・関連度で必要な記憶だけをチャットへ注入する。
4. 更新履歴を記録する。高度な矛盾検出は後続課題。

### Phase 3: Skill Center（基本実装済み）

1. `SKILL.md`パーサとローカルスキャンを実装済み。
2. 有効スキルのname/description、関連スキル本文、明示参照されたテキストファイルの3段階でチャットへ注入する。選択はTool Calling実装までのローカル関連度判定。
3. SKILL.md登録、有効/無効、権限、履歴画面を実装済み。外部Marketplaceとzipパッケージ導入は後続課題。

### Phase 4: 予定・Cron（基盤実装済み）

1. 単発予定のCRUD、検索、状態変更、月間カレンダーを実装済み。
2. `scheduled_tasks` の条件付きUPDATEによる排他取得、ファイルロックによるCron重複起動防止、再試行、中断タスク回収を実装済み。
3. Web通知、dedupe_key、未読/既読管理を実装済み。
4. 朝の予定確認（07:30）と翌日の予定確認（20:00）を実装済み。
5. 定期予定、期限専用ジョブ、会話からの予定登録候補抽出、メール/Webhook通知、記憶整理ジョブは後続課題。

### Phase 5: Agent Engine / Tool Manager（実装済み）

1. OpenRouter Tool Calling（`tools`/`tool_choice`パラメータ、実行結果の`tool`ロール再構築）を実装済み。
2. `agent_runs`と`agent_run_steps`を使った状態管理を実装済み。tool_callは`call_<step_id>`へ正規化して再構築する。
3. 最大8ステップ・100秒の時間予算・承認待ち（waiting_approval）を実装済み。
4. Toolはdatetime_now、memory_search/save、schedule_search/create、web_search。schedule_createとweb_searchは承認必須。
5. スキル連携はTool Callingによる動的選択ではなく、関連スキルをプロンプトへ同梱する簡易連携。外部送信のWebhookツールや削除系ツールは未実装。
6. Tool Managerの画面はAgent画面から独立したTools画面（`public/tools.php`）とし、Agent画面は依頼実行・承認・履歴のみを担当する。
7. LLMが明確な動作不良を判断した場合はsafeツール `improvement_feedback` で事象と推定原因を `improvement_feedback` テーブルへ記録し、Feedback画面で確認する。状態はopen/resolvedで管理し、読み取り専用APIでDevinから未対応項目を確認できる。自動評価器は未実装。

### Phase 6: Marketplace / MCP（実装済み）

1. `MarketplaceConnectorInterface`でコネクタを分離し、`GitHubRepoConnector`を実装。リポジトリ単位でgit trees APIを1時間キャッシュし、SKILL.mdのfrontmatterから説明・バージョンを検索結果へ反映する。
2. Skill CenterのDiscoverで検索→SKILL.md本文と同梱ファイル一覧のプレビュー→インストールの流れを実装。取得元URL・バージョン・ライセンスを履歴へ記録する。
3. `SkillService::installPackage()`がscripts/references/assetsに加えてルート直下の参考ファイルも保存する。パストラバーサル・隠しファイルを拒否し、更新時は権限を無効へリセットする。
4. MCPはStreamable HTTPのみ対応。`McpClient`（JSON-RPC、SSE応答対応、セッションID引き継ぎ）でinitialize/tools/list/tools/callを行い、`mcp_<server>_<tool>`キーでtool_definitionsへ同期する。MCPツールは常にapproval権限でAgentから利用できる。Bearerトークンは暗号化してsystem_settingsへ保存する。stdio/sseは未対応。

## 10. 技術的懸念

- さくら共用サーバーではPHP実行時間や出力バッファリングの影響で、ストリーミングがバッファされる可能性がある。その場合でも応答完了時に全文が届く構造にしている。
- 共用サーバーのCron最短間隔や同時起動制限はプラン依存のため、Phase 4で実機確認が必要。
- `openrouter/auto` は便利だが料金が変動し得るため、本運用では明示モデルと単価を設定する。
- FTS5は開発環境で利用可能だが、本番でも必ず判定し、利用不可時は通常SQL検索へフォールバックする。

## 11. Phase 1完了条件

- `php tests/run.php` が成功する。
- 全PHPファイルの構文検査が成功する。
- ログイン、Dashboard、Chat画面、Settings画面が表示できる。
- OpenRouter APIキー未設定時に秘密情報を露出せずエラーになる。
- APIキー設定後にチャット応答と使用量記録ができる。
