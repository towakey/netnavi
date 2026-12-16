<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class NotificationRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createWeb(int $userId, string $type, string $title, string $body, array $payload, ?string $dedupeKey, string $now): ?int
    {
        if ($dedupeKey !== null && $this->findIdByDedupeKey($dedupeKey) !== null) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO notifications (user_id, channel, notification_type, title, body, payload_json, status, dedupe_key, scheduled_at, sent_at)
             VALUES (:user_id, :channel, :type, :title, :body, :payload, :status, :dedupe_key, :scheduled_at, :sent_at)'
        );
        try {
            $stmt->execute([
                'user_id' => $userId,
                'channel' => 'web',
                'type' => $type,
                'title' => mb_substr($title, 0, 160),
                'body' => mb_substr($body, 0, 4000),
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status' => 'sent',
                'dedupe_key' => $dedupeKey,
                'scheduled_at' => $now,
                'sent_at' => $now,
            ]);
        } catch (\PDOException $e) {
            if ($dedupeKey !== null && $this->findIdByDedupeKey($dedupeKey) !== null) {
                return null;
            }
            throw $e;
        }

        return (int)$this->pdo->lastInsertId();
    }

    public function unreadForUser(int $userId, int $limit = 5): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM notifications
             WHERE user_id = :user_id AND channel = 'web' AND status = 'sent' AND read_at IS NULL
             ORDER BY id DESC LIMIT :limit"
        );
        $stmt->bindValue('user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function countUnread(int $userId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND channel = 'web' AND status = 'sent' AND read_at IS NULL"
        );
        $stmt->execute(['user_id' => $userId]);

        return (int)$stmt->fetchColumn();
    }

    public function markAllRead(int $userId, string $readAt): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE notifications SET read_at = :read_at
             WHERE user_id = :user_id AND channel = 'web' AND status = 'sent' AND read_at IS NULL"
        );
        $stmt->execute(['read_at' => $readAt, 'user_id' => $userId]);

        return $stmt->rowCount();
    }

    private function findIdByDedupeKey(string $dedupeKey): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM notifications WHERE dedupe_key = :dedupe_key');
        $stmt->execute(['dedupe_key' => $dedupeKey]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int)$id;
    }
}
