<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\ScheduleRepository;

final class ScheduleController
{
    private const STATUS_LABELS = [
        'active' => '予定',
        'completed' => '完了',
        'cancelled' => '取消',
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

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
                set_flash('CSRFトークンが無効です。画面を再読み込みしてください。', 'error');
                redirect('schedule.php');
            }

            try {
                match ((string)($_POST['action'] ?? '')) {
                    'create' => $this->createSchedule($userId),
                    'update' => $this->updateSchedule($userId),
                    'delete' => $this->deleteSchedule($userId),
                    default => throw new \InvalidArgumentException('不明な予定操作です。'),
                };
            } catch (\InvalidArgumentException $e) {
                set_flash($e->getMessage(), 'error');
            }
            redirect('schedule.php');
        }

        $service = ServiceFactory::scheduleService($this->app);
        $repository = new ScheduleRepository($this->app->db());
        $scope = (string)($_GET['scope'] ?? 'upcoming');
        if (!in_array($scope, ['upcoming', 'past', 'all'], true)) {
            $scope = 'upcoming';
        }
        $status = isset($_GET['status']) ? (string)$_GET['status'] : null;
        if ($status !== null && !in_array($status, ScheduleRepository::STATUSES, true)) {
            $status = null;
        }
        $query = trim((string)($_GET['q'] ?? ''));
        $month = trim((string)($_GET['month'] ?? date('Y-m')));

        View::render($this->app, 'schedule', [
            'title' => 'Schedule',
            'user' => $user,
            'schedules' => $repository->listForUser($userId, $scope, $status, $query, $service->now()),
            'counts' => $repository->countsByStatus($userId),
            'calendar' => $service->calendarFor($userId, $month),
            'scope' => $scope,
            'activeStatus' => $status,
            'query' => $query,
            'statusLabels' => self::STATUS_LABELS,
        ]);
    }

    private function createSchedule(int $userId): void
    {
        $data = ServiceFactory::scheduleService($this->app)->input($_POST, false);
        (new ScheduleRepository($this->app->db()))->create($userId, $data);
        set_flash('予定を登録しました。');
    }

    private function updateSchedule(int $userId): void
    {
        $id = $this->scheduleId();
        $data = ServiceFactory::scheduleService($this->app)->input($_POST, true);
        if (!(new ScheduleRepository($this->app->db()))->updateForUser($id, $userId, $data)) {
            throw new \InvalidArgumentException('指定された予定が見つかりません。');
        }
        set_flash('予定を更新しました。');
    }

    private function deleteSchedule(int $userId): void
    {
        if (!isset($_POST['confirm_delete'])) {
            throw new \InvalidArgumentException('削除するには確認チェックを入れてください。');
        }
        if (!(new ScheduleRepository($this->app->db()))->deleteForUser($this->scheduleId(), $userId)) {
            throw new \InvalidArgumentException('指定された予定が見つかりません。');
        }
        set_flash('予定を削除しました。');
    }

    private function scheduleId(): int
    {
        $id = (int)($_POST['schedule_id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('予定IDが不正です。');
        }

        return $id;
    }
}
