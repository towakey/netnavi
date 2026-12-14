<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

final class Migrator
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $migrationsPath
    ) {
    }

    /** @return string[] 実行したマイグレーション名 */
    public function migrate(): array
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                migration TEXT PRIMARY KEY,
                applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $applied = array_column(
            $this->pdo->query('SELECT migration FROM schema_migrations')->fetchAll(),
            'migration'
        );
        $appliedMap = array_fill_keys($applied, true);
        $files = glob(rtrim($this->migrationsPath, '/') . '/*.sql') ?: [];
        sort($files);

        $ran = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (isset($appliedMap[$name])) {
                continue;
            }

            $sql = file_get_contents($file);
            if ($sql === false || trim($sql) === '') {
                throw new \RuntimeException("マイグレーションを読み込めません: {$name}");
            }

            $this->pdo->beginTransaction();
            try {
                $this->pdo->exec($sql);
                $stmt = $this->pdo->prepare('INSERT INTO schema_migrations (migration) VALUES (:migration)');
                $stmt->execute(['migration' => $name]);
                $this->pdo->commit();
                $ran[] = $name;
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw new \RuntimeException("マイグレーション {$name} に失敗しました: {$e->getMessage()}", 0, $e);
            }
        }

        $this->initializeOptionalFts();

        return $ran;
    }

    private function initializeOptionalFts(): void
    {
        if (!$this->tableExists('system_settings')) {
            return;
        }

        $enabled = '0';
        try {
            $this->pdo->exec(
                'CREATE VIRTUAL TABLE IF NOT EXISTS memory_fts USING fts5(
                    memory_id UNINDEXED,
                    title,
                    content,
                    category
                )'
            );
            $enabled = '1';
        } catch (\Throwable) {
            $enabled = '0';
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO system_settings (setting_key, setting_value)
             VALUES (:key, :value)
             ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value'
        );
        $stmt->execute(['key' => 'memory_fts_enabled', 'value' => $enabled]);
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->pdo->prepare("SELECT name FROM sqlite_master WHERE type IN ('table', 'view') AND name = :name");
        $stmt->execute(['name' => $table]);
        return $stmt->fetchColumn() !== false;
    }
}
