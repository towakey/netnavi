<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;

final class ChatApiController
{
    public function __construct(private readonly App $app)
    {
    }

    public function send(): void
    {
        if (!$this->authorize()) {
            return;
        }

        try {
            $input = $this->input();
            @set_time_limit(180);
            $result = ServiceFactory::conversationService($this->app)->sendReply(
                (int)$this->currentUserId(),
                $input['conversation_id'],
                $input['message'],
                ServiceFactory::agentService($this->app)
            );
            $this->json(['ok' => true, 'result' => $result]);
        } catch (\Throwable $e) {
            $this->app->logger()->error('chat send failed', ['error' => $e->getMessage()]);
            http_response_code(422);
            $this->json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    public function stream(): void
    {
        if (!$this->authorize()) {
            return;
        }

        $emit = $this->beginStream();

        try {
            $input = $this->input();
            @set_time_limit(180);
            $result = ServiceFactory::conversationService($this->app)->sendReply(
                (int)$this->currentUserId(),
                $input['conversation_id'],
                $input['message'],
                ServiceFactory::agentService($this->app),
                $emit
            );
            $this->emitFinal($emit, $result);
        } catch (\Throwable $e) {
            $this->app->logger()->error('chat stream failed', ['error' => $e->getMessage()]);
            $emit(['type' => 'error', 'error' => $e->getMessage()]);
        }
    }

    /** 承認・拒否・キャンセル後のループ再開。 */
    public function resume(): void
    {
        if (!$this->authorize()) {
            return;
        }

        $emit = $this->beginStream();

        try {
            $raw = file_get_contents('php://input');
            $input = json_decode($raw === false ? '' : $raw, true);
            if (!is_array($input)) {
                throw new \InvalidArgumentException('JSON形式の入力が不正です。');
            }
            $runId = (int)($input['run_id'] ?? 0);
            if ($runId <= 0) {
                throw new \InvalidArgumentException('実行IDが不正です。');
            }
            $decision = (string)($input['decision'] ?? '');

            @set_time_limit(180);
            $service = ServiceFactory::conversationService($this->app);
            $agent = ServiceFactory::agentService($this->app);
            $userId = (int)$this->currentUserId();

            if ($decision === 'cancel') {
                $result = $service->cancelRun($userId, $runId, $agent);
                $emit(['type' => 'done', 'result' => $result]);
                return;
            }
            if (!in_array($decision, ['approve', 'reject'], true)) {
                throw new \InvalidArgumentException('承認区分が不正です。');
            }

            $result = $service->resumeRun($userId, $runId, $decision === 'approve', $agent, $emit);
            $this->emitFinal($emit, $result);
        } catch (\Throwable $e) {
            $this->app->logger()->error('chat resume failed', ['error' => $e->getMessage()]);
            $emit(['type' => 'error', 'error' => $e->getMessage()]);
        }
    }

    /** 最終応答をdeltaイベントへ分割して出力し、doneで締める。 */
    private function emitFinal(callable $emit, array $result): void
    {
        $content = (string)($result['content'] ?? '');
        if (($result['status'] ?? '') === 'waiting_approval') {
            $emit(['type' => 'done', 'result' => $result]);
            return;
        }
        // ツールループは非ストリームのため、最終応答は分割送信で体感を維持する
        foreach (mb_str_split($content, 60) as $chunk) {
            $emit(['type' => 'delta', 'content' => $chunk]);
        }
        $emit(['type' => 'done', 'result' => $result]);
    }

    /** ndjsonストリームの開始処理。イベントをそのまま1行JSONで流すemitを返す。 */
    private function beginStream(): callable
    {
        session_write_close();
        while (ob_get_level() > 0) {
            if (!ob_end_clean()) {
                break;
            }
        }
        @ini_set('zlib.output_compression', '0');
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('X-Accel-Buffering: no');

        return static function (array $event): void {
            echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            flush();
        };
    }

    private function authorize(): bool
    {
        $auth = ServiceFactory::auth($this->app);
        if (!$auth->check()) {
            http_response_code(401);
            $this->json(['ok' => false, 'error' => 'ログインが必要です。']);
            return false;
        }

        if (!Csrf::validate($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            http_response_code(403);
            $this->json(['ok' => false, 'error' => 'CSRFトークンが無効です。']);
            return false;
        }

        return true;
    }

    private function currentUserId(): int
    {
        $user = ServiceFactory::auth($this->app)->user();
        if ($user === null) {
            throw new \RuntimeException('ログインユーザーを取得できません。');
        }

        return (int)$user['id'];
    }

    private function input(): array
    {
        $raw = file_get_contents('php://input');
        $input = json_decode($raw === false ? '' : $raw, true);
        if (!is_array($input)) {
            throw new \InvalidArgumentException('JSON形式の入力が不正です。');
        }

        $conversationId = $input['conversation_id'] ?? null;
        if ($conversationId === '' || $conversationId === null) {
            $conversationId = null;
        } elseif (!is_numeric($conversationId)) {
            throw new \InvalidArgumentException('会話IDが不正です。');
        }

        return [
            'conversation_id' => $conversationId === null ? null : (int)$conversationId,
            'message' => (string)($input['message'] ?? ''),
        ];
    }

    private function json(array $payload): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
