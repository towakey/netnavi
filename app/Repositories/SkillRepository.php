<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class SkillRepository
{
    public const STATUSES = ['installed', 'enabled', 'disabled', 'removed'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function all(bool $includeRemoved = false): array
    {
        $sql = 'SELECT * FROM skills';
        if (!$includeRemoved) {
            $sql .= " WHERE status != 'removed'";
        }
        $sql .= " ORDER BY CASE status WHEN 'enabled' THEN 1 WHEN 'installed' THEN 2 WHEN 'disabled' THEN 3 ELSE 4 END, name";

        return $this->pdo->query($sql)->fetchAll();
    }

    public function countsByStatus(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->pdo->query('SELECT status, COUNT(*) AS count FROM skills GROUP BY status')->fetchAll() as $row) {
            $counts[(string)$row['status']] = (int)$row['count'];
        }

        return $counts;
    }

    public function enabled(): array
    {
        return $this->pdo
            ->query("SELECT * FROM skills WHERE status = 'enabled' ORDER BY name")
            ->fetchAll();
    }

    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM skills WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $skill = $stmt->fetch();

        return $skill === false ? null : $skill;
    }

    public function findByName(string $name): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM skills WHERE name = :name');
        $stmt->execute(['name' => $name]);
        $skill = $stmt->fetch();

        return $skill === false ? null : $skill;
    }

    public function upsertLocal(array $data): array
    {
        $existing = $this->findByName((string)$data['name']);
        $fields = [
            'description' => (string)$data['description'],
            'version' => (string)($data['version'] ?? ''),
            'source_type' => (string)($data['source_type'] ?? 'local'),
            'source_url' => (string)($data['source_url'] ?? ''),
            'install_path' => (string)$data['install_path'],
            'manifest_json' => json_encode($data['manifest'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'content_hash' => (string)$data['content_hash'],
        ];

        if ($existing === null) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO skills (name, description, version, source_type, source_url, install_path, manifest_json, content_hash, status)
                 VALUES (:name, :description, :version, :source_type, :source_url, :install_path, :manifest_json, :content_hash, :status)'
            );
            $stmt->execute($fields + [
                'name' => (string)$data['name'],
                'status' => 'installed',
            ]);

            return [
                'id' => (int)$this->pdo->lastInsertId(),
                'created' => true,
                'changed' => true,
                'previous' => null,
            ];
        }

        $stmt = $this->pdo->prepare(
            'UPDATE skills SET
                description = :description,
                version = :version,
                source_type = :source_type,
                source_url = :source_url,
                install_path = :install_path,
                manifest_json = :manifest_json,
                content_hash = :content_hash,
                status = CASE WHEN status = \'removed\' THEN \'installed\' ELSE status END,
                updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );
        $stmt->execute($fields + ['id' => (int)$existing['id']]);

        return [
            'id' => (int)$existing['id'],
            'created' => false,
            'changed' => (string)$existing['content_hash'] !== $fields['content_hash']
                || (string)$existing['description'] !== $fields['description']
                || (string)$existing['version'] !== $fields['version']
                || (string)$existing['status'] === 'removed',
            'previous' => $existing,
        ];
    }

    public function setStatus(int $id, string $status): bool
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('スキルステータスが不正です。');
        }

        $stmt = $this->pdo->prepare('UPDATE skills SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->execute(['id' => $id, 'status' => $status]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<string, bool> */
    public function permissionsFor(int $skillId): array
    {
        $stmt = $this->pdo->prepare('SELECT permission_key, allowed FROM skill_permissions WHERE skill_id = :skill_id');
        $stmt->execute(['skill_id' => $skillId]);
        $permissions = [];
        foreach ($stmt->fetchAll() as $row) {
            $permissions[(string)$row['permission_key']] = (bool)$row['allowed'];
        }

        return $permissions;
    }

    /** @param array<string, bool> $permissions */
    public function replacePermissions(int $skillId, array $permissions): void
    {
        $this->pdo->beginTransaction();
        try {
            $delete = $this->pdo->prepare('DELETE FROM skill_permissions WHERE skill_id = :skill_id');
            $delete->execute(['skill_id' => $skillId]);
            $insert = $this->pdo->prepare(
                'INSERT INTO skill_permissions (skill_id, permission_key, allowed) VALUES (:skill_id, :permission_key, :allowed)'
            );
            foreach ($permissions as $key => $allowed) {
                $insert->execute([
                    'skill_id' => $skillId,
                    'permission_key' => $key,
                    'allowed' => $allowed ? 1 : 0,
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function addHistory(?int $skillId, string $skillName, string $action, string $version, string $sourceType, string $sourceUrl, string $diffSummary, ?int $userId): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO skill_install_history (skill_id, skill_name, action, version, source_type, source_url, diff_summary, installed_by)
             VALUES (:skill_id, :skill_name, :action, :version, :source_type, :source_url, :diff_summary, :installed_by)'
        );
        $stmt->execute([
            'skill_id' => $skillId,
            'skill_name' => mb_substr($skillName, 0, 120),
            'action' => mb_substr($action, 0, 40),
            'version' => mb_substr($version, 0, 80),
            'source_type' => mb_substr($sourceType, 0, 40),
            'source_url' => mb_substr($sourceUrl, 0, 500),
            'diff_summary' => mb_substr($diffSummary, 0, 500),
            'installed_by' => $userId,
        ]);
    }

    public function historyFor(int $skillId, int $limit = 5): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM skill_install_history WHERE skill_id = :skill_id ORDER BY id DESC LIMIT :limit'
        );
        $stmt->bindValue('skill_id', $skillId, PDO::PARAM_INT);
        $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }
}
