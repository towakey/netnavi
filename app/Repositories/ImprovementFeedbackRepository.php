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

    public function latestForUser(int $userId, int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT * FROM improvement_feedback
             WHERE user_id = :user_id
             ORDER BY id DESC
             LIMIT ' . $limit
        );
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll();
    }

    private function mask(string $value): string
    {
        $value = (string)preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer ***', $value);

        return (string)preg_replace('/sk-or-[A-Za-z0-9._\-]+/i', 'sk-or-***', $value);
    }
}
