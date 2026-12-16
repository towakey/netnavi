<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\McpServerRepository;
use App\Repositories\ToolRepository;
use App\Services\McpService;

final class McpController
{
    private const STATUS_LABELS = [
        'unknown' => '未確認',
        'connected' => '接続済み',
        'error' => 'エラー',
        'disabled' => '無効',
    ];

    public function __construct(private readonly App $app)
    {
    }

    public function handle(): void
    {
        $auth = ServiceFactory::auth($this->app);
        $auth->requireLogin();
        $user = $auth->user();

        $mcpService = ServiceFactory::mcpService($this->app);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
                set_flash('CSRFトークンが無効です。画面を再読み込みしてください。', 'error');
                redirect('mcp.php');
            }

            try {
                match ((string)($_POST['action'] ?? '')) {
                    'add' => $this->addServer($mcpService),
                    'test_sync' => $this->testSync($mcpService),
                    'toggle' => $this->toggle($mcpService),
                    'delete' => $this->deleteServer($mcpService),
                    default => throw new \InvalidArgumentException('不明な操作です。'),
                };
            } catch (\InvalidArgumentException $e) {
                set_flash($e->getMessage(), 'error');
            } catch (\RuntimeException $e) {
                set_flash($e->getMessage(), 'error');
            }
            redirect('mcp.php');
        }

        $servers = (new McpServerRepository($this->app->db()))->all();
        $tools = new ToolRepository($this->app->db());
        $mcpTools = [];
        foreach ($tools->all() as $tool) {
            if ($tool['implementation_type'] !== 'mcp') {
                continue;
            }
            [$serverId] = array_pad(explode(':', (string)$tool['implementation_ref'], 2), 1, '0');
            $mcpTools[(int)$serverId][] = $tool;
        }

        View::render($this->app, 'mcp', [
            'title' => 'MCP',
            'user' => $user,
            'servers' => $servers,
            'mcpTools' => $mcpTools,
            'statusLabels' => self::STATUS_LABELS,
        ]);
    }

    private function addServer(McpService $mcpService): void
    {
        $mcpService->register(
            (string)($_POST['name'] ?? ''),
            (string)($_POST['endpoint'] ?? ''),
            (string)($_POST['auth_type'] ?? 'none'),
            (string)($_POST['token'] ?? '')
        );
        set_flash('MCPサーバーを登録しました。接続確認を実行してください。');
    }

    private function testSync(McpService $mcpService): void
    {
        $result = $mcpService->testAndSync($this->serverId());
        set_flash('接続成功: ' . $result['tools'] . '件のツールを検出し、' . count($result['synced']) . '件を同期しました。');
    }

    private function toggle(McpService $mcpService): void
    {
        $enabled = (string)($_POST['enabled'] ?? '') === '1';
        $mcpService->setEnabled($this->serverId(), $enabled);
        set_flash($enabled ? 'サーバーを有効化しました。' : 'サーバーを無効化しました。');
    }

    private function deleteServer(McpService $mcpService): void
    {
        if (!isset($_POST['confirm_delete'])) {
            throw new \InvalidArgumentException('削除するには確認チェックを入れてください。');
        }
        $mcpService->deleteServer($this->serverId());
        set_flash('MCPサーバーと関連ツールを削除しました。');
    }

    private function serverId(): int
    {
        $id = (int)($_POST['server_id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('サーバーIDが不正です。');
        }

        return $id;
    }
}
