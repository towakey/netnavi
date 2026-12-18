<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class AgentRunRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createRun(int $userId, string $objective, string $triggerType, int $maxSteps, ?int $conversationId = null): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO agent_runs (user_id, conversation_id, trigger_type, objective, status, max_steps, started_at)
             VALUES (:user_id, :conversation_id, :trigger_type, :objective, 'running', :max_steps, CURRENT_TIMESTAMP)"
        );
        $stmt->execute([
            'user_id' => $userId,
            'conversation_id' => $conversationId,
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

    public function setWaitingApproval(int $id, int $approvalTtlSeconds = 86400): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE agent_runs SET status = 'waiting_approval', approval_required = 1,
                    approval_expires_at = datetime('now', '+' || :ttl || ' seconds'), updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status IN ('running', 'pending')"
        );
        $stmt->execute(['ttl' => $approvalTtlSeconds, 'id' => $id]);
    }

    /** 会話に紐付く承認待ちの実行を返す。 */
    public function waitingApprovalForConversation(int $conversationId, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM agent_runs WHERE conversation_id = :conversation_id AND user_id = :user_id AND status = 'waiting_approval'
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute(['conversation_id' => $conversationId, 'user_id' => $userId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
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

    /**
     * 承認待ちの実行を原子的にrunningへ戻す。期限切れ・二重承認・他人の実行はfalse。
     * ツール実行より先に必ずこのメソッドで実行権を取得すること。
     */
    public function acquireApproval(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE agent_runs SET status = 'running', approved_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id AND status = 'waiting_approval'
               AND (approval_expires_at IS NULL OR approval_expires_at > datetime('now'))"
        );
        $stmt->execute(['id' => $id, 'user_id' => $userId]);

        return $stmt->rowCount() > 0;
    }

    /** 承認待ちステップを原子的にrunningへ変更し、実行権を取得する。取得できた場合のみ行を返す。 */
    public function acquirePendingStep(int $stepId): ?array
    {
        $stmt = $this->pdo->prepare(
            "UPDATE agent_run_steps SET status = 'running' WHERE id = :id AND status = 'pending'"
        );
        $stmt->execute(['id' => $stepId]);
        if ($stmt->rowCount() === 0) {
            return null;
        }

        $fetch = $this->pdo->prepare('SELECT * FROM agent_run_steps WHERE id = :id');
        $fetch->execute(['id' => $stepId]);
        $row = $fetch->fetch();

        return $row === false ? null : $row;
    }

    /** 拒否の場合の原子的なステップ消化。pendingのままのものだけskippedへ。 */
    public function skipPendingStep(int $stepId): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE agent_run_steps SET status = 'skipped', output_json = :output, finished_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = 'pending'"
        );
        $stmt->execute([
            'id' => $stepId,
            'output' => json_encode(['error' => 'ユーザーがこの操作を拒否しました。'], JSON_UNESCAPED_UNICODE),
        ]);

        return $stmt->rowCount() > 0;
    }

    public function addStep(int $runId, int $stepNumber, string $actionType, ?string $toolId, ?array $input, string $status, ?string $authzReason = null): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO agent_run_steps (agent_run_id, step_number, action_type, tool_id, input_json, status, authz_reason)
             VALUES (:run_id, :step_number, :action_type, :tool_id, :input_json, :status, :authz_reason)'
        );
        $stmt->execute([
            'run_id' => $runId,
            'step_number' => $stepNumber,
            'action_type' => $actionType,
            'tool_id' => $toolId,
            'input_json' => $input === null ? null : json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => $status,
            'authz_reason' => $authzReason,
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

    /** @return array<string, string> tool_id => 最終実行日時（このユーザーのみ） */
    public function lastExecutionByTool(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.tool_id, MAX(s.finished_at) AS last_at
             FROM agent_run_steps s
             INNER JOIN agent_runs r ON r.id = s.agent_run_id
             WHERE r.user_id = :user AND s.tool_id IS NOT NULL AND s.finished_at IS NOT NULL
             GROUP BY s.tool_id'
        );
        $stmt->execute(['user' => $userId]);
        $map = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $map[(string)$row['tool_id']] = (string)$row['last_at'];
        }

        return $map;
    }

    public function maxStepNumber(int $runId): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(step_number), 0) FROM agent_run_steps WHERE agent_run_id = :run_id');
        $stmt->execute(['run_id' => $runId]);

        return (int)$stmt->fetchColumn();
    }
}
