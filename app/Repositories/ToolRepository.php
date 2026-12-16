<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ToolRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** 内部ツール定義をDBへ同期する。enabled状態は既存行を優先する。 */
    public function syncInternal(array $tools): void
    {
        $existing = [];
        foreach ($this->pdo->query("SELECT tool_key, enabled FROM tool_definitions WHERE implementation_type = 'internal'")->fetchAll() as $row) {
            $existing[$row['tool_key']] = $row;
        }

        $insert = $this->pdo->prepare(
            "INSERT INTO tool_definitions (tool_key, name, description, input_schema_json, permission_level, implementation_type, implementation_ref, enabled)
             VALUES (:tool_key, :name, :description, :schema, :permission, 'internal', '', 1)"
        );
        $update = $this->pdo->prepare(
            'UPDATE tool_definitions SET name = :name, description = :description, input_schema_json = :schema, permission_level = :permission, updated_at = CURRENT_TIMESTAMP
             WHERE tool_key = :tool_key'
        );

        foreach ($tools as $tool) {
            $schema = json_encode($tool->inputSchema(), JSON_UNESCAPED_UNICODE);
            $params = [
                'tool_key' => $tool->key(),
                'name' => $tool->name(),
                'description' => $tool->description(),
                'schema' => $schema === false ? '{}' : $schema,
                'permission' => $tool->permissionLevel(),
            ];
            if (isset($existing[$tool->key()])) {
                $update->execute($params);
            } else {
                $insert->execute($params);
            }
        }
    }

    public function all(): array
    {
        return $this->pdo->query('SELECT * FROM tool_definitions ORDER BY implementation_type, tool_key')->fetchAll();
    }

    /** @return array<string, bool> tool_key => enabled */
    public function enabledMap(): array
    {
        $map = [];
        foreach ($this->pdo->query('SELECT tool_key, enabled FROM tool_definitions')->fetchAll() as $row) {
            $map[$row['tool_key']] = (int)$row['enabled'] === 1;
        }

        return $map;
    }

    public function findByKey(string $key): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tool_definitions WHERE tool_key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function setEnabled(int $id, bool $enabled): bool
    {
        $stmt = $this->pdo->prepare('UPDATE tool_definitions SET enabled = :enabled, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->execute(['enabled' => $enabled ? 1 : 0, 'id' => $id]);

        return $stmt->rowCount() > 0;
    }
}
