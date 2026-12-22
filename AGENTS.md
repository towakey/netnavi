# NETNAVI project notes

## 検証

- PHP構文チェック: `fd -e php . -x php -l {}`（または同等のループ）
- テスト: `php tests/run.php`
- ローカル確認: `php -S 127.0.0.1:8080 -t public` または XAMPP の `http://localhost/netnavi/public/`
- 実DBは `storage/database/netnavi.sqlite` で、Git管理対象外

## デプロイ（さくらサーバー）

```bash
MSYS_NO_PATHCONV=1 wsl bash /mnt/c/xampp/htdocs/netnavi/upload-to-server.sh
```

- 接続: `kyosserver@kyosserver.sakura.ne.jp:22`、WSL側に複製した `~/.ssh/id_ed25519`
- 非公開本体: `/home/kyosserver/netnavi`
- 公開側: `/home/kyosserver/www/netnavi`
- 公開URL: `https://kyosserver.sakura.ne.jp/netnavi/`
- `upload-to-server.sh` はLF改行必須。git-bash直のrsyncではなくWSLのrsync over SSHを使う
- `config/env.php`、`storage/app.key`、SQLite DB、バックアップ、ログ、モデル一覧キャッシュ、ローカルスキルはアップロードしない
- 公開側の `bootstrap-path.php` は `/home/kyosserver/netnavi/app/bootstrap.php` を参照する

## ワンクリックアップデート

- SettingsのアップデートカードからGitHub最新コミットで本番コードを更新できる。`UpdateService`がzipをダウンロード・検証・展開し、上書きコピー（削除なし）+マイグレーション実行する
- 前提: `config/env.php` の `NETNAVI_PUBLIC_PATH`（公開側の絶対パス）。デプロイスクリプトは `storage/deployed-commit.txt` にコミットハッシュを記録する
- env値は `config/config.php` でネスト構造にマッピングしないと `$app->config()` から読めない（生envキーは届かない）
- View内では `$this` は使えない（静的render+extract方式）。変数はコントローラから渡す。フォーム確認ダイアログはCSPのため `data-confirm` 属性+app.jsで処理する

## Skill Center

- ローカルスキルは `storage/skills/<skill-name>/SKILL.md` 形式。UIから貼り付け登録またはスキャンする
- Skill Centerの権限は将来のTool実行のためのメタデータで、現在はスクリプトや外部操作を自動実行しない
- 有効スキルだけがチャットへ注入される。関連度判定はTool Calling実装までのローカル実装
- MarketplaceはGitHubリポジトリ（既定 `anthropics/skills`、env `MARKETPLACE_REPOS`で追加）を検索し、プレビュー確認後にインストールする。`storage/skills/`はデプロイ対象外なので本番では個別にインストールが必要
- MCPはStreamable HTTPのみ対応。ツールは`mcp_<server>_<tool>`キーで同期され、権限はツール単位でPermissionManagerが管理する（既定は毎回確認）。トークンはsystem_settingsへ暗号化保存

## Schedule / Cron

- Scheduleは単発予定のみ。定期予定、期限専用ジョブ、会話からの予定抽出は未実装
- `php cron/run.php --limit=20 --worker=local` で定期タスクを手動実行できる。本番Cron設定はさくらコントロールパネル側で行う
- Cronは `storage/cache/cron.lock` のファイルロックと `scheduled_tasks` の条件付きUPDATEで二重実行を防ぐ
- 予定確認タスクはユーザーごとに `schedule_morning_digest`（07:30）と `schedule_tomorrow_digest`（20:00）を自動登録し、Web通知を作成する

## 権限・検索・LLM耐性

- ツール権限は3モード（毎回確認/セッション中のみ許可/常時許可）で`tool_permissions`に永続化。セッション許可の実体はPHPセッション内の`tool_session_grants`で会話/実行スコープ単位。判定は`PermissionManager::decide`に集約し、AgentServiceは必ずこれを経由する
- `ToolInterface::dangerous()`がtrueのツール（MCPはアノテーション`destructiveHint`または名前ベースのポリシーで判定）は常時許可でも毎回確認を強制。権限変更は認証+CSRF済みのToolsControllerのみが行い、AIからは変更できない
- MCPツールの定義変更（スキーマ/アノテーション）はハッシュ不一致で権限が自動失効し、サーバー削除時は全権限を除去する
- 他の内蔵ツール: calculator（再帰下降パーサ、eval不使用）、wikipedia_search（MediaWiki API、キー不要）、read_url（PageFetcher経由でSSRF防御済み）、file_read/file_write/file_list/file_delete（storage/workspace/<userId>/ 内に限定、パストラバーサル拒否、削除はdangerous）。外部送信系はapproval、ローカル読み取り系はsafe
- 天気予報は専用ツール `weather_forecast`（Nominatimで地名解決→Open-Meteoで予報、共にキー不要）。Web検索ではカバーできない。地名解決は storage/cache/geocode-cache.json にキャッシュ
- Web検索は`SearchProviderInterface`経由（html=DuckDuckGo/Bing、brave=要APIキー）。`SearchService`が関連性を日本語バイグラム被覆率で採点し、閾値未満はLLMへ渡さない（「有効な検索結果なし」を返す）。`PageFetcher`はSSRF防御（IPピン留め・プライベート拒否・リダイレクト毎検証）つきで本文を取得し、JS描画サイトではmeta descriptionやStudio.Design公開snapshotを補助利用する。地域/日付不一致と情報源間の数値矛盾を検出する。URL指定タスクに完全一致した検索結果は関連性閾値で落とさない
- OpenRouterのエラーは`OpenRouterException`で分類（上流/OpenRouter429、認証、残高、混雑等）。リトライはRetry-After優先+指数バックオフ（最大3回・1回の待機は15秒上限）。429連続失敗でモデルごとにクールダウン。`storage/cache/openrouter.lock`で同時リクエストを直列化
- フォールバックは`model_settings.fallback_model_id`（カンマ区切り可）+`fallback_enabled`で設定し、`_fallback_models`制御キーでOpenRouterServiceがチェーン実行する。切替は有限で、同一モデルは繰り返さない。Tool使用中はカタログでツール対応が確認できるモデルのみ切替先にする。実モデルの価格でコスト計算し、`api_usage.retry_count`/`meta_json`に記録する

## Agent / Tool

- 通常チャットとAgentは共通のTool実行基盤（AgentService/ToolService）を使う。チャットは `trigger_type='chat'` + `conversation_id` 紐付けのagent_runとして実行される
- ツールの有効化・権限管理は独立したTools画面（`public/tools.php`、`ToolsController`）で行い、Agent画面は依頼実行・承認・履歴に限定する
- チャットのストリーミングはndjsonイベント（tool_start/tool_end/approval_wait/delta/done/error）。ツールループは非ストリームで実行し、最終回答は分割deltaで送出する
- チャットの承認は chat.php のカードUIから `api/chat_resume.php` へ。承認待ち中は新規送信を拒否し、リロード時はサーバー側レンダリングでカードを復元する
- 承認は条件付きUPDATEで原子的に取得してから実行する（二重承認・二重実行防止）。`approval_expires_at` を過ぎた承認待ちは失効
- LLM応答のtool_callは `call_<step_id>` へ正規化して会話を再構築する。空のargumentsは `[]` ではなく `{}` として送る（厳格なプロバイダ対策）
- 実行は同一リクエスト内で同期ループ。max_steps=8・100秒予算。`set_time_limit(180)` をコントローラで指定。ステップ上限到達時はツールなしで途中結果の最終回答生成を試す
- ツール追加は app/Tools に ToolInterface 実装を作り ServiceFactory::toolService へ登録 + permission_level を定義する。ツール定義のDB同期（tool_definitions）は agentService 生成時に自動で行われる（未登録ツールは安全側で要承認扱いになるため）
- モデルのツール対応はOpenRouter `supported_parameters` 由来でSettingsにバッジ表示する
- LLMが明確な動作不良を判断した場合の記録はsafeツール `improvement_feedback` が `improvement_feedback` テーブルへ保存し、Feedback画面で最新100件を表示する。状態はopen/resolvedで画面から更新できる。`api/feedback.php` はユーザーごとの読み取り専用トークンで未対応/対応済みをJSON返し、トークンは暗号化保存・再発行できる。自動評価器はない

## セキュリティ

- OpenRouter APIキーはSettings画面から登録し、AES-256-GCMで暗号化してDBへ保存する。画面へ再表示しない
- `storage/initial-admin-password.txt` は初回ログイン情報を含むためGit管理・公開・アップロードを禁止
- 本番 `config/env.php` では `NETNAVI_ENV=production`、Webセットアップは `false` を維持する
