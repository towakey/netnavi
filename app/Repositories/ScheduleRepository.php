<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ScheduleRepository
{
    public const STATUSES = ['active', 'completed', 'cancelled'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(int $userId, array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO schedules (user_id, title, description, location, start_at, end_at, all_day, recurrence_rule, status, source_type, source_id)
             VALUES (:user_id, :title, :description, :location, :start_at, :end_at, :all_day, :recurrence_rule, :status, :source_type, :source_id)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'title' => $data['title'],
            'description' => $data['description'],
            'location' => $data['location'],
            'start_at' => $data['start_at'],
            'end_at' => $data['end_at'],
            'all_day' => $data['all_day'] ? 1 : 0,
            'recurrence_rule' => $data['recurrence_rule'],
            'status' => $data['status'],
            'source_type' => $data['source_type'] ?? 'manual',
            'source_id' => $data['source_id'] ?? null,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    public function updateForUser(int $id, int $userId, array $data): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE schedules SET
                title = :title,
                description = :description,
                location = :location,
                start_at = :start_at,
                end_at = :end_at,
                all_day = :all_day,
                recurrence_rule = :recurrence_rule,
                status = :status,
                updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute([
            'id' => $id,
            'user_id' => $userId,
            'title' => $data['title'],
            'description' => $data['description'],
            'location' => $data['location'],
            'start_at' => $data['start_at'],
            'end_at' => $data['end_at'],
            'all_day' => $data['all_day'] ? 1 : 0,
            'recurrence_rule' => $data['recurrence_rule'],
            'status' => $data['status'],
        ]);

        return $stmt->rowCount() > 0;
    }

    public function deleteForUser(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM schedules WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);

        return $stmt->rowCount() > 0;
    }

    public function findForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM schedules WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $schedule = $stmt->fetch();

        return $schedule === false ? null : $schedule;
    }

    public function listForUser(int $userId, string $scope, ?string $status, ?string $query, string $now, int $limit = 100): array
    {
        $where = ['user_id = :user_id'];
        $params = ['user_id' => $userId];
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        if ($scope === 'upcoming') {
            $where[] = 'COALESCE(end_at, start_at) >= :now';
            $params['now'] = $now;
        } elseif ($scope === 'past') {
            $where[] = 'COALESCE(end_at, start_at) < :now';
            $params['now'] = $now;
        }
        if ($query !== null && trim($query) !== '') {
            $where[] = '(title LIKE :query OR description LIKE :query OR location LIKE :query)';
            $params['query'] = '%' . trim($query) . '%';
        }

        $sql = 'SELECT * FROM schedules WHERE ' . implode(' AND ', $where) . ' ORDER BY start_at ASC LIMIT :limit';
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function between(int $userId, string $startAt, string $endAt): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM schedules
             WHERE user_id = :user_id
               AND status != 'cancelled'
               AND start_at <= :end_at
               AND COALESCE(end_at, start_at) >= :start_at
             ORDER BY start_at ASC, id ASC"
        );
        $stmt->execute([
            'user_id' => $userId,
            'start_at' => $startAt,
            'end_at' => $endAt,
        ]);

        return $stmt->fetchAll();
    }

    public function forDate(int $userId, string $date): array
    {
        return $this->between($userId, $date . ' 00:00:00', $date . ' 23:59:59');
    }

    public function countsByStatus(int $userId): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        $stmt = $this->pdo->prepare('SELECT status, COUNT(*) AS count FROM schedules WHERE user_id = :user_id GROUP BY status');
        $stmt->execute(['user_id' => $userId]);
        foreach ($stmt->fetchAll() as $row) {
            $counts[(string)$row['status']] = (int)$row['count'];
        }

        return $counts;
    }
}
