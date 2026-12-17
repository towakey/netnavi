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

## Skill Center

- ローカルスキルは `storage/skills/<skill-name>/SKILL.md` 形式。UIから貼り付け登録またはスキャンする
- Skill Centerの権限は将来のTool実行のためのメタデータで、現在はスクリプトや外部操作を自動実行しない
- 有効スキルだけがチャットへ注入される。関連度判定はTool Calling実装までのローカル実装
- MarketplaceはGitHubリポジトリ（既定 `anthropics/skills`、env `MARKETPLACE_REPOS`で追加）を検索し、プレビュー確認後にインストールする。`storage/skills/`はデプロイ対象外なので本番では個別にインストールが必要
- MCPはStreamable HTTPのみ対応。ツールは`mcp_<server>_<tool>`キーで同期され常に承認必須。トークンはsystem_settingsへ暗号化保存

## Schedule / Cron

- Scheduleは単発予定のみ。定期予定、期限専用ジョブ、会話からの予定抽出は未実装
- `php cron/run.php --limit=20 --worker=local` で定期タスクを手動実行できる。本番Cron設定はさくらコントロールパネル側で行う
- Cronは `storage/cache/cron.lock` のファイルロックと `scheduled_tasks` の条件付きUPDATEで二重実行を防ぐ
- 予定確認タスクはユーザーごとに `schedule_morning_digest`（07:30）と `schedule_tomorrow_digest`（20:00）を自動登録し、Web通知を作成する

## Agent / Tool

- 通常チャットとAgentは共通のTool実行基盤（AgentService/ToolService）を使う。チャットは `trigger_type='chat'` + `conversation_id` 紐付けのagent_runとして実行される
- チャットのストリーミングはndjsonイベント（tool_start/tool_end/approval_wait/delta/done/error）。ツールループは非ストリームで実行し、最終回答は分割deltaで送出する
- チャットの承認は chat.php のカードUIから `api/chat_resume.php` へ。承認待ち中は新規送信を拒否し、リロード時はサーバー側レンダリングでカードを復元する
- 承認は条件付きUPDATEで原子的に取得してから実行する（二重承認・二重実行防止）。`approval_expires_at` を過ぎた承認待ちは失効
- LLM応答のtool_callは `call_<step_id>` へ正規化して会話を再構築する。空のargumentsは `[]` ではなく `{}` として送る（厳格なプロバイダ対策）
- 実行は同一リクエスト内で同期ループ。max_steps=8・100秒予算。`set_time_limit(180)` をコントローラで指定
- ツール追加は app/Tools に ToolInterface 実装を作り ServiceFactory::toolService へ登録 + permission_level を定義する
- Web検索はDuckDuckGo lite → Bingのフォールバックチェーン。無料HTML検索なのでエンジン側の構造変更・IPブロックで壊れ得る。モデルのツール対応はOpenRouter `supported_parameters` 由来でSettingsにバッジ表示する

## セキュリティ

- OpenRouter APIキーはSettings画面から登録し、AES-256-GCMで暗号化してDBへ保存する。画面へ再表示しない
- `storage/initial-admin-password.txt` は初回ログイン情報を含むためGit管理・公開・アップロードを禁止
- 本番 `config/env.php` では `NETNAVI_ENV=production`、Webセットアップは `false` を維持する
