# NETNAVI

個人専用AIエージェント基盤です。認証、OpenRouterチャット、会話履歴、人格設定、モデル設定、API使用量記録に加え、長期記憶とローカルSkill Centerを実装しています。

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

Skill Centerでは、Agent Skills形式の `SKILL.md` を貼り付けて登録したり、`storage/skills/<skill-name>/` に配置したローカルスキルをスキャンしたりできます。スキルは有効化した場合だけチャットへ反映され、まずname/descriptionだけを一覧化し、関連度の高いスキル本文と明示参照されたテキストファイルだけを追加します。スクリプトは自動実行されません。権限設定は将来のTool実行時の許可情報として保存され、スキル更新時は無効へ戻ります。外部Marketplace検索とAI/Tool Callingによる動的選択は後続フェーズです。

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

簡易テストランナーで、マイグレーション、初期データ、会話サービス、長期記憶、ローカルスキル、API使用量記録を検証します。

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

Phase 4で定期タスク実行を実装します。Cron入口は `cron/run.php` です。

```bash
php /home/ACCOUNT/netnavi/cron/run.php
```

Windows開発環境ではCronではなく、手動実行またはタスクスケジューラを使用してください。

## セキュリティ運用

- APIキーをソースコード、JavaScript、Gitへ入れない。
- `config/env.php`、`storage/` をGitへコミットしない。
- 初期パスワードはログイン後すぐ変更する。
- 本番ではHTTPSで運用する。
- `storage/database/` のSQLiteファイルと `storage/backups/` を公開しない。
- バックアップを定期的に取得する。
- 外部スキルやMCPは後続フェーズで実装されるまで有効化しない。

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
- APIトークン・推定料金・エラー記録
- CLI、バックアップ、簡易テスト

未実装（後続フェーズ）:

- Skill Marketplace、外部スキル検索/インストール
- スケジュール管理、Cronタスク実行、通知
- Agent Loop / Tool Calling / AIによるスキル・Tool選択
- MCP接続

詳細な設計とフェーズ計画は `docs/DEVELOPMENT_PLAN.md` を参照してください。
