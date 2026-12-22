<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ImprovementFeedbackRepository
{
    public const OPERATIONS = ['chat', 'agent', 'unknown'];
    private const MAX_LENGTH = 1000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(int $userId, string $operation, string $observedIssue, string $suspectedCause): int
    {
        $operation = strtolower(trim($operation));
        if (!in_array($operation, self::OPERATIONS, true)) {
            $operation = 'unknown';
        }
        $observedIssue = mb_substr(trim($this->mask($observedIssue)), 0, self::MAX_LENGTH);
        $suspectedCause = mb_substr(trim($this->mask($suspectedCause)), 0, self::MAX_LENGTH);
        if ($observedIssue === '' || $suspectedCause === '') {
            throw new \InvalidArgumentException('事象と推定原因は必須です。');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO improvement_feedback (user_id, operation, observed_issue, suspected_cause)
             VALUES (:user_id, :operation, :observed_issue, :suspected_cause)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'operation' => $operation,
            'observed_issue' => $observedIssue,
            'suspected_cause' => $suspectedCause,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    public function latestForUser(int $userId, int $limit = 100, ?string $status = null): array
    {
        $limit = max(1, min(200, $limit));
        $sql = 'SELECT * FROM improvement_feedback WHERE user_id = :user_id';
        $params = ['user_id' => $userId];
        if ($status !== null) {
            if (!in_array($status, ['open', 'resolved'], true)) {
                throw new \InvalidArgumentException('フィードバック状態が不正です。');
            }
            $sql .= ' AND status = :status';
            $params['status'] = $status;
        }

        $stmt = $this->pdo->prepare($sql . ' ORDER BY id DESC LIMIT ' . $limit);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public function setStatusForUser(int $userId, int $id, string $status): void
    {
        if (!in_array($status, ['open', 'resolved'], true)) {
            throw new \InvalidArgumentException('フィードバック状態が不正です。');
        }

        $stmt = $this->pdo->prepare(
            "UPDATE improvement_feedback
             SET status = :status,
                 resolved_at = CASE WHEN :status = 'resolved' THEN CURRENT_TIMESTAMP ELSE NULL END
             WHERE id = :id AND user_id = :user_id"
        );
        $stmt->execute(['status' => $status, 'id' => $id, 'user_id' => $userId]);
        if ($stmt->rowCount() !== 1) {
            throw new \InvalidArgumentException('フィードバックが見つかりません。');
        }
    }

    private function mask(string $value): string
    {
        $value = (string)preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer ***', $value);

        return (string)preg_replace('/sk-or-[A-Za-z0-9._\-]+/i', 'sk-or-***', $value);
    }
}
