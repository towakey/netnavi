<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class PersonalityRepository
{
    private const FIELDS = [
        'name',
        'base_personality',
        'tone',
        'response_style',
        'behavior_policy',
        'relationship',
        'behavior_constraints',
        'custom_instructions',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function active(): ?array
    {
        $personality = $this->pdo
            ->query('SELECT * FROM agent_personality WHERE is_active = 1 ORDER BY id LIMIT 1')
            ->fetch();

        return $personality === false ? null : $personality;
    }

    public function updateActive(array $data): void
    {
        $active = $this->active();
        if ($active === null) {
            throw new \RuntimeException('有効な人格設定がありません。');
        }

        $sets = [];
        $params = ['id' => (int)$active['id']];
        foreach (self::FIELDS as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $sets[] = $field . ' = :' . $field;
            $params[$field] = trim((string)$data[$field]);
        }

        if ($sets === []) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE agent_personality SET ' . implode(', ', $sets) . ', updated_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $stmt->execute($params);
    }
}
