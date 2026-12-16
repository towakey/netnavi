<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\ChatModelInterface;
use App\Repositories\AgentRunRepository;
use App\Repositories\ApiUsageRepository;
use App\Repositories\ModelSettingsRepository;
use App\Repositories\PersonalityRepository;

final class AgentService
{
    public const MAX_OBJECTIVE_LENGTH = 2000;

    public function __construct(
        private readonly AgentRunRepository $runs,
        private readonly ToolService $tools,
        private readonly ModelSettingsRepository $models,
        private readonly ApiUsageRepository $usage,
        private readonly ChatModelInterface $llm,
        private readonly PersonalityRepository $personalities,
        private readonly ?MemoryService $memoryService = null,
        private readonly ?SkillService $skillService = null,
        private readonly int $maxSteps = 8,
        private readonly int $timeBudgetSeconds = 100
    ) {
    }

    /** 新しいAgent実行を開始し、承認待ちか完了までループを進める。 */
    public function start(int $userId, string $objective): array
    {
        $objective = trim($objective);
        if ($objective === '') {
            throw new \InvalidArgumentException('依頼内容を入力してください。');
        }
        if (mb_strlen($objective) > self::MAX_OBJECTIVE_LENGTH) {
            throw new \InvalidArgumentException('依頼内容は' . self::MAX_OBJECTIVE_LENGTH . '文字以内にしてください。');
        }

        $runId = $this->runs->createRun($userId, $objective, 'manual', $this->maxSteps);
        $run = $this->runs->findForUser($runId, $userId);

        return $this->loop($userId, $run, microtime(true));
    }

    /** 承認待ちのツールを承認・拒否してループを再開する。 */
    public function resume(int $runId, int $userId, bool $approved): array
    {
        $run = $this->runs->findForUser($runId, $userId);
        if ($run === null) {
            throw new \InvalidArgumentException('実行が見つかりません。');
        }
        if ($run['status'] !== 'waiting_approval') {
            throw new \InvalidArgumentException('この実行は承認待ちではありません。');
        }

        $step = $this->runs->pendingApprovalStep($runId);
        if ($step === null) {
            throw new \RuntimeException('承認待ちのステップが見つかりません。');
        }

        if ($approved) {
            $input = json_decode((string)$step['input_json'], true);
            try {
                $output = $this->tools->execute((string)$step['tool_id'], is_array($input) ? $input : [], $userId);
                $this->runs->finishStep((int)$step['id'], 'success', $output, null);
            } catch (\Throwable $e) {
                $this->runs->finishStep((int)$step['id'], 'failed', ['error' => $e->getMessage()], $e->getMessage());
            }
            $this->runs->approve($runId, $userId);
        } else {
            $this->runs->finishStep((int)$step['id'], 'skipped', ['error' => 'ユーザーがこの操作を拒否しました。'], null);
            $this->runs->approve($runId, $userId);
        }

        $run = $this->runs->findForUser($runId, $userId);

        return $this->loop($userId, $run, microtime(true));
    }

    public function cancel(int $runId, int $userId): void
    {
        if (!$this->runs->cancel($runId, $userId)) {
            throw new \InvalidArgumentException('キャンセルできる実行が見つかりません。');
        }
    }

    public function loop(int $userId, array $run, float $startedAt): array
    {
        $runId = (int)$run['id'];
        $model = $this->models->forPurpose('analysis');
        if ($model === null) {
            $this->runs->fail($runId, '分析用モデルが設定されていません。', 0);
            throw new \RuntimeException('分析用モデルが設定されていません。Settingsで確認してください。');
        }

        try {
            $messages = $this->messagesFor($userId, $run);
            $toolsPayload = $this->tools->openAiTools();
            $stepNumber = $this->runs->maxStepNumber($runId);

            while ($stepNumber < (int)$run['max_steps']) {
                if ((microtime(true) - $startedAt) > $this->timeBudgetSeconds) {
                    $this->runs->fail($runId, '実行時間の上限を超えたため中断しました。', $stepNumber);
                    return $this->runs->findForUser($runId, $userId);
                }

                $response = $this->complete($userId, $messages, (string)$model['model_id'], $toolsPayload, $model);
                $message = is_array($response['raw']['choices'][0]['message'] ?? null)
                    ? $response['raw']['choices'][0]['message']
                    : [];
                $toolCalls = is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [];

                if ($toolCalls === []) {
                    $content = trim((string)$response['content']);
                    if ($content === '') {
                        $content = '応答を生成できませんでした。';
                    }
                    $this->runs->complete($runId, $content, $stepNumber);
                    return $this->runs->findForUser($runId, $userId);
                }

                foreach ($toolCalls as $toolCall) {
                    $stepNumber++;
                    $key = (string)($toolCall['function']['name'] ?? '');
                    $arguments = json_decode((string)($toolCall['function']['arguments'] ?? ''), true);
                    if (!is_array($arguments)) {
                        $arguments = [];
                    }

                    if (!$this->tools->has($key)) {
                        $stepId = $this->runs->addStep($runId, $stepNumber, 'tool_call', $key !== '' ? $key : 'unknown', $arguments, 'running');
                        $error = 'ツールが存在しないか無効です: ' . $key;
                        $this->runs->finishStep($stepId, 'failed', ['error' => $error], $error);
                        $messages[] = $this->assistantToolMessage($stepId, $key, $arguments);
                        $messages[] = $this->toolResultMessage($stepId, ['error' => $error]);
                        continue;
                    }

                    if ($this->tools->requiresApproval($key)) {
                        $stepId = $this->runs->addStep($runId, $stepNumber, 'tool_call', $key, $arguments, 'pending');
                        $this->runs->setWaitingApproval($runId);
                        return $this->runs->findForUser($runId, $userId);
                    }

                    $stepId = $this->runs->addStep($runId, $stepNumber, 'tool_call', $key, $arguments, 'running');
                    try {
                        $output = $this->tools->execute($key, $arguments, $userId);
                        $this->runs->finishStep($stepId, 'success', $output, null);
                    } catch (\Throwable $e) {
                        $output = ['error' => $e->getMessage()];
                        $this->runs->finishStep($stepId, 'failed', $output, $e->getMessage());
                    }
                    $messages[] = $this->assistantToolMessage($stepId, $key, $arguments);
                    $messages[] = $this->toolResultMessage($stepId, $output);

                    if ($stepNumber >= (int)$run['max_steps']) {
                        break;
                    }
                }
            }

            $this->runs->fail($runId, '最大ステップ数（' . (int)$run['max_steps'] . '）に達したため中断しました。', $stepNumber);
        } catch (\Throwable $e) {
            $current = $this->runs->findForUser($runId, $userId);
            if ($current !== null && in_array($current['status'], ['running', 'pending'], true)) {
                $this->runs->fail($runId, $e->getMessage(), (int)$current['current_step']);
            }
        }

        return $this->runs->findForUser($runId, $userId);
    }

    /** 完了済みステップからOpenAI互換のメッセージ列を再構築する。 */
    private function messagesFor(int $userId, array $run): array
    {
        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($userId, (string)$run['objective'])],
            ['role' => 'user', 'content' => (string)$run['objective']],
        ];

        foreach ($this->runs->stepsForRun((int)$run['id']) as $step) {
            if ($step['action_type'] !== 'tool_call' || $step['tool_id'] === null) {
                continue;
            }
            if (in_array($step['status'], ['success', 'failed', 'skipped'], true)) {
                $input = json_decode((string)$step['input_json'], true);
                $stepId = (int)$step['id'];
                $messages[] = $this->assistantToolMessage($stepId, (string)$step['tool_id'], is_array($input) ? $input : []);
                $output = json_decode((string)$step['output_json'], true);
                if (!is_array($output)) {
                    $output = ['error' => $step['error_message'] ?? '不明な結果です。'];
                }
                $messages[] = $this->toolResultMessage($stepId, $output);
            }
        }

        return $messages;
    }

    private function assistantToolMessage(int $stepId, string $key, array $arguments): array
    {
        $json = json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'role' => 'assistant',
            'content' => '',
            'tool_calls' => [[
                'id' => 'call_' . $stepId,
                'type' => 'function',
                'function' => ['name' => $key, 'arguments' => $json === false ? '{}' : $json],
            ]],
        ];
    }

    private function toolResultMessage(int $stepId, array $output): array
    {
        $json = json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'role' => 'tool',
            'tool_call_id' => 'call_' . $stepId,
            'content' => $json === false ? '{"error":"結果の変換に失敗しました"}' : mb_substr($json, 0, 8000),
        ];
    }

    private function systemPrompt(int $userId, string $objective): string
    {
        $sections = [
            'あなたはNETNAVIのエージェントエンジンです。ユーザーの依頼を分析し、必要な場合だけツールを使って作業を実行します。現在日時: ' . date('Y-m-d H:i'),
            'ルール:',
            '- 日付・時刻に関わる判断の前には必ずdatetime_nowで現在日時を確認する',
            '- 予定や記憶などの事実は推測せず、ツールで確認する',
            '- ツールの結果がエラーでも何度も同じ呼び出しを繰り返さない',
            '- 最終回答は日本語で、実行した内容と結果を簡潔に報告する',
            '- 依頼と関係ない操作は行わない',
        ];

        $personality = $this->personalities->active();
        if ($personality !== null) {
            $sections[] = '口調: ' . $personality['tone'];
        }
        if ($this->memoryService !== null) {
            $sections[] = $this->memoryService->contextFor($userId, $objective);
        }
        if ($this->skillService !== null) {
            $sections[] = $this->skillService->contextFor($objective);
        }

        return implode("\n", array_filter($sections, static fn (string $s): bool => trim($s) !== ''));
    }

    private function complete(int $userId, array $messages, string $modelId, array $toolsPayload, array $model): array
    {
        $options = $toolsPayload === [] ? [] : ['tools' => $toolsPayload, 'tool_choice' => 'auto'];
        try {
            $response = $this->llm->complete($messages, $modelId, $options);
        } catch (\Throwable $e) {
            $this->usage->create([
                'user_id' => $userId,
                'purpose' => 'agent',
                'requested_model_id' => $modelId,
                'status' => 'error',
                'error_message' => $e->getMessage(),
                'usage_source' => 'api',
            ]);
            throw $e;
        }

        $apiUsage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
        $promptTokens = is_numeric($apiUsage['prompt_tokens'] ?? null) ? (int)$apiUsage['prompt_tokens'] : null;
        $completionTokens = is_numeric($apiUsage['completion_tokens'] ?? null) ? (int)$apiUsage['completion_tokens'] : null;
        $cost = is_numeric($apiUsage['cost'] ?? null) ? (float)$apiUsage['cost'] : null;
        $source = 'api';
        if ($promptTokens === null || $completionTokens === null) {
            $promptTokens = $promptTokens ?? max(1, (int)ceil(mb_strlen((string)json_encode($messages)) / 4));
            $completionTokens = $completionTokens ?? max(1, (int)ceil(mb_strlen((string)$response['content']) / 4));
            $source = 'estimated';
        }
        if ($cost === null) {
            $cost = round(
                ((float)$model['input_cost_per_1m'] / 1_000_000) * $promptTokens
                + ((float)$model['output_cost_per_1m'] / 1_000_000) * $completionTokens,
                8
            );
        }
        $this->usage->create([
            'user_id' => $userId,
            'purpose' => 'agent',
            'requested_model_id' => $modelId,
            'actual_model_id' => (string)($response['model'] ?? $modelId),
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            'estimated_cost' => $cost,
            'usage_source' => $source,
            'status' => 'success',
        ]);

        return $response;
    }
}
