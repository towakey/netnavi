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
            $result = ServiceFactory::conversationService($this->app)->sendReply(
                (int)$this->currentUserId(),
                $input['conversation_id'],
                $input['message']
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

        $emit = static function (array $event): void {
            echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            flush();
        };

        try {
            $input = $this->input();
            $result = ServiceFactory::conversationService($this->app)->streamReply(
                (int)$this->currentUserId(),
                $input['conversation_id'],
                $input['message'],
                static function (string $delta) use ($emit): void {
                    $emit(['type' => 'delta', 'content' => $delta]);
                }
            );
            $emit(['type' => 'done', 'result' => $result]);
        } catch (\Throwable $e) {
            $this->app->logger()->error('chat stream failed', ['error' => $e->getMessage()]);
            $emit(['type' => 'error', 'error' => $e->getMessage()]);
        }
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
