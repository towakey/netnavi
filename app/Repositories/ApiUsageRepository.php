<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ApiUsageRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO api_usage (
                user_id, conversation_id, message_id, purpose, requested_model_id, actual_model_id,
                prompt_tokens, completion_tokens, total_tokens, estimated_cost, usage_source, status, error_message,
                retry_count, meta_json
             ) VALUES (
                :user_id, :conversation_id, :message_id, :purpose, :requested_model_id, :actual_model_id,
                :prompt_tokens, :completion_tokens, :total_tokens, :estimated_cost, :usage_source, :status, :error_message,
                :retry_count, :meta_json
             )'
        );
        $stmt->execute([
            'user_id' => $data['user_id'] ?? null,
            'conversation_id' => $data['conversation_id'] ?? null,
            'message_id' => $data['message_id'] ?? null,
            'purpose' => $data['purpose'],
            'requested_model_id' => $data['requested_model_id'],
            'actual_model_id' => $data['actual_model_id'] ?? null,
            'prompt_tokens' => $data['prompt_tokens'] ?? null,
            'completion_tokens' => $data['completion_tokens'] ?? null,
            'total_tokens' => $data['total_tokens'] ?? null,
            'estimated_cost' => $data['estimated_cost'] ?? null,
            'usage_source' => $data['usage_source'] ?? 'api',
            'status' => $data['status'] ?? 'success',
            'error_message' => isset($data['error_message']) ? mb_substr((string)$data['error_message'], 0, 1000) : null,
            'retry_count' => (int)($data['retry_count'] ?? 0),
            'meta_json' => isset($data['meta']) ? json_encode($data['meta'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    public function totalsByUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS requests,
                    COALESCE(SUM(total_tokens), 0) AS tokens,
                    COALESCE(SUM(estimated_cost), 0) AS cost
             FROM api_usage WHERE user_id = :user_id AND status = 'success'"
        );
        $stmt->execute(['user_id' => $userId]);
        $totals = $stmt->fetch();

        return $totals === false ? ['requests' => 0, 'tokens' => 0, 'cost' => 0] : $totals;
    }
}
