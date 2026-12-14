<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI専用です。');
}

use App\Core\Database;
use App\Repositories\UserRepository;

$app = require dirname(__DIR__) . '/app/bootstrap.php';

$command = $argv[1] ?? 'help';

try {
    match ($command) {
        'migrate' => commandMigrate($app),
        'create-user' => commandCreateUser($app, array_slice($argv, 2)),
        'backup' => commandBackup($app, $argv[2] ?? null),
        'verify' => commandVerify(),
        'help', '--help', '-h' => commandHelp(),
        default => throw new InvalidArgumentException("不明なコマンドです: {$command}"),
    };
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

function commandMigrate(App\Core\App $app): void
{
    $ran = $app->migrate();
    echo $ran === []
        ? "マイグレーションは最新です。\n"
        : '適用しました: ' . implode(', ', $ran) . "\n";
}

function commandCreateUser(App\Core\App $app, array $args): void
{
    $app->migrate();
    $username = $args[0] ?? null;
    if (!is_string($username) || !preg_match('/\A[A-Za-z0-9_.-]{3,40}\z/', $username)) {
        throw new InvalidArgumentException('使用法: php bin/netnavi.php create-user <username> [display_name]');
    }

    $displayName = isset($args[1]) && trim((string)$args[1]) !== '' ? trim((string)$args[1]) : $username;
    $password = base64url(random_bytes(15));

    $users = new UserRepository($app->db());
    if ($users->findByUsername($username) !== null) {
        throw new InvalidArgumentException('そのユーザー名は既に存在します。');
    }

    $role = $users->count() === 0 ? 'admin' : 'user';
    $id = $users->create($username, password_hash($password, PASSWORD_DEFAULT), $displayName, $role);

    echo "ユーザーを作成しました: {$username} (id={$id}, role={$role})\n";
    echo "初期パスワード: {$password}\n";
    echo "このパスワードは再表示されません。ログイン後に変更してください。\n";
}

function commandBackup(App\Core\App $app, ?string $destination): void
{
    $app->migrate();
    if ($destination === null || trim($destination) === '') {
        $destination = $app->root('storage/backups/netnavi-' . date('Ymd-His') . '.sqlite');
    }

    Database::backup($app->db(), $destination);
    echo "バックアップを作成しました: {$destination}\n";
}

function commandVerify(): void
{
    echo 'PHP: ' . PHP_VERSION . "\n";
    echo 'PDO_SQLite: ' . (extension_loaded('pdo_sqlite') ? 'yes' : 'no') . "\n";

    $file = sys_get_temp_dir() . '/netnavi-check-' . bin2hex(random_bytes(4)) . '.sqlite';
    $pdo = new PDO('sqlite:' . $file);
    echo 'SQLite: ' . $pdo->query('select sqlite_version()')->fetchColumn() . "\n";
    $pdo->exec('PRAGMA journal_mode=WAL');
    echo 'WAL: ' . $pdo->query('PRAGMA journal_mode')->fetchColumn() . "\n";
    try {
        $pdo->exec('CREATE VIRTUAL TABLE fts_check USING fts5(x)');
        echo "FTS5: yes\n";
    } catch (Throwable) {
        echo "FTS5: no\n";
    }
    $pdo = null;
    @unlink($file);
    @unlink($file . '-wal');
    @unlink($file . '-shm');
}

function commandHelp(): void
{
    echo <<<'TXT'
NETNAVI CLI

使用法:
  php bin/netnavi.php migrate                 マイグレーション実行
  php bin/netnavi.php create-user <username>  初期パスワードを自動生成してユーザー作成
  php bin/netnavi.php backup [path]           SQLiteバックアップ作成
  php bin/netnavi.php verify                  PHP/SQLite/FTS5/WAL確認

TXT;
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}
