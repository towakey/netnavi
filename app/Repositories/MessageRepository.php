<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class MessageRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(int $conversationId, string $role, string $content, ?string $modelId = null, ?int $tokenCount = null, string $status = 'complete'): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO messages (conversation_id, role, content, token_count, model_id, status)
             VALUES (:conversation_id, :role, :content, :token_count, :model_id, :status)'
        );
        $stmt->execute([
            'conversation_id' => $conversationId,
            'role' => $role,
            'content' => $content,
            'token_count' => $tokenCount,
            'model_id' => $modelId,
            'status' => $status,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    public function listByConversation(int $conversationId, int $limit = 200): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM (
                SELECT * FROM messages WHERE conversation_id = :conversation_id ORDER BY id DESC LIMIT :limit
             ) ORDER BY id ASC'
        );
        $stmt->bindValue('conversation_id', $conversationId, PDO::PARAM_INT);
        $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function countByUser(int $userId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM messages m
             INNER JOIN conversations c ON c.id = m.conversation_id
             WHERE c.user_id = :user_id'
        );
        $stmt->execute(['user_id' => $userId]);
        return (int)$stmt->fetchColumn();
    }
}
