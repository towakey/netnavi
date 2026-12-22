# NETNAVI

個人専用AIエージェント基盤です。認証、OpenRouterチャット、会話履歴、人格設定、モデル設定、API使用量記録に加え、長期記憶、ローカルSkill Center、予定管理、Web通知、Cron定期タスク基盤を実装しています。

## 動作要件

- PHP 8.2以上（本番はPHP 8.3系を想定）
- PDO_SQLite
- SQLite 3.x（FTS5推奨。利用不可時は代替検索に切り替え可能な設計）
- cURL / OpenSSL
- OpenRouter APIキー
- 常駐プロセス、Node.js、Docker、root権限は不要

## ローカル開発環境での起動（XAMPP）

```bash
cp config/env.example.php config/env.php
php bin/netnavi.php verify
php bin/netnavi.php migrate
php bin/netnavi.php create-user admin
php -S 127.0.0.1:8080 -t public
```

`create-user` は初期パスワードを一度だけ表示します。OpenRouter APIキーはログイン後の Settings 画面から登録できます。`config/env.php` の `OPENROUTER_API_KEY` はフォールバック用です。

ブラウザで以下を開きます。

```text
http://127.0.0.1:8080/
```

XAMPPのApacheを使う場合は以下でも確認できます。

```text
http://localhost/netnavi/public/
```

## 設定

`config/env.php` はGit管理外です。

```php
return [
    'OPENROUTER_API_KEY' => 'sk-or-...',
    'OPENROUTER_BASE_URL' => 'https://openrouter.ai/api/v1',
    'OPENROUTER_REFERER' => 'https://example.com',
    'OPENROUTER_APP_NAME' => 'NETNAVI',
    'NETNAVI_ALLOW_WEB_SETUP' => 'false',
];
```

OpenRouter APIキー、用途別モデル、人格、口調、応答スタイルはログイン後の Settings 画面から変更できます。モデルIDはOpenRouter `/models` から取得した一覧から選択でき、選択時に表示名・1Mトークン単価・無料フラグを自動入力できます。APIキーはAES-256-GCMで暗号化してSQLiteへ保存され、画面へ再表示されません。初期モデルは `openrouter/auto` です。料金管理を厳密に行う場合は、Settingsで明示モデルと1Mトークン単価を設定してください。

Memory画面では、会話から抽出された長期記憶の確認、手動追加、編集、ステータス変更、削除ができます。`active` の記憶だけが関連度に応じてチャットのシステムプロンプトへ注入されます。抽出には `memory` 用途のモデルが使われ、API使用量も `memory` 用途として記録されます。確度の低い抽出結果は `candidate` になり、Memory画面で有効化できます。

Skill Centerでは、Agent Skills形式の `SKILL.md` を貼り付けて登録したり、`storage/skills/<skill-name>/` に配置したローカルスキルをスキャンしたりできます。スキルは有効化した場合だけチャットへ反映され、まずname/descriptionだけを一覧化し、関連度の高いスキル本文と明示参照されたテキストファイルだけを追加します。スクリプトは自動実行されません。権限設定は将来のTool実行時の許可情報として保存され、スキル更新時は無効へ戻ります。Skill CenterのDiscoverからGitHub上のAgent Skillsリポジトリ（既定は `anthropics/skills`、`config/env.php` の `MARKETPLACE_REPOS` で追加可能）を検索し、SKILL.md本文と同梱ファイル一覧を確認してからインストールできます。インストール時の取得元・バージョン・ライセンスは履歴に記録され、パストラバーサルや隠しファイルを含むパッケージは拒否されます。AI/Tool Callingによる動的選択は後続フェーズです。

Schedule画面では単発予定の登録、編集、削除、状態変更、検索、月間カレンダー表示ができます。Tasks画面には「今日の予定確認」（07:30）と「明日の予定確認」（20:00）の定期タスクが自動登録され、Cron実行時にWeb通知を作成します。通知はサイドバーで確認でき、既読にできます。定期予定、期限専用ジョブ、会話からの予定抽出、メール/Webhook通知はまだ未実装です。

Agent画面では自然言語の依頼をLLMが分析し、Tool Callingで複数ステップの作業を実行します。実行は最大8ステップ・100秒が上限です。ステップ上限に達した場合はツールを外し、途中結果から最終回答の生成を試みます。全ステップが許可理由つきで履歴に記録されます。分析用モデル（Settingsのanalysis）が使われます。

Tools画面では、ChatとAgentが利用できるツールの有効化と実行権限を管理します。権限は3モード（毎回確認/セッション中のみ許可/常時許可）からツールごとに設定でき、削除・送信等の危険な操作は常時許可でも必ず確認が入ります。権限の変更はユーザー操作のみ可能で、AIが自分の権限を変更することはできません。

Feedback画面には、ChatやAgentの動作が明確にうまくいかなかったとLLMが判断した内容と推定原因が記録されます。記録にはsafeツール `improvement_feedback` を使い、最新100件を未対応/対応済みの状態つきで確認できます。画面上部の読み取り専用URLをDevinのsecret `NETNAVI_FEEDBACK_URL` に保存すると、Devinが未対応項目を `api/feedback.php` から直接確認できます。URLは再発行でき、トークンは暗号化して保存されます。

Web検索は検索プロバイダー（HTML検索またはBrave Search API）をSettingsで選択でき、検索結果はクエリとの関連性で採点され、無関係な結果はLLMへ渡されません。関連性の高い結果はページ本文も取得し、地域・日付の不一致や情報源間の数値矛盾を検出して警告します。ページ取得はSSRF対策済みで、JavaScript描画サイトではmeta descriptionやStudio.Designの公開snapshotも補助利用し、抽出できない場合は理由つきの警告を返します。URL指定タスクに一致した検索結果は関連性スコアだけでは除外しません。

OpenRouterの429エラー等は自動分類され、Retry-Afterを優先した指数バックオフで最大3回リトライします。Settingsでフォールバックモデルを設定すると、レート制限時に自動で切り替わります（チャット画面に切替通知が表示されます）。

Settings画面のアップデートカードでは、GitHubリポジトリの最新コミットと適用中のコミットを比較し、差分があればワンクリックで本番コードを更新できます。更新はピン留めしたコミットのzipをGitHubからダウンロードし、パストラバーサル検証つきで展開、既存ファイルへ上書きコピー（削除なし・env.phpやstorageは保持）してマイグレーションを実行します。利用には `config/env.php` の `NETNAVI_PUBLIC_PATH`（公開ディレクトリの絶対パス）が必要です。デプロイスクリプトは適用済みコミットハッシュを `storage/deployed-commit.txt` に記録します。

MCP画面ではStreamable HTTPトランスポートの外部MCPサーバーを登録できます。登録後に「接続確認・ツール同期」を実行するとツール一覧がTools画面へ `mcp_<server>_<tool>` キーで同期され、有効化したサーバーのツールはAgentから承認必須ツールとして利用できます。Bearerトークンは暗号化して保存され、画面へ再表示されません。stdio/sseトランスポートは未対応です。

## CLI

```bash
php bin/netnavi.php verify
php bin/netnavi.php migrate
php bin/netnavi.php create-user <username>
php bin/netnavi.php backup
```

## テスト

```bash
php tests/run.php
```

簡易テストランナーで、マイグレーション、初期データ、会話サービス、長期記憶、ローカルスキル、予定CRUD、通知dedupe/既読、タスク排他取得・再試行・中断回収、API使用量記録を検証します。

## 本番デプロイ（さくらレンタルサーバー）

秘密情報とDBを公開ディレクトリへ置かないため、以下の分離配置を推奨します。

```text
/home/ACCOUNT/netnavi/                    # 非公開アプリケーション本体
/home/ACCOUNT/www/example.com/netnavi/    # 公開するpublicの中身
```

この環境では `upload-to-server.sh` を使って以下へデプロイできます。

```bash
MSYS_NO_PATHCONV=1 wsl bash /mnt/c/xampp/htdocs/netnavi/upload-to-server.sh
```

- 非公開本体: `/home/kyosserver/netnavi`
- 公開側: `/home/kyosserver/www/netnavi`
- 公開URL: `https://kyosserver.sakura.ne.jp/netnavi/`
- `storage/skills` はスキルデータ保全のためデプロイ対象外です。スキルは本番UIから登録するか、必要なパッケージだけを別途サーバーへ配置してスキャンしてください

手順概要:

1. 非公開領域 `/home/ACCOUNT/netnavi/` にプロジェクト全体をアップロードする。
2. `public/` の中身だけを `/home/ACCOUNT/www/example.com/netnavi/` へコピーする。
3. 公開側 `/home/ACCOUNT/www/example.com/netnavi/bootstrap-path.php` を作成する。

```php
<?php
return '/home/ACCOUNT/netnavi/app/bootstrap.php';
```

4. 非公開側 `/home/ACCOUNT/netnavi/config/env.php` を作成し、必要な環境値を設定する。OpenRouter APIキーはデプロイ後にSettings画面からでも登録できる。
5. SSHで初期化する。

```bash
cd /home/ACCOUNT/netnavi
php bin/netnavi.php verify
php bin/netnavi.php migrate
php bin/netnavi.php create-user admin
```

6. `https://example.com/netnavi/` へアクセスしてログインする。

SSHが使えない場合は、一時的に `NETNAVI_ALLOW_WEB_SETUP` を `'true'` にして `/setup.php` から初期ユーザーを作成し、直後に `'false'` へ戻してください。

### やむを得ず公開直下へ全配置する場合

`~/www/example.com/netnavi/` に全体を置く構成でも動作しますが、必ず `.htaccess` が有効であることを確認し、`/netnavi/storage/` `/netnavi/config/` へブラウザからアクセスできないことを確認してください。推奨は非公開分離配置です。

## Cron

定期タスクの実行入口は `cron/run.php` です。ファイルロックでCronの重複起動を防ぎ、`scheduled_tasks` の条件付きUPDATEでタスクの二重取得を防ぎます。実行中に中断したタスクは30分後に再実行待ちまたは失敗へ回収されます。アプリ内では Settings のCron登録案内に、配置パス入りの登録コマンドと手順を表示します。

```bash
cd /home/ACCOUNT; /usr/local/bin/php /home/ACCOUNT/netnavi/cron/run.php >> /home/ACCOUNT/netnavi/storage/logs/cron.log 2>&1
```

5分間隔で実行できる場合の例:

```cron
*/5 * * * * cd /home/ACCOUNT; /usr/local/bin/php /home/ACCOUNT/netnavi/cron/run.php >> /home/ACCOUNT/netnavi/storage/logs/cron.log 2>&1
```

さくらの共用サーバーではCron設定はコントロールパネル側で行ってください（スタンダードプラン以上・最大10件）。極端に短い実行間隔は避け、通常は5分間隔を推奨します。デプロイスクリプトはCron設定を変更しません。Windows開発環境ではCronではなく、手動実行またはタスクスケジューラを使用してください。ローカル手動確認は次の通りです。

```bash
php cron/run.php --limit=20 --worker=local
```

## セキュリティ運用

- APIキーをソースコード、JavaScript、Gitへ入れない。
- `config/env.php`、`storage/` をGitへコミットしない。
- 初期パスワードはログイン後すぐ変更する。
- 本番ではHTTPSで運用する。
- `storage/database/` のSQLiteファイルと `storage/backups/` を公開しない。
- バックアップを定期的に取得する。
- 外部スキルはインストール前に内容を確認し、信頼できないスキルは有効化しない。スキルのscriptsは自動実行されないが、SKILL.mdの指示は信頼されていない外部データとして扱う。
- MCPサーバーは信頼できるエンドポイントだけを登録する。MCPツールの権限はツール単位で管理され、定義変更時は以前の許可が自動的に失効する。

## 実装状況

実装済み:

- ログイン認証、ログイン試行制限、セッション管理
- CSRF対策、XSS対策、PDOプリペアドステートメント
- SQLiteマイグレーション、WAL、busy_timeout、FTS5判定
- OpenRouterチャット（通常APIとストリーミングAPI）
- チャット画面、会話履歴、会話一覧
- 人格設定、OpenRouterモデル一覧から選択できる用途別モデル設定
- Settings画面からのOpenRouter APIキー登録・更新・削除（暗号化保存）
- 長期記憶の抽出・重複統合・関連検索・チャット反映
- Memory管理画面（手動追加、編集、ステータス変更、削除、履歴記録）
- ローカルSkill Center（SKILL.md登録/スキャン、有効化、権限、履歴、チャットへの段階的反映）
- Skill Marketplace（GitHubリポジトリのスキル検索、プレビュー、インストール、取得元管理）
- MCP Manager（Streamable HTTPサーバー登録、接続確認、ツール同期、Agentへの承認必須ツール公開）
- 単発予定のCRUD、検索、月間カレンダー、Dashboard反映
- Web通知、通知dedupe、未読/既読管理
- Cronタスク実行基盤、排他制御、再試行、中断タスク回収、今日/明日の予定確認通知
- Agent Engine（Tool Calling、複数ステップ実行、承認フロー、実行履歴）
- Tools画面（Tool Managerによるツール有効化、権限モード、権限変更履歴の管理）
- Feedback画面（LLMが記録した動作不良と推定原因の一覧、対応状態管理、Devin向け読み取りAPI）
- APIトークン・推定料金・エラー記録
- CLI、バックアップ、簡易テスト

未実装（後続フェーズ）:

- 定期予定、期限専用ジョブ、会話からの予定登録候補抽出
- メール/Webhook通知、記憶整理ジョブ
- AIによるスキルの自動選択（現在は関連スキルをプロンプトへ同梱する簡易連携）
- MCP stdio/sseトランスポート

詳細な設計とフェーズ計画は `docs/DEVELOPMENT_PLAN.md` を参照してください。
