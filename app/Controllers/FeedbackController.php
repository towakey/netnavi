<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\ImprovementFeedbackRepository;
use App\Repositories\UserRepository;

final class FeedbackController
{
    private const OPERATION_LABELS = [
        'chat' => 'Chat',
        'agent' => 'Agent',
        'unknown' => '不明',
    ];

    private const STATUS_LABELS = [
        'open' => '未対応',
        'resolved' => '対応済み',
    ];

    public function __construct(private readonly App $app)
    {
    }

    public function handle(): void
    {
        $auth = ServiceFactory::auth($this->app);
        $auth->requireLogin();
        $user = $auth->user();
        $userId = (int)$user['id'];
        $feedback = new ImprovementFeedbackRepository($this->app->db());

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
                set_flash('CSRFトークンが無効です。画面を再読み込みしてください。', 'error');
                redirect('feedback.php');
            }

            try {
                match ((string)($_POST['action'] ?? '')) {
                    'update_status' => $this->updateStatus($feedback, $userId),
                    'regenerate_api_token' => $this->regenerateApiToken($userId),
                    default => throw new \InvalidArgumentException('不明な操作です。'),
                };
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                set_flash($e->getMessage(), 'error');
            }
            redirect('feedback.php');
        }

        $apiToken = $this->feedbackApiToken($user);
        View::render($this->app, 'feedback', [
            'title' => 'Feedback',
            'user' => $user,
            'items' => $feedback->latestForUser($userId),
            'operationLabels' => self::OPERATION_LABELS,
            'statusLabels' => self::STATUS_LABELS,
            'devinApiUrl' => $this->feedbackApiUrl($apiToken),
        ]);
    }

    private function updateStatus(ImprovementFeedbackRepository $feedback, int $userId): void
    {
        $feedback->setStatusForUser(
            $userId,
            (int)($_POST['feedback_id'] ?? 0),
            (string)($_POST['status'] ?? '')
        );
        set_flash('フィードバック状態を更新しました。');
    }

    private function regenerateApiToken(int $userId): void
    {
        $this->rotateApiToken($userId);
        set_flash('Devin連携URLを再発行しました。以前のURLは使えません。');
    }

    private function feedbackApiToken(array $user): string
    {
        $encrypted = (string)($user['feedback_api_token_encrypted'] ?? '');
        if ($encrypted !== '') {
            $plain = ServiceFactory::secretManager($this->app)->decrypt($encrypted);
            if (is_string($plain) && $plain !== '') {
                return $plain;
            }
        }

        return $this->rotateApiToken((int)$user['id']);
    }

    private function rotateApiToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        (new UserRepository($this->app->db()))->updateFeedbackApiToken(
            $userId,
            ServiceFactory::secretManager($this->app)->encrypt($token)
        );

        return $token;
    }

    private function feedbackApiUrl(string $token): string
    {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        $basePath = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/feedback.php'))), '/');

        return ($https ? 'https' : 'http') . '://' . $host . $basePath . '/api/feedback.php?status=open&token=' . urlencode($token);
    }
}
