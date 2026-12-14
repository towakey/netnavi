<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

final class Database
{
    public static function connect(string $path, int $busyTimeoutMs = 5000): PDO
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = ' . max(0, $busyTimeoutMs));
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');

        return $pdo;
    }

    public static function backup(PDO $pdo, string $destination): void
    {
        $directory = dirname($destination);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        if (file_exists($destination)) {
            throw new \RuntimeException('バックアップ先ファイルが既に存在します。');
        }

        $escaped = str_replace("'", "''", $destination);
        $pdo->exec("VACUUM INTO '{$escaped}'");
    }
}
