<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;

final class NotificationController
{
    public function __construct(private readonly App $app)
    {
    }

    public function handle(): void
    {
        $auth = ServiceFactory::auth($this->app);
        $auth->requireLogin();
        $user = $auth->user();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect('index.php');
        }
        if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
            set_flash('CSRFトークンが無効です。画面を再読み込みしてください。', 'error');
            redirect('index.php');
        }

        if ((string)($_POST['action'] ?? '') === 'mark_all_read') {
            ServiceFactory::notificationService($this->app)->markAllRead((int)$user['id']);
            set_flash('通知を既読にしました。');
        }
        redirect('index.php');
    }
}
