<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\ServiceFactory;
use App\Repositories\ImprovementFeedbackRepository;
use App\Repositories\UserRepository;

final class FeedbackApiController
{
    public function __construct(private readonly App $app)
    {
    }

    public function handle(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');

        $token = $this->token();
        $user = $token === null ? null : $this->userForToken($token);
        if ($user === null) {
            $this->respond(401, ['error' => 'invalid_token']);
        }

        $status = trim((string)($_GET['status'] ?? 'all'));
        if ($status === 'all' || $status === '') {
            $status = null;
        } elseif (!in_array($status, ['open', 'resolved'], true)) {
            $this->respond(400, ['error' => 'invalid_status']);
        }

        $limit = max(1, min(200, (int)($_GET['limit'] ?? 100)));
        $items = (new ImprovementFeedbackRepository($this->app->db()))->latestForUser((int)$user['id'], $limit, $status);
        $this->respond(200, [
            'items' => array_map(static fn (array $item): array => [
                'id' => (int)$item['id'],
                'operation' => (string)$item['operation'],
                'status' => (string)$item['status'],
                'observed_issue' => (string)$item['observed_issue'],
                'suspected_cause' => (string)$item['suspected_cause'],
                'created_at' => (string)$item['created_at'],
                'resolved_at' => $item['resolved_at'] === null ? null : (string)$item['resolved_at'],
            ], $items),
        ]);
    }

    private function token(): ?string
    {
        $authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/Bearer\s+([a-f0-9]{64})/i', $authorization, $matches) === 1) {
            return strtolower($matches[1]);
        }

        $token = strtolower(trim((string)($_GET['token'] ?? '')));
        return preg_match('/\A[a-f0-9]{64}\z/', $token) === 1 ? $token : null;
    }

    private function userForToken(string $token): ?array
    {
        $users = new UserRepository($this->app->db());
        $secrets = ServiceFactory::secretManager($this->app);
        foreach ($users->all() as $user) {
            $encrypted = (string)($user['feedback_api_token_encrypted'] ?? '');
            if ($encrypted === '') {
                continue;
            }
            $plain = $secrets->decrypt($encrypted);
            if (is_string($plain) && hash_equals($plain, $token)) {
                return $user;
            }
        }

        return null;
    }

    private function respond(int $status, array $payload): never
    {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
