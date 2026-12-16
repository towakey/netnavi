<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class AgentRunRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createRun(int $userId, string $objective, string $triggerType, int $maxSteps): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO agent_runs (user_id, trigger_type, objective, status, max_steps, started_at)
             VALUES (:user_id, :trigger_type, :objective, 'running', :max_steps, CURRENT_TIMESTAMP)"
        );
        $stmt->execute([
            'user_id' => $userId,
            'trigger_type' => $triggerType,
            'objective' => $objective,
            'max_steps' => $maxSteps,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    public function findForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM agent_runs WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function listForUser(int $userId, int $limit = 20): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM agent_runs WHERE user_id = :user_id ORDER BY id DESC LIMIT :limit');
        $stmt->bindValue('user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue('limit', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function setStatus(int $id, string $status): void
    {
        $stmt = $this->pdo->prepare('UPDATE agent_runs SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->execute(['status' => $status, 'id' => $id]);
    }

    public function setWaitingApproval(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE agent_runs SET status = 'waiting_approval', approval_required = 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);
    }

    public function complete(int $id, string $result, int $currentStep): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE agent_runs SET status = 'completed', result = :result, current_step = :step, finished_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id"
        );
        $stmt->execute(['result' => $result, 'step' => $currentStep, 'id' => $id]);
    }

    public function fail(int $id, string $error, int $currentStep): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE agent_runs SET status = 'failed', error_message = :error, current_step = :step, finished_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id"
        );
        $stmt->execute(['error' => mb_substr($error, 0, 1000), 'step' => $currentStep, 'id' => $id]);
    }

    public function cancel(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE agent_runs SET status = 'cancelled', finished_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id AND status IN ('waiting_approval', 'running', 'pending')"
        );
        $stmt->execute(['id' => $id, 'user_id' => $userId]);

        return $stmt->rowCount() > 0;
    }

    public function approve(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE agent_runs SET status = 'running', approved_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id AND status = 'waiting_approval'"
        );
        $stmt->execute(['id' => $id, 'user_id' => $userId]);

        return $stmt->rowCount() > 0;
    }

    public function addStep(int $runId, int $stepNumber, string $actionType, ?string $toolId, ?array $input, string $status): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO agent_run_steps (agent_run_id, step_number, action_type, tool_id, input_json, status)
             VALUES (:run_id, :step_number, :action_type, :tool_id, :input_json, :status)'
        );
        $stmt->execute([
            'run_id' => $runId,
            'step_number' => $stepNumber,
            'action_type' => $actionType,
            'tool_id' => $toolId,
            'input_json' => $input === null ? null : json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => $status,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    public function finishStep(int $stepId, string $status, ?array $output, ?string $error): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE agent_run_steps SET status = :status, output_json = :output, error_message = :error, finished_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );
        $stmt->execute([
            'status' => $status,
            'output' => $output === null ? null : json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'error' => $error === null ? null : mb_substr($error, 0, 1000),
            'id' => $stepId,
        ]);
    }

    public function stepsForRun(int $runId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM agent_run_steps WHERE agent_run_id = :run_id ORDER BY step_number, id');
        $stmt->execute(['run_id' => $runId]);

        return $stmt->fetchAll();
    }

    public function pendingApprovalStep(int $runId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM agent_run_steps WHERE agent_run_id = :run_id AND status = 'pending' AND action_type = 'tool_call'
             ORDER BY id LIMIT 1"
        );
        $stmt->execute(['run_id' => $runId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function maxStepNumber(int $runId): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(step_number), 0) FROM agent_run_steps WHERE agent_run_id = :run_id');
        $stmt->execute(['run_id' => $runId]);

        return (int)$stmt->fetchColumn();
    }
}
