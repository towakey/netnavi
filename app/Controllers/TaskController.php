<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\ScheduledTaskRepository;

final class TaskController
{
    private const STATUS_LABELS = [
        'pending' => '待機中',
        'running' => '実行中',
        'completed' => '完了',
        'failed' => '失敗',
        'cancelled' => '停止中',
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
        $scheduler = ServiceFactory::schedulerService($this->app);
        $scheduler->ensureDefaultTasks($userId);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
                set_flash('CSRFトークンが無効です。画面を再読み込みしてください。', 'error');
                redirect('tasks.php');
            }

            try {
                match ((string)($_POST['action'] ?? '')) {
                    'cancel' => $this->cancelTask($userId),
                    'reactivate' => $this->reactivateTask($userId),
                    'run_now' => $this->runNow($userId),
                    default => throw new \InvalidArgumentException('不明なタスク操作です。'),
                };
            } catch (\InvalidArgumentException $e) {
                set_flash($e->getMessage(), 'error');
            }
            redirect('tasks.php');
        }

        $tasks = new ScheduledTaskRepository($this->app->db());
        View::render($this->app, 'tasks', [
            'title' => 'Tasks',
            'user' => $user,
            'tasks' => $tasks->listForUser($userId),
            'executions' => $tasks->recentExecutionsForUser($userId, 10),
            'statusLabels' => self::STATUS_LABELS,
        ]);
    }

    private function cancelTask(int $userId): void
    {
        ServiceFactory::schedulerService($this->app)->cancelForUser($this->taskId(), $userId);
        set_flash('タスクを停止しました。');
    }

    private function reactivateTask(int $userId): void
    {
        ServiceFactory::schedulerService($this->app)->reactivateForUser($this->taskId(), $userId);
        set_flash('タスクを再開しました。');
    }

    private function runNow(int $userId): void
    {
        ServiceFactory::schedulerService($this->app)->runNowForUser($this->taskId(), $userId);
        set_flash('次回実行時刻を現在に設定しました。Cron実行時に処理されます。');
    }

    private function taskId(): int
    {
        $id = (int)($_POST['task_id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('タスクIDが不正です。');
        }

        return $id;
    }
}
