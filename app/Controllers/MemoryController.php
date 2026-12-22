<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\MemoryRepository;
use App\Repositories\ModelSettingsRepository;

final class MemoryController
{
    private const CATEGORY_LABELS = [
        'profile' => 'Profile',
        'preference' => 'Preference',
        'project' => 'Project',
        'experience' => 'Experience',
        'knowledge' => 'Knowledge',
        'routine' => 'Routine',
    ];

    private const STATUS_LABELS = [
        'candidate' => '候補',
        'active' => '有効',
        'archived' => 'アーカイブ',
        'contradicted' => '矛盾',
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
                redirect('memory.php');
            }

            try {
                match ((string)($_POST['action'] ?? '')) {
                    'create' => $this->createMemory($userId),
                    'update' => $this->updateMemory($userId),
                    'delete' => $this->deleteMemory($userId),
                    default => throw new \InvalidArgumentException('不明な記憶操作です。'),
                };
            } catch (\InvalidArgumentException $e) {
                set_flash($e->getMessage(), 'error');
            }
            redirect('memory.php');
        }

        $status = isset($_GET['status']) ? (string)$_GET['status'] : null;
        if ($status !== null && !in_array($status, MemoryRepository::STATUSES, true)) {
            $status = null;
        }

        $memories = new MemoryRepository($this->app->db());
        View::render($this->app, 'memory', [
            'title' => 'Memory',
            'user' => $user,
            'memories' => $memories->listByUser($userId, $status),
            'counts' => $memories->countsByStatus($userId),
            'activeFilter' => $status,
            'categoryLabels' => self::CATEGORY_LABELS,
            'statusLabels' => self::STATUS_LABELS,
            'memoryModel' => (new ModelSettingsRepository($this->app->db()))->forPurpose('memory'),
        ]);
    }

    private function createMemory(int $userId): void
    {
        $data = $this->memoryInput(false);
        (new MemoryRepository($this->app->db()))->create(
            $userId,
            $data['category'],
            $data['title'],
            $data['content'],
            'manual',
            null,
            $data['importance'],
            $data['confidence'],
            'active'
        );
        set_flash('記憶を追加しました。');
    }

    private function updateMemory(int $userId): void
    {
        $id = $this->memoryId();
        $data = $this->memoryInput(true);
        if (!(new MemoryRepository($this->app->db()))->updateForUser($id, $userId, $data)) {
            throw new \InvalidArgumentException('指定された記憶が見つかりません。');
        }
        set_flash('記憶を更新しました。');
    }

    private function deleteMemory(int $userId): void
    {
        $id = $this->memoryId();
        if (!isset($_POST['confirm_delete'])) {
            throw new \InvalidArgumentException('削除するには確認チェックを入れてください。');
        }
        if (!(new MemoryRepository($this->app->db()))->deleteForUser($id, $userId)) {
            throw new \InvalidArgumentException('指定された記憶が見つかりません。');
        }
        set_flash('記憶を削除しました。');
    }

    private function memoryInput(bool $withStatus): array
    {
        $category = (string)($_POST['category'] ?? '');
        if (!in_array($category, MemoryRepository::CATEGORIES, true)) {
            throw new \InvalidArgumentException('記憶カテゴリが不正です。');
        }

        $title = trim((string)($_POST['title'] ?? ''));
        $content = trim((string)($_POST['content'] ?? ''));
        if ($title === '' || mb_strlen($title) > 120) {
            throw new \InvalidArgumentException('記憶タイトルは1〜120文字にしてください。');
        }
        if ($content === '' || mb_strlen($content) > 4000) {
            throw new \InvalidArgumentException('記憶内容は1〜4000文字にしてください。');
        }

        $status = 'active';
        if ($withStatus) {
            $status = (string)($_POST['status'] ?? '');
            if (!in_array($status, MemoryRepository::STATUSES, true)) {
                throw new \InvalidArgumentException('記憶ステータスが不正です。');
            }
        }

        return [
            'category' => $category,
            'title' => $title,
            'content' => $content,
            'importance' => max(1, min(5, (int)($_POST['importance'] ?? 3))),
            'confidence' => max(0.0, min(1.0, (float)($_POST['confidence'] ?? 1.0))),
            'status' => $status,
        ];
    }

    private function memoryId(): int
    {
        $id = (int)($_POST['memory_id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('記憶IDが不正です。');
        }

        return $id;
    }
}
