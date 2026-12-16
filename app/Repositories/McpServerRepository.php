<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class McpServerRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(string $name, string $endpoint, string $authType, string $authSecretRef): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO mcp_servers (name, transport, endpoint, auth_type, auth_secret_ref, enabled, status)
             VALUES (:name, 'http', :endpoint, :auth_type, :auth_secret_ref, 0, 'unknown')"
        );
        $stmt->execute([
            'name' => $name,
            'endpoint' => $endpoint,
            'auth_type' => $authType,
            'auth_secret_ref' => $authSecretRef,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    public function all(): array
    {
        return $this->pdo->query('SELECT * FROM mcp_servers ORDER BY id')->fetchAll();
    }

    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mcp_servers WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE mcp_servers SET enabled = :enabled, status = CASE WHEN :enabled_int = 0 THEN 'disabled' ELSE status END, updated_at = CURRENT_TIMESTAMP WHERE id = :id"
        );
        $stmt->execute(['enabled' => $enabled ? 1 : 0, 'enabled_int' => $enabled ? 1 : 0, 'id' => $id]);
    }

    public function recordStatus(int $id, string $status, ?string $error): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE mcp_servers SET status = :status, last_error = :error, last_connected_at = CASE WHEN :ok = 1 THEN CURRENT_TIMESTAMP ELSE last_connected_at END, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );
        $stmt->execute([
            'status' => $status,
            'error' => $error === null ? null : mb_substr($error, 0, 500),
            'ok' => $status === 'connected' ? 1 : 0,
            'id' => $id,
        ]);
    }

    public function updateSecretRef(int $id, string $secretRef): void
    {
        $stmt = $this->pdo->prepare('UPDATE mcp_servers SET auth_secret_ref = :ref, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->execute(['ref' => $secretRef, 'id' => $id]);
    }

    public function delete(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM mcp_servers WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }
}
