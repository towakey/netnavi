<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ScheduledTaskRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(int $userId, string $taskName, string $taskType, array $payload, ?string $runAt, ?string $recurrenceRule, ?string $nextRunAt, int $priority = 0, int $maxAttempts = 3): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO scheduled_tasks (user_id, task_name, task_type, payload_json, run_at, recurrence_rule, priority, next_run_at, max_attempts)
             VALUES (:user_id, :task_name, :task_type, :payload_json, :run_at, :recurrence_rule, :priority, :next_run_at, :max_attempts)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'task_name' => mb_substr($taskName, 0, 160),
            'task_type' => mb_substr($taskType, 0, 80),
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'run_at' => $runAt,
            'recurrence_rule' => $recurrenceRule,
            'priority' => $priority,
            'next_run_at' => $nextRunAt,
            'max_attempts' => max(1, $maxAttempts),
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM scheduled_tasks WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $task = $stmt->fetch();

        return $task === false ? null : $task;
    }

    public function findForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM scheduled_tasks WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $task = $stmt->fetch();

        return $task === false ? null : $task;
    }

    public function findByType(int $userId, string $taskType): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM scheduled_tasks WHERE user_id = :user_id AND task_type = :task_type ORDER BY id LIMIT 1');
        $stmt->execute(['user_id' => $userId, 'task_type' => $taskType]);
        $task = $stmt->fetch();

        return $task === false ? null : $task;
    }

    public function listForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM scheduled_tasks WHERE user_id = :user_id ORDER BY COALESCE(next_run_at, run_at, created_at) ASC, id ASC'
        );
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll();
    }

    public function recoverStaleRunning(string $staleBefore, string $now): int
    {
        $this->pdo->beginTransaction();
        try {
            $failExecutions = $this->pdo->prepare(
                "UPDATE task_executions
                 SET status = 'failed', error_message = 'ワーカーが中断したため再実行待ちへ戻しました。', finished_at = :now
                 WHERE status = 'running'
                   AND scheduled_task_id IN (
                       SELECT id FROM scheduled_tasks WHERE status = 'running' AND locked_at IS NOT NULL AND locked_at < :stale_before
                   )"
            );
            $failExecutions->execute(['now' => $now, 'stale_before' => $staleBefore]);

            $recover = $this->pdo->prepare(
                "UPDATE scheduled_tasks
                 SET status = CASE WHEN attempts >= max_attempts THEN 'failed' ELSE 'pending' END,
                     next_run_at = CASE WHEN attempts >= max_attempts THEN NULL ELSE :now END,
                     locked_at = NULL,
                     locked_by = NULL,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE status = 'running' AND locked_at IS NOT NULL AND locked_at < :stale_before"
            );
            $recover->execute(['now' => $now, 'stale_before' => $staleBefore]);
            $count = $recover->rowCount();
            $this->pdo->commit();

            return $count;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function claimDue(string $now, string $workerId): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                "SELECT * FROM scheduled_tasks
                 WHERE status = 'pending'
                   AND COALESCE(next_run_at, run_at) IS NOT NULL
                   AND COALESCE(next_run_at, run_at) <= :now
                 ORDER BY priority DESC, COALESCE(next_run_at, run_at) ASC, id ASC
                 LIMIT 1"
            );
            $stmt->execute(['now' => $now]);
            $task = $stmt->fetch();
            if ($task === false) {
                $this->pdo->commit();
                return null;
            }

            $update = $this->pdo->prepare(
                "UPDATE scheduled_tasks
                 SET status = 'running', locked_at = :now, locked_by = :worker, attempts = attempts + 1, last_run_at = :now, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND status = 'pending'"
            );
            $update->execute([
                'now' => $now,
                'worker' => mb_substr($workerId, 0, 80),
                'id' => (int)$task['id'],
            ]);
            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return null;
            }

            $execution = $this->pdo->prepare(
                "INSERT INTO task_executions (scheduled_task_id, status, started_at) VALUES (:task_id, 'running', :now)"
            );
            $execution->execute(['task_id' => (int)$task['id'], 'now' => $now]);
            $executionId = (int)$this->pdo->lastInsertId();
            $this->pdo->commit();

            $task['attempts'] = (int)$task['attempts'] + 1;
            $task['execution_id'] = $executionId;
            return $task;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function markRunSuccess(int $taskId, int $executionId, ?string $nextRunAt, string $result, string $finishedAt): void
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE scheduled_tasks
                 SET status = :status, next_run_at = :next_run_at, attempts = 0, locked_at = NULL, locked_by = NULL, last_run_at = :finished_at, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id"
            );
            $stmt->execute([
                'status' => $nextRunAt === null ? 'completed' : 'pending',
                'next_run_at' => $nextRunAt,
                'finished_at' => $finishedAt,
                'id' => $taskId,
            ]);
            $this->finishExecution($executionId, 'success', $result, null, $finishedAt);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function markRunFailure(int $taskId, int $executionId, string $taskStatus, ?string $nextRunAt, string $error, string $finishedAt): void
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE scheduled_tasks
                 SET status = :status, next_run_at = :next_run_at, locked_at = NULL, locked_by = NULL, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id'
            );
            $stmt->execute([
                'status' => $taskStatus,
                'next_run_at' => $nextRunAt,
                'id' => $taskId,
            ]);
            $this->finishExecution($executionId, 'failed', null, $error, $finishedAt);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function cancelForUser(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_tasks SET status = 'cancelled', locked_at = NULL, locked_by = NULL, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id AND status != 'running'"
        );
        $stmt->execute(['id' => $id, 'user_id' => $userId]);

        return $stmt->rowCount() > 0;
    }

    public function reactivateForUser(int $id, int $userId, string $nextRunAt): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_tasks SET status = 'pending', next_run_at = :next_run_at, attempts = 0, locked_at = NULL, locked_by = NULL, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id AND status IN ('cancelled', 'failed', 'completed')"
        );
        $stmt->execute(['id' => $id, 'user_id' => $userId, 'next_run_at' => $nextRunAt]);

        return $stmt->rowCount() > 0;
    }

    public function runNowForUser(int $id, int $userId, string $now): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_tasks SET status = 'pending', next_run_at = :now, attempts = 0, locked_at = NULL, locked_by = NULL, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id AND status IN ('pending', 'failed')"
        );
        $stmt->execute(['id' => $id, 'user_id' => $userId, 'now' => $now]);

        return $stmt->rowCount() > 0;
    }

    public function recentExecutionsForUser(int $userId, int $limit = 10): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT e.*, t.task_name, t.task_type
             FROM task_executions e
             JOIN scheduled_tasks t ON t.id = e.scheduled_task_id
             WHERE t.user_id = :user_id
             ORDER BY e.id DESC
             LIMIT :limit'
        );
        $stmt->bindValue('user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    private function finishExecution(int $executionId, string $status, ?string $result, ?string $error, string $finishedAt): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE task_executions SET status = :status, result = :result, error_message = :error, finished_at = :finished_at WHERE id = :id'
        );
        $stmt->execute([
            'status' => $status,
            'result' => $result === null ? null : mb_substr($result, 0, 4000),
            'error' => $error === null ? null : mb_substr($error, 0, 1000),
            'finished_at' => $finishedAt,
            'id' => $executionId,
        ]);
    }
}
