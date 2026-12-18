<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class PermissionRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findMode(int $userId, string $toolKey): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tool_permissions WHERE user_id = :user AND tool_key = :tool');
        $stmt->execute(['user' => $userId, 'tool' => $toolKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function upsertMode(int $userId, string $toolKey, string $mode, string $definitionHash): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO tool_permissions (user_id, tool_key, mode, definition_hash, created_at, updated_at)
             VALUES (:user, :tool, :mode, :hash, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             ON CONFLICT (user_id, tool_key) DO UPDATE SET mode = :mode, definition_hash = :hash, updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute(['user' => $userId, 'tool' => $toolKey, 'mode' => $mode, 'hash' => $definitionHash]);
    }

    public function deleteMode(int $userId, string $toolKey): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM tool_permissions WHERE user_id = :user AND tool_key = :tool');
        $stmt->execute(['user' => $userId, 'tool' => $toolKey]);
    }

    /** ツール定義の変更時に全ユーザーの権限をリセットする */
    public function deleteForTool(string $toolKey): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM tool_permissions WHERE tool_key = :tool');
        $stmt->execute(['tool' => $toolKey]);
    }

    public function deleteForTools(array $toolKeys): void
    {
        if ($toolKeys === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($toolKeys), '?'));
        $stmt = $this->pdo->prepare('DELETE FROM tool_permissions WHERE tool_key IN (' . $placeholders . ')');
        $stmt->execute(array_values($toolKeys));
    }

    public function addHistory(int $userId, string $toolKey, ?string $oldMode, string $newMode): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO tool_permission_history (user_id, tool_key, old_mode, new_mode) VALUES (:user, :tool, :old, :new)'
        );
        $stmt->execute(['user' => $userId, 'tool' => $toolKey, 'old' => $oldMode, 'new' => $newMode]);
    }

    /** @return array<int, array> ユーザーの権限変更履歴（新しい順） */
    public function history(int $userId, int $limit = 30): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM tool_permission_history WHERE user_id = :user ORDER BY id DESC LIMIT ' . max(1, $limit)
        );
        $stmt->execute(['user' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, array> tool_keyをキーとした権限行マップ */
    public function allForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tool_permissions WHERE user_id = :user');
        $stmt->execute(['user' => $userId]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(string)$row['tool_key']] = $row;
        }

        return $map;
    }
}
