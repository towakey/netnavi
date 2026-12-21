<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\AgentRunRepository;
use App\Repositories\PermissionRepository;
use App\Repositories\ToolRepository;

final class ToolsController
{
    private const MODE_LABELS = [
        'ask' => '毎回確認',
        'session' => 'セッション中のみ許可',
        'always' => '常時許可',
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

        $toolService = ServiceFactory::toolService($this->app);
        $toolService->sync();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
                set_flash('CSRFトークンが無効です。画面を再読み込みしてください。', 'error');
                redirect('tools.php');
            }

            try {
                match ((string)($_POST['action'] ?? '')) {
                    'toggle_tool' => $this->toggleTool(),
                    'set_permission' => $this->setPermission($userId),
                    default => throw new \InvalidArgumentException('不明な操作です。'),
                };
            } catch (\InvalidArgumentException $e) {
                set_flash($e->getMessage(), 'error');
            } catch (\RuntimeException $e) {
                set_flash($e->getMessage(), 'error');
            }
            redirect('tools.php');
        }

        $runs = new AgentRunRepository($this->app->db());
        $permissionManager = ServiceFactory::permissionManager($this->app);

        View::render($this->app, 'tools', [
            'title' => 'Tools',
            'user' => $user,
            'tools' => $toolService->definitions(),
            'permissionOverview' => $permissionManager->overviewForUser($userId, $toolService->allTools()),
            'permissionHistory' => (new PermissionRepository($this->app->db()))->history($userId, 20),
            'lastToolUse' => $runs->lastExecutionByTool($userId),
            'modeLabels' => self::MODE_LABELS,
        ]);
    }

    private function toggleTool(): void
    {
        $id = (int)($_POST['tool_row_id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('ツールIDが不正です。');
        }
        $enabled = (string)($_POST['enabled'] ?? '') === '1';
        (new ToolRepository($this->app->db()))->setEnabled($id, $enabled);
        set_flash($enabled ? 'ツールを有効化しました。' : 'ツールを無効化しました。');
    }

    /** 権限変更はユーザー操作のみ許可する。AIやツール実行経路からは到達しない。 */
    private function setPermission(int $userId): void
    {
        $toolKey = trim((string)($_POST['tool_key'] ?? ''));
        $mode = trim((string)($_POST['mode'] ?? ''));
        if ($toolKey === '') {
            throw new \InvalidArgumentException('ツールが指定されていません。');
        }
        ServiceFactory::permissionManager($this->app)->setMode($userId, $toolKey, $mode);
        set_flash('権限設定を変更しました。');
    }
}
