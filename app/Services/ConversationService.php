<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\ChatModelInterface;
use App\Repositories\ApiUsageRepository;
use App\Repositories\ConversationRepository;
use App\Repositories\MessageRepository;
use App\Repositories\ModelSettingsRepository;
use App\Repositories\PersonalityRepository;
use PDO;

final class ConversationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ConversationRepository $conversations,
        private readonly MessageRepository $messages,
        private readonly PersonalityRepository $personalities,
        private readonly ModelSettingsRepository $models,
        private readonly ApiUsageRepository $usage,
        private readonly ChatModelInterface $llm,
        private readonly int $historyLimit,
        private readonly int $maxMessageLength,
        private readonly ?MemoryService $memoryService = null,
        private readonly ?SkillService $skillService = null
    ) {
    }

    public function sendReply(int $userId, ?int $conversationId, string $content): array
    {
        $prepared = $this->prepare($userId, $conversationId, $content);

        try {
            $response = $this->llm->complete($prepared['llm_messages'], $prepared['model']['model_id']);
        } catch (\Throwable $e) {
            $this->recordError($userId, $prepared, $e);
            throw $e;
        }

        return $this->finalizeSuccess($userId, $prepared, $response);
    }

    public function streamReply(int $userId, ?int $conversationId, string $content, callable $onDelta): array
    {
        $prepared = $this->prepare($userId, $conversationId, $content);

        try {
            $response = $this->llm->stream($prepared['llm_messages'], $prepared['model']['model_id'], $onDelta);
        } catch (\Throwable $e) {
            $this->recordError($userId, $prepared, $e);
            throw $e;
        }

        return $this->finalizeSuccess($userId, $prepared, $response);
    }

    private function prepare(int $userId, ?int $conversationId, string $content): array
    {
        $content = trim($content);
        if ($content === '') {
            throw new \InvalidArgumentException('メッセージを入力してください。');
        }
        if (mb_strlen($content) > $this->maxMessageLength) {
            throw new \InvalidArgumentException('メッセージが長すぎます。' . $this->maxMessageLength . '文字以内にしてください。');
        }

        $model = $this->models->forPurpose('chat');
        if ($model === null) {
            throw new \RuntimeException('会話用モデルが設定されていません。設定画面で確認してください。');
        }

        if ($conversationId === null) {
            $conversationId = $this->conversations->create($userId, str_limit($content, 48), 'chat');
        }

        $conversation = $this->conversations->findForUser($conversationId, $userId);
        if ($conversation === null) {
            throw new \InvalidArgumentException('指定された会話が見つかりません。');
        }

        $userMessageId = $this->messages->create((int)$conversation['id'], 'user', $content);
        $this->conversations->touch((int)$conversation['id']);

        $history = $this->messages->listByConversation((int)$conversation['id'], $this->historyLimit);
        $systemPrompt = $this->systemPrompt();
        if ($this->memoryService !== null) {
            $systemPrompt .= $this->memoryService->contextFor($userId, $content);
        }
        if ($this->skillService !== null) {
            $systemPrompt .= $this->skillService->contextFor($content);
        }
        $llmMessages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];
        foreach ($history as $message) {
            if (!in_array($message['role'], ['user', 'assistant'], true)) {
                continue;
            }
            $llmMessages[] = [
                'role' => $message['role'],
                'content' => $message['content'],
            ];
        }

        return [
            'conversation' => $conversation,
            'user_message_id' => $userMessageId,
            'llm_messages' => $llmMessages,
            'model' => $model,
            'input' => $content,
        ];
    }

    private function finalizeSuccess(int $userId, array $prepared, array $response): array
    {
        $content = trim((string)($response['content'] ?? ''));
        if ($content === '') {
            throw new \RuntimeException('モデルから空の応答が返されました。');
        }

        $usage = $this->normalizeUsage($prepared, $response);
        $conversationId = (int)$prepared['conversation']['id'];
        $actualModel = (string)($response['model'] ?? $prepared['model']['model_id']);

        $this->pdo->beginTransaction();
        try {
            $assistantMessageId = $this->messages->create(
                $conversationId,
                'assistant',
                $content,
                $actualModel,
                $usage['completion_tokens'],
                'complete'
            );
            $usageId = $this->usage->create([
                'user_id' => $userId,
                'conversation_id' => $conversationId,
                'message_id' => $assistantMessageId,
                'purpose' => 'chat',
                'requested_model_id' => $prepared['model']['model_id'],
                'actual_model_id' => $actualModel,
                'prompt_tokens' => $usage['prompt_tokens'],
                'completion_tokens' => $usage['completion_tokens'],
                'total_tokens' => $usage['total_tokens'],
                'estimated_cost' => $usage['cost'],
                'usage_source' => $usage['source'],
                'status' => 'success',
            ]);
            $this->conversations->touch($conversationId);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $memoryStats = ['created' => 0, 'updated' => 0, 'confirmed' => 0, 'candidates' => 0, 'skipped' => true, 'error' => false];
        if ($this->memoryService !== null) {
            $memoryStats = $this->memoryService->extractAndStoreSafely(
                $userId,
                $conversationId,
                (int)$prepared['user_message_id'],
                (string)$prepared['input'],
                $content
            );
        }

        return [
            'conversation_id' => $conversationId,
            'user_message_id' => $prepared['user_message_id'],
            'assistant_message_id' => $assistantMessageId,
            'usage_id' => $usageId,
            'content' => $content,
            'model' => $actualModel,
            'usage' => $usage,
            'memory' => $memoryStats,
        ];
    }

    private function normalizeUsage(array $prepared, array $response): array
    {
        $apiUsage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
        $promptTokens = $this->intOrNull($apiUsage['prompt_tokens'] ?? null);
        $completionTokens = $this->intOrNull($apiUsage['completion_tokens'] ?? null);
        $totalTokens = $this->intOrNull($apiUsage['total_tokens'] ?? null);
        $cost = $this->floatOrNull($apiUsage['cost'] ?? null);
        $source = 'api';

        if ($promptTokens === null || $completionTokens === null || $totalTokens === null) {
            $promptTokens = $promptTokens ?? $this->estimateMessagesTokens($prepared['llm_messages']);
            $completionTokens = $completionTokens ?? $this->estimateTokens((string)($response['content'] ?? ''));
            $totalTokens = $totalTokens ?? ($promptTokens + $completionTokens);
            $source = 'estimated';
        }

        if ($cost === null) {
            $inputCost = ((float)$prepared['model']['input_cost_per_1m'] / 1_000_000) * $promptTokens;
            $outputCost = ((float)$prepared['model']['output_cost_per_1m'] / 1_000_000) * $completionTokens;
            $cost = round($inputCost + $outputCost, 8);
        }

        return [
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
            'cost' => $cost,
            'source' => $source,
        ];
    }

    private function recordError(int $userId, array $prepared, \Throwable $e): void
    {
        try {
            $this->usage->create([
                'user_id' => $userId,
                'conversation_id' => (int)$prepared['conversation']['id'],
                'message_id' => null,
                'purpose' => 'chat',
                'requested_model_id' => $prepared['model']['model_id'],
                'actual_model_id' => null,
                'status' => 'error',
                'error_message' => $e->getMessage(),
                'usage_source' => 'api',
            ]);
        } catch (\Throwable) {
            // ログ記録失敗で本来の例外を隠さない。
        }
    }

    private function systemPrompt(): string
    {
        $personality = $this->personalities->active();
        if ($personality === null) {
            return 'あなたはNETNAVIです。ユーザーを丁寧に支援してください。';
        }

        $sections = [
            'あなたはNETNAVIという個人専用AIエージェントです。現在日時: ' . date('Y-m-d H:i'),
            '名前: ' . $personality['name'],
            '基本人格: ' . $personality['base_personality'],
            '口調: ' . $personality['tone'],
            '応答スタイル: ' . $personality['response_style'],
            '行動方針: ' . $personality['behavior_policy'],
            'ユーザーとの関係性: ' . $personality['relationship'],
            '行動上の制約: ' . $personality['behavior_constraints'],
        ];
        if (trim((string)$personality['custom_instructions']) !== '') {
            $sections[] = '追加指示: ' . $personality['custom_instructions'];
        }

        return implode("\n", $sections);
    }

    private function estimateMessagesTokens(array $messages): int
    {
        $total = 0;
        foreach ($messages as $message) {
            $total += $this->estimateTokens((string)($message['content'] ?? ''));
        }

        return $total;
    }

    private function estimateTokens(string $text): int
    {
        return max(1, (int)ceil(mb_strlen($text) / 4));
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int)$value : null;
    }

    private function floatOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? (float)$value : null;
    }
}
