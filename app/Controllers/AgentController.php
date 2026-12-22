<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\AgentRunRepository;
use App\Repositories\ModelSettingsRepository;
use App\Services\AgentService;

final class AgentController
{
    private const STATUS_LABELS = [
        'pending' => '待機中',
        'running' => '実行中',
        'waiting_approval' => '承認待ち',
        'completed' => '完了',
        'failed' => '失敗',
        'cancelled' => 'キャンセル',
    ];

    private const STEP_STATUS_LABELS = [
        'pending' => '承認待ち',
        'running' => '実行中',
        'success' => '成功',
        'failed' => '失敗',
        'skipped' => '拒否',
    ];

    private const REASON_LABELS = [
        'default_allow' => '既定の自動実行',
        'always' => '常時許可',
        'session' => 'セッション許可',
        'approval' => '承認',
        'forced_approval' => '強制確認',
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

        $agentService = ServiceFactory::agentService($this->app);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
                set_flash('CSRFトークンが無効です。画面を再読み込みしてください。', 'error');
                if (wants_json()) {
                    json_flash_response();
                }
                redirect('agent.php');
            }

            $action = (string)($_POST['action'] ?? '');
            try {
                match ($action) {
                    'start' => $this->startRun($agentService, $userId),
                    'approve' => $this->resumeRun($agentService, $userId, true),
                    'reject' => $this->resumeRun($agentService, $userId, false),
                    'cancel' => $this->cancelRun($agentService, $userId),
                    default => throw new \InvalidArgumentException('不明な操作です。'),
                };
            } catch (\InvalidArgumentException $e) {
                set_flash($e->getMessage(), 'error');
            } catch (\RuntimeException $e) {
                set_flash($e->getMessage(), 'error');
            }
            if (wants_json()) {
                $runId = (int)($_POST['run_id'] ?? 0);
                $run = $runId > 0 ? (new AgentRunRepository($this->app->db()))->findForUser($runId, $userId) : null;
                json_flash_response([
                    'action' => $action,
                    'run_id' => $runId > 0 ? $runId : null,
                    'run_status' => $run['status'] ?? null,
                ]);
            }
            redirect('agent.php' . (isset($_POST['run_id']) && (int)$_POST['run_id'] > 0 ? '?run=' . (int)$_POST['run_id'] : ''));
        }

        $runs = new AgentRunRepository($this->app->db());
        $runList = $runs->listForUser($userId, 20);
        $selectedRun = null;
        $steps = [];
        $pendingStep = null;
        $runId = (int)($_GET['run'] ?? 0);
        if ($runId > 0) {
            $selectedRun = $runs->findForUser($runId, $userId);
        }
        if ($selectedRun === null && $runList !== []) {
            $selectedRun = $runList[0];
        }
        if ($selectedRun !== null) {
            $steps = $runs->stepsForRun((int)$selectedRun['id']);
            $pendingStep = $runs->pendingApprovalStep((int)$selectedRun['id']);
        }

        View::render($this->app, 'agent', [
            'title' => 'Agent',
            'user' => $user,
            'runs' => $runList,
            'selectedRun' => $selectedRun,
            'steps' => $steps,
            'pendingStep' => $pendingStep,
            'statusLabels' => self::STATUS_LABELS,
            'stepStatusLabels' => self::STEP_STATUS_LABELS,
            'reasonLabels' => self::REASON_LABELS,
            'analysisModel' => (new ModelSettingsRepository($this->app->db()))->forPurpose('analysis'),
        ]);
    }

    private function startRun(AgentService $agentService, int $userId): void
    {
        @set_time_limit(180);
        $run = $agentService->start($userId, (string)($_POST['objective'] ?? ''));
        $_POST['run_id'] = (int)$run['id'];
        $this->flashForStatus((array)$run);
    }

    private function resumeRun(AgentService $agentService, int $userId, bool $approved): void
    {
        @set_time_limit(180);
        $run = $agentService->resume($this->runId(), $userId, $approved);
        $this->flashForStatus((array)$run);
    }

    private function cancelRun(AgentService $agentService, int $userId): void
    {
        $agentService->cancel($this->runId(), $userId);
        set_flash('実行をキャンセルしました。');
    }

    private function flashForStatus(array $run): void
    {
        match ((string)$run['status']) {
            'completed' => set_flash('Agent実行が完了しました。'),
            'waiting_approval' => set_flash('ツール実行の承認待ちです。内容を確認して承認または拒否してください。'),
            'failed' => set_flash('Agent実行が失敗しました: ' . (string)($run['error_message'] ?? ''), 'error'),
            default => null,
        };
    }

    private function runId(): int
    {
        $id = (int)($_POST['run_id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('実行IDが不正です。');
        }

        return $id;
    }
}
