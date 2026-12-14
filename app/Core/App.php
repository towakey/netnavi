<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

final class App
{
    private ?PDO $db = null;
    private ?Logger $logger = null;

    public function __construct(
        private readonly string $root,
        private readonly array $config
    ) {
        $this->ensureStorageDirectories();
    }

    public function root(string $path = ''): string
    {
        return $path === '' ? $this->root : $this->root . '/' . ltrim($path, '/');
    }

    public function config(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->config;
        }

        $value = $this->config;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    public function db(): PDO
    {
        if ($this->db === null) {
            $this->db = Database::connect(
                (string)$this->config('database.path'),
                (int)$this->config('database.busy_timeout_ms', 5000)
            );
        }

        return $this->db;
    }

    public function migrate(): array
    {
        $lockPath = $this->root('storage/database/migrate.lock');
        $handle = fopen($lockPath, 'c');
        if ($handle === false) {
            throw new \RuntimeException('マイグレーションロックファイルを開けません。');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('マイグレーションロックを取得できません。');
            }
            $migrator = new Migrator($this->db(), $this->root('database/migrations'));
            return $migrator->migrate();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function logger(): Logger
    {
        if ($this->logger === null) {
            $this->logger = new Logger((string)$this->config('paths.logs'));
        }

        return $this->logger;
    }

    private function ensureStorageDirectories(): void
    {
        foreach (['storage/database', 'storage/backups', 'storage/logs', 'storage/cache', 'storage/skills'] as $directory) {
            $path = $this->root($directory);
            if (!is_dir($path)) {
                mkdir($path, 0775, true);
            }
        }
    }
}
