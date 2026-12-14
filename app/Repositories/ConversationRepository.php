<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ConversationRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(int $userId, string $title, string $modelPurpose = 'chat'): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO conversations (user_id, title, model_purpose, last_message_at)
             VALUES (:user_id, :title, :model_purpose, CURRENT_TIMESTAMP)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'title' => mb_substr(trim($title), 0, 120),
            'model_purpose' => $modelPurpose,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    public function listByUser(int $userId, int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM conversations
             WHERE user_id = :user_id AND status = :status
             ORDER BY COALESCE(last_message_at, updated_at) DESC
             LIMIT :limit'
        );
        $stmt->bindValue('user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue('status', 'active');
        $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function latestForUser(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM conversations
             WHERE user_id = :user_id AND status = :status
             ORDER BY COALESCE(last_message_at, updated_at) DESC
             LIMIT 1'
        );
        $stmt->execute(['user_id' => $userId, 'status' => 'active']);
        $conversation = $stmt->fetch();
        return $conversation === false ? null : $conversation;
    }

    public function findForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM conversations WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $conversation = $stmt->fetch();
        return $conversation === false ? null : $conversation;
    }

    public function touch(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE conversations SET updated_at = CURRENT_TIMESTAMP, last_message_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
    }

    public function countByUser(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM conversations WHERE user_id = :user_id');
        $stmt->execute(['user_id' => $userId]);
        return (int)$stmt->fetchColumn();
    }
}
