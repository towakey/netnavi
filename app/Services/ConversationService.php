<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AgentRunRepository;
use App\Repositories\ConversationRepository;
use App\Repositories\MessageRepository;
use PDO;

/**
 * 通常チャットの受付・会話管理と、Agentループ経由の応答生成を繋ぐサービス。
 * Tool実行そのものはAgentService（共通実行基盤）へ委譲する。
 */
final class ConversationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ConversationRepository $conversations,
        private readonly MessageRepository $messages,
        private readonly AgentRunRepository $runs,
        private readonly ?MemoryService $memoryService = null,
        private readonly int $maxMessageLength = 8000
    ) {
    }

    /**
     * メッセージを保存し、共通実行基盤で応答を生成する。
     * $onEvent には ['type' => 'tool_start'|'tool_end'|'approval_wait'|...] が渡される。
     */
    public function sendReply(int $userId, ?int $conversationId, string $content, AgentService $agent, ?callable $onEvent = null): array
    {
        $prepared = $this->prepare($userId, $conversationId, $content);
        $run = $agent->startForConversation(
            $userId,
            (int)$prepared['conversation']['id'],
            $prepared['input'],
            $onEvent
        );

        return $this->finalizeRun($userId, $prepared, $run);
    }

    /** 承認・拒否後のループ再開。チャットAPIから呼ぶ。 */
    public function resumeRun(int $userId, int $runId, bool $approved, AgentService $agent, ?callable $onEvent = null): array
    {
        $before = $this->runs->findForUser($runId, $userId);
        if ($before === null) {
            throw new \InvalidArgumentException('実行が見つかりません。');
        }
        $conversationId = (int)($before['conversation_id'] ?? 0);
        if ($conversationId <= 0) {
            throw new \InvalidArgumentException('この実行は会話に紐付いていません。');
        }

        $run = $agent->resume($runId, $userId, $approved, $onEvent);

        $prepared = [
            'conversation' => $this->conversations->findForUser($conversationId, $userId),
            'user_message_id' => null,
            'input' => (string)$before['objective'],
        ];

        return $this->finalizeRun($userId, $prepared, $run);
    }

    /** 承認待ちの実行をキャンセルし、会話へ通知メッセージを残す。 */
    public function cancelRun(int $userId, int $runId, AgentService $agent): array
    {
        $before = $this->runs->findForUser($runId, $userId);
        if ($before === null || $before['conversation_id'] === null) {
            throw new \InvalidArgumentException('キャンセルできる実行が見つかりません。');
        }
        $agent->cancel($runId, $userId);

        $conversationId = (int)$before['conversation_id'];
        $note = '操作をキャンセルしました。';
        $this->messages->create($conversationId, 'assistant', $note);
        $this->conversations->touch($conversationId);

        return [
            'conversation_id' => $conversationId,
            'status' => 'cancelled',
            'content' => $note,
            'run' => $this->runs->findForUser($runId, $userId),
        ];
    }

    /** 会話の承認待ち状態を返す（チャット画面表示用）。 */
    public function pendingApproval(int $userId, int $conversationId): ?array
    {
        $run = $this->runs->waitingApprovalForConversation($conversationId, $userId);
        if ($run === null) {
            return null;
        }
        $step = $this->runs->pendingApprovalStep((int)$run['id']);
        if ($step === null) {
            return null;
        }

        return [
            'run_id' => (int)$run['id'],
            'step_id' => (int)$step['id'],
            'tool' => (string)$step['tool_id'],
            'input' => json_decode((string)$step['input_json'], true) ?: [],
            'expires_at' => $run['approval_expires_at'] ?? null,
        ];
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

        if ($conversationId === null) {
            $conversationId = $this->conversations->create($userId, str_limit($content, 48), 'chat');
        }

        $conversation = $this->conversations->findForUser($conversationId, $userId);
        if ($conversation === null) {
            throw new \InvalidArgumentException('指定された会話が見つかりません。');
        }
        if ($this->runs->waitingApprovalForConversation((int)$conversation['id'], $userId) !== null) {
            throw new \InvalidArgumentException('この会話には承認待ちの操作があります。先に承認または拒否してください。');
        }

        $userMessageId = $this->messages->create((int)$conversation['id'], 'user', $content);
        $this->conversations->touch((int)$conversation['id']);

        return [
            'conversation' => $conversation,
            'user_message_id' => $userMessageId,
            'input' => $content,
        ];
    }

    /** 実行結果を会話へ確定させる。完了時だけassistantメッセージと記憶抽出を行う。 */
    private function finalizeRun(int $userId, array $prepared, array $run): array
    {
        $conversationId = (int)$prepared['conversation']['id'];
        $status = (string)$run['status'];

        if ($status === 'waiting_approval') {
            return [
                'conversation_id' => $conversationId,
                'status' => 'waiting_approval',
                'run_id' => (int)$run['id'],
                'content' => '',
                'memory' => ['skipped' => true],
            ];
        }

        if ($status === 'completed') {
            $content = trim((string)$run['result']);
            if ($content === '') {
                $content = '応答を生成できませんでした。';
            }
        } else {
            $error = trim((string)($run['error_message'] ?? 'エラーが発生しました。'));
            $content = '申し訳ありません。処理を完了できませんでした: ' . str_limit($error, 300);
        }

        $this->pdo->beginTransaction();
        try {
            $assistantMessageId = $this->messages->create($conversationId, 'assistant', $content);
            $this->conversations->touch($conversationId);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $memoryStats = ['created' => 0, 'updated' => 0, 'confirmed' => 0, 'candidates' => 0, 'skipped' => true, 'error' => false];
        if ($status === 'completed' && $this->memoryService !== null && $prepared['user_message_id'] !== null) {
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
            'status' => $status,
            'run_id' => (int)$run['id'],
            'assistant_message_id' => $assistantMessageId,
            'content' => $content,
            'memory' => $memoryStats,
        ];
    }
}
