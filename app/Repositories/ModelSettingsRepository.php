<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ModelSettingsRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function all(): array
    {
        return $this->pdo
            ->query("SELECT * FROM model_settings ORDER BY CASE purpose
                WHEN 'chat' THEN 1 WHEN 'memory' THEN 2 WHEN 'analysis' THEN 3 WHEN 'task' THEN 4 WHEN 'skill' THEN 5 ELSE 99 END")
            ->fetchAll();
    }

    public function forPurpose(string $purpose): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM model_settings WHERE purpose = :purpose AND enabled = 1');
        $stmt->execute(['purpose' => $purpose]);
        $model = $stmt->fetch();
        if ($model !== false) {
            return $model;
        }

        $fallback = $this->pdo->query('SELECT * FROM model_settings WHERE enabled = 1 ORDER BY id LIMIT 1')->fetch();
        return $fallback === false ? null : $fallback;
    }

    public function update(int $id, array $data): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE model_settings SET
                model_id = :model_id,
                display_name = :display_name,
                is_free = :is_free,
                input_cost_per_1m = :input_cost,
                output_cost_per_1m = :output_cost,
                enabled = :enabled,
                fallback_model_id = :fallback_model_id,
                fallback_enabled = :fallback_enabled,
                updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $id,
            'model_id' => trim((string)$data['model_id']),
            'display_name' => trim((string)$data['display_name']),
            'is_free' => !empty($data['is_free']) ? 1 : 0,
            'input_cost' => max(0.0, (float)$data['input_cost_per_1m']),
            'output_cost' => max(0.0, (float)$data['output_cost_per_1m']),
            'enabled' => !empty($data['enabled']) ? 1 : 0,
            'fallback_model_id' => trim((string)($data['fallback_model_id'] ?? '')) !== '' ? trim((string)($data['fallback_model_id'] ?? '')) : null,
            'fallback_enabled' => !empty($data['fallback_enabled']) ? 1 : 0,
        ]);
    }
}
