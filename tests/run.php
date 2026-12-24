<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__) . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

require_once dirname(__DIR__) . '/app/Core/helpers.php';

use App\Contracts\ChatModelInterface;
use App\Core\Migrator;
use App\Repositories\ApiUsageRepository;
use App\Repositories\ConversationRepository;
use App\Repositories\ImprovementFeedbackRepository;
use App\Repositories\MemoryRepository;
use App\Repositories\MessageRepository;
use App\Repositories\ModelSettingsRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\PersonalityRepository;
use App\Repositories\ScheduleRepository;
use App\Repositories\ScheduledTaskRepository;
use App\Repositories\AgentRunRepository;
use App\Repositories\SkillRepository;
use App\Repositories\PermissionRepository;
use App\Repositories\ToolRepository;
use App\Repositories\UserRepository;
use App\Services\ConversationService;
use App\Services\MemoryService;
use App\Services\PermissionManager;
use App\Services\SearchService;
use App\Services\PageFetcher;
use App\Services\OpenRouterException;
use App\Services\OpenRouterService;
use App\Services\NotificationService;
use App\Services\SchedulerService;
use App\Services\AgentService;
use App\Services\ScheduleService;
use App\Services\SecretManager;
use App\Services\ToolService;
use App\Services\SkillLoader;
use App\MCP\McpClient;
use App\Repositories\McpServerRepository;
use App\Repositories\SystemSettingRepository;
use App\Services\MarketplaceService;
use App\Services\McpService;
use App\Services\SkillService;
use App\Tools\DatetimeTool;
use App\Tools\ImprovementFeedbackTool;
use App\Tools\MemorySaveTool;
use App\Tools\MemorySearchTool;
use App\Tools\ScheduleCreateTool;
use App\Tools\ScheduleSearchTool;
use App\Tools\McpProxyTool;
use App\Tools\WebSearchTool;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('TEST FAILED: ' . $message);
    }
}

function remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($path);
}


/** テスト用のChat/Agent共通スタックを構築する。 */
function makeChatStack(PDO $pdo, ChatModelInterface $llm, ?MemoryService $memory = null, ?SkillService $skills = null, int $maxSteps = 8): array
{
    $memoryRepository = new MemoryRepository($pdo);
    $scheduleRepository = new ScheduleRepository($pdo);
    $tools = new ToolService(new ToolRepository($pdo), [
        new DatetimeTool(),
        new MemorySearchTool($memoryRepository),
        new MemorySaveTool($memoryRepository),
        new ImprovementFeedbackTool(new ImprovementFeedbackRepository($pdo)),
        new ScheduleSearchTool($scheduleRepository),
        new ScheduleCreateTool($scheduleRepository, new ScheduleService($scheduleRepository)),
        new WebSearchTool(),
    ]);
    $tools->sync();
    $agent = new AgentService(
        new AgentRunRepository($pdo),
        $tools,
        new ModelSettingsRepository($pdo),
        new ApiUsageRepository($pdo),
        $llm,
        new PersonalityRepository($pdo),
        $memory,
        $skills,
        $maxSteps,
        100,
        new MessageRepository($pdo),
        30,
        new PermissionManager(new PermissionRepository($pdo), new ToolRepository($pdo))
    );
    $chat = new ConversationService(
        $pdo,
        new ConversationRepository($pdo),
        new MessageRepository($pdo),
        new AgentRunRepository($pdo),
        $memory,
        8000
    );

    return [$chat, $agent];
}

$root = dirname(__DIR__);
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');

$ran = (new Migrator($pdo, $root . '/database/migrations'))->migrate();
check(in_array('001_initial_schema.sql', $ran, true), '初期マイグレーションが実行されること');

foreach (['users', 'conversations', 'messages', 'agent_personality', 'memories', 'improvement_feedback', 'model_settings', 'api_usage', 'skills', 'tool_definitions', 'mcp_servers', 'notifications'] as $table) {
    $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type IN ('table', 'view') AND name = :name");
    $stmt->execute(['name' => $table]);
    check($stmt->fetchColumn() !== false, "テーブル {$table} が存在すること");
}

$fts = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'memory_fts_enabled'")->fetchColumn();
check(in_array($fts, ['0', '1'], true), 'FTS5利用可否フラグが保存されること');

$users = new UserRepository($pdo);
$userId = $users->create('tester', password_hash('long-enough-password', PASSWORD_DEFAULT), 'Tester', 'admin');
check($userId > 0, 'ユーザーを作成できること');

$personality = (new PersonalityRepository($pdo))->active();
check($personality !== null && $personality['name'] === 'NETNAVI', '初期人格が存在すること');
check((new ModelSettingsRepository($pdo))->forPurpose('chat') !== null, 'chatモデルが存在すること');

$feedbackRepository = new ImprovementFeedbackRepository($pdo);
$feedbackTool = new ImprovementFeedbackTool($feedbackRepository);
$feedbackResult = $feedbackTool->execute([
    'operation' => 'chat',
    'observed_issue' => '検索結果を読めず Bearer abcdef を含むエラーになった',
    'suspected_cause' => 'sk-or-secret を含む応答の扱いが原因と推定される',
], $userId);
check(($feedbackResult['recorded'] ?? false) === true, '改善フィードバックを記録できること');
$feedbackItems = $feedbackRepository->latestForUser($userId);
check(count($feedbackItems) === 1 && $feedbackItems[0]['operation'] === 'chat', '改善フィードバックをユーザー単位で取得できること');
check(!str_contains($feedbackItems[0]['observed_issue'], 'abcdef') && !str_contains($feedbackItems[0]['suspected_cause'], 'sk-or-secret'), '改善フィードバックのトークンがマスクされること');
check($feedbackItems[0]['status'] === 'open', '改善フィードバックの初期状態が未対応であること');
$feedbackRepository->setStatusForUser($userId, (int)$feedbackItems[0]['id'], 'resolved');
$resolvedFeedback = $feedbackRepository->latestForUser($userId, 100, 'resolved');
check(count($resolvedFeedback) === 1 && $resolvedFeedback[0]['resolved_at'] !== null, '改善フィードバックを対応済みにできること');
check($feedbackRepository->latestForUser($userId, 100, 'open') === [], '状態で改善フィードバックを絞り込めること');
$feedbackRepository->setStatusForUser($userId, (int)$feedbackItems[0]['id'], 'open');
check($feedbackRepository->latestForUser($userId)[0]['resolved_at'] === null, '改善フィードバックを未対応へ戻せること');

$secretKeyPath = sys_get_temp_dir() . '/netnavi-test-secret-' . bin2hex(random_bytes(4));
$secretManager = new SecretManager($secretKeyPath);
$feedbackApiToken = bin2hex(random_bytes(32));
$users->updateFeedbackApiToken($userId, $secretManager->encrypt($feedbackApiToken));
check($secretManager->decrypt((string)$users->find($userId)['feedback_api_token_encrypted']) === $feedbackApiToken, 'Feedback APIトークンを暗号化保存できること');
unlink($secretKeyPath);
$emptyFeedbackRejected = false;
try {
    $feedbackTool->execute(['observed_issue' => '事象', 'suspected_cause' => ''], $userId);
} catch (InvalidArgumentException) {
    $emptyFeedbackRejected = true;
}
check($emptyFeedbackRejected, '空の推定原因を持つ改善フィードバックを拒否すること');

$fakeLlm = new class implements ChatModelInterface {
    public function complete(array $messages, string $model, array $options = []): array
    {
        return [
            'content' => 'テスト応答です。',
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15, 'cost' => 0.000001],
            'model' => $model,
            'id' => 'gen-test',
            'raw' => [],
        ];
    }

    public function stream(array $messages, string $model, callable $onDelta, array $options = []): array
    {
        $onDelta('テスト');
        $onDelta('応答です。');
        return $this->complete($messages, $model, $options);
    }
};

[$service, $agentService] = makeChatStack($pdo, $fakeLlm);

$result = $service->sendReply($userId, null, 'こんにちは。これはテストです。', $agentService);
check($result['content'] === 'テスト応答です。', '会話サービスが応答を返すこと');
check($result['status'] === 'completed', '通常応答がcompletedで完了すること');
check((int)$pdo->query("SELECT COUNT(*) FROM api_usage WHERE purpose = 'chat' AND prompt_tokens = 10")->fetchColumn() === 1, 'チャットのAPI使用量が記録されること');

$events = [];
$eventResult = $service->sendReply($userId, null, 'イベント確認', $agentService, static function (array $event) use (&$events): void {
    $events[] = $event;
});
check($eventResult['content'] === 'テスト応答です。', 'イベント付き送信でも応答が返ること');

$messages = (new MessageRepository($pdo))->listByConversation((int)$result['conversation_id']);
check(count($messages) === 2, 'ユーザー/アシスタント両方のメッセージが保存されること');
check((int)(new ApiUsageRepository($pdo))->totalsByUser($userId)['requests'] === 2, 'API使用量が記録されること');
check((int)$pdo->query("SELECT COUNT(*) FROM agent_runs WHERE trigger_type = 'chat'")->fetchColumn() === 2, 'チャット実行がagent_runsへ記録されること');
$firstChatRun = $pdo->query("SELECT * FROM agent_runs WHERE trigger_type = 'chat' ORDER BY id LIMIT 1")->fetch();
check($firstChatRun !== false && $firstChatRun['conversation_id'] !== null, 'チャット実行が会話へ紐付くこと');

$otherUserId = $users->create('other', password_hash('long-enough-password', PASSWORD_DEFAULT), 'Other', 'user');
$accessDenied = false;
try {
    $service->sendReply($otherUserId, (int)$result['conversation_id'], '他人の会話への投稿', $agentService);
} catch (InvalidArgumentException) {
    $accessDenied = true;
}
check($accessDenied, '他人の会話へは投稿できないこと');

$memoryRepository = new MemoryRepository($pdo);
$manualMemoryId = $memoryRepository->create(
    $userId,
    'preference',
    '好きな飲み物',
    'ユーザーはコーヒーが好き。',
    'manual',
    null,
    3,
    1.0,
    'active'
);
check($manualMemoryId > 0, '手動で記憶を作成できること');
check($memoryRepository->searchActive($userId, '私の好きな飲み物は何？') !== [], '記憶を関連検索できること');
$memoryRepository->updateForUser($manualMemoryId, $userId, [
    'category' => 'preference',
    'title' => '好きな飲み物',
    'content' => 'ユーザーはブラックコーヒーが好き。',
    'importance' => 4,
    'confidence' => 1.0,
    'status' => 'active',
]);
check(str_contains((string)$memoryRepository->findForUser($manualMemoryId, $userId)['content'], 'ブラックコーヒー'), '記憶を編集できること');
check((int)$pdo->query('SELECT COUNT(*) FROM memory_history')->fetchColumn() >= 2, '記憶履歴が記録されること');
check(!$memoryRepository->deleteForUser($manualMemoryId, $otherUserId), '他人の記憶は削除できないこと');
check($memoryRepository->findForUser($manualMemoryId, $userId) !== null, '削除拒否後も記憶が残ること');

$memoryLlm = new class implements ChatModelInterface {
    public array $captured = [];

    public function complete(array $messages, string $model, array $options = []): array
    {
        $this->captured[] = $messages;
        $system = (string)($messages[0]['content'] ?? '');
        $content = 'テスト応答です。';
        if (str_contains($system, '長期記憶抽出器')) {
            $content = json_encode([[
                'category' => 'preference',
                'title' => '好きな色',
                'content' => 'ユーザーの好きな色は青。',
                'importance' => 4,
                'confidence' => 0.9,
            ]], JSON_UNESCAPED_UNICODE);
        }

        return [
            'content' => (string)$content,
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15, 'cost' => 0.000001],
            'model' => $model,
            'id' => 'gen-test',
            'raw' => [],
        ];
    }

    public function stream(array $messages, string $model, callable $onDelta, array $options = []): array
    {
        $result = $this->complete($messages, $model, $options);
        $onDelta($result['content']);
        return $result;
    }
};

$memoryServiceForChat = new MemoryService(
    $memoryRepository,
    new ModelSettingsRepository($pdo),
    new ApiUsageRepository($pdo),
    $memoryLlm
);
[$serviceWithMemory, $agentWithMemory] = makeChatStack($pdo, $memoryLlm, $memoryServiceForChat);

$memoryResult = $serviceWithMemory->sendReply($userId, null, '私の好きな色は青です。覚えておいて。', $agentWithMemory);
check($memoryResult['memory']['created'] === 1, '会話から記憶を抽出できること');
$extracted = $memoryRepository->findByTitle($userId, 'preference', '好きな色');
check($extracted !== null && $extracted['status'] === 'active', '抽出記憶が有効状態で保存されること');

$before = count($memoryLlm->captured);
$serviceWithMemory->sendReply($userId, (int)$memoryResult['conversation_id'], '私の好きな色は何？', $agentWithMemory);
$chatMessages = $memoryLlm->captured[$before];
check(str_contains((string)$chatMessages[0]['content'], 'ユーザーの好きな色は青'), '関連記憶がチャットプロンプトへ注入されること');
check((int)$pdo->query("SELECT COUNT(*) FROM api_usage WHERE purpose = 'memory'")->fetchColumn() >= 2, '記憶抽出のAPI使用量が記録されること');

$scheduleRepository = new ScheduleRepository($pdo);
$scheduleService = new ScheduleService($scheduleRepository);
$timedScheduleInput = $scheduleService->input([
    'title' => '歯医者',
    'description' => '定期検診',
    'location' => '駅前クリニック',
    'start_at' => '2030-01-16T14:30',
    'end_at' => '2030-01-16T15:30',
], false);
$timedScheduleId = $scheduleRepository->create($userId, $timedScheduleInput);
$allDayScheduleInput = $scheduleService->input([
    'title' => '旅行',
    'description' => '',
    'location' => '',
    'start_at' => '2030-01-17T00:00',
    'end_at' => '',
    'all_day' => '1',
], false);
$allDayScheduleId = $scheduleRepository->create($userId, $allDayScheduleInput);
$scheduleRepository->create($otherUserId, $timedScheduleInput);
check($timedScheduleId > 0 && $allDayScheduleId > 0, '予定を作成できること');
check(count($scheduleRepository->forDate($userId, '2030-01-16')) === 1, '指定日の予定を取得できること');
check(count($scheduleRepository->forDate($userId, '2030-01-17')) === 1, '終日予定を取得できること');
check(count($scheduleRepository->listForUser($userId, 'upcoming', 'active', '', '2030-01-15 00:00:00')) === 2, 'ユーザー自身の今後の予定だけを取得できること');
check(count($scheduleRepository->listForUser($userId, 'all', null, '歯医者', '2030-01-15 00:00:00')) === 1, '予定を検索できること');
$calendar = $scheduleService->calendarFor($userId, '2030-01');
$calendarEventsOn16 = [];
foreach ($calendar['weeks'] as $week) {
    foreach ($week as $day) {
        if ($day['date'] === '2030-01-16') {
            $calendarEventsOn16 = $day['events'];
        }
    }
}
check(count($calendarEventsOn16) === 1 && $calendarEventsOn16[0]['title'] === '歯医者', '月間カレンダーに予定が含まれること');
check(!$scheduleRepository->updateForUser($timedScheduleId, $otherUserId, ['status' => 'cancelled'] + $timedScheduleInput), '他人の予定は更新できないこと');
check(!$scheduleRepository->deleteForUser($timedScheduleId, $otherUserId), '他人の予定は削除できないこと');
check($scheduleRepository->updateForUser($timedScheduleId, $userId, ['status' => 'completed'] + $timedScheduleInput), '自分の予定を更新できること');
check($scheduleRepository->updateForUser($timedScheduleId, $userId, ['status' => 'completed'] + $timedScheduleInput), '内容が同じ予定を保存しても成功にすること');
check(count($scheduleRepository->listForUser($userId, 'upcoming', 'active', '', '2030-01-15 00:00:00')) === 1, '完了予定をactive一覧から外せること');
check($scheduleRepository->deleteForUser($allDayScheduleId, $userId), '自分の予定を削除できること');
$invalidSchedule = false;
try {
    $scheduleService->input(['title' => '不正', 'start_at' => '2030-01-16T15:30', 'end_at' => '2030-01-16T14:30'], false);
} catch (InvalidArgumentException) {
    $invalidSchedule = true;
}
check($invalidSchedule, '終了が開始より前の予定を拒否すること');
$invalidSchedule = false;
try {
    $scheduleService->input(['title' => '不正', 'start_at' => '16/12/2026 14:30'], false);
} catch (InvalidArgumentException) {
    $invalidSchedule = true;
}
check($invalidSchedule, '不正な日時形式を拒否すること');

$notificationRepository = new NotificationRepository($pdo);
$notificationId = $notificationRepository->createWeb($userId, 'test', 'テスト通知', "1行目\n2行目", ['test' => true], 'test-dedupe', date('Y-m-d H:i:s'));
check($notificationId !== null, 'Web通知を作成できること');
check($notificationRepository->createWeb($userId, 'test', 'テスト通知', '重複', [], 'test-dedupe', date('Y-m-d H:i:s')) === null, 'dedupe_keyによる重複通知を防ぐこと');
check($notificationRepository->countUnread($userId) === 1 && $notificationRepository->countUnread($otherUserId) === 0, '未読通知数をユーザー別に取得できること');
$pdo->exec("INSERT INTO notifications (user_id, channel, notification_type, title, body, status) VALUES ({$userId}, 'web', 'pending_test', '将来通知', 'まだ送信前', 'pending')");
check($notificationRepository->markAllRead($userId, date('Y-m-d H:i:s')) === 1, '送信済み通知だけを既読にできること');
check($notificationRepository->countUnread($userId) === 0, '既読後は未読通知が残らないこと');
check($pdo->query("SELECT read_at FROM notifications WHERE notification_type = 'pending_test'")->fetchColumn() === null, '未送信通知を既読にしないこと');

$taskRepository = new ScheduledTaskRepository($pdo);
$schedulerService = new SchedulerService($taskRepository, $scheduleRepository, new NotificationService($notificationRepository), $users);
$schedulerService->ensureDefaultTasks($userId);
$schedulerService->ensureDefaultTasks($userId);
$defaultTasks = $taskRepository->listForUser($userId);
check(count($defaultTasks) === 2, '予定確認の定期タスクを冪等に登録できること');
check($pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'idx_scheduled_tasks_singleton_type'")->fetchColumn() !== false, '予定確認タスクの重複防止indexが存在すること');
$morningTask = null;
$tomorrowTask = null;
foreach ($defaultTasks as $defaultTask) {
    if ($defaultTask['task_type'] === 'schedule_morning_digest') {
        $morningTask = $defaultTask;
    }
    if ($defaultTask['task_type'] === 'schedule_tomorrow_digest') {
        $tomorrowTask = $defaultTask;
    }
}
check($morningTask !== null && $tomorrowTask !== null, '朝と翌日の予定確認タスクが存在すること');
$pdo->prepare('UPDATE scheduled_tasks SET next_run_at = :next WHERE id = :id')->execute(['next' => '2000-01-01 00:00:00', 'id' => $morningTask['id']]);
$today = date('Y-m-d');
$todayActiveInput = $scheduleService->input(['title' => '今日の有効予定', 'start_at' => $today . 'T09:00', 'end_at' => ''], false);
$scheduleRepository->create($userId, $todayActiveInput);
$todayCompletedInput = $scheduleService->input(['title' => '今日の完了予定', 'start_at' => $today . 'T10:00', 'end_at' => ''], false);
$todayCompletedId = $scheduleRepository->create($userId, $todayCompletedInput);
$scheduleRepository->updateForUser($todayCompletedId, $userId, ['status' => 'completed'] + $todayCompletedInput);
$claimedTask = $taskRepository->claimDue($schedulerService->now(), 'test-worker');
check($claimedTask !== null && (int)$claimedTask['id'] === (int)$morningTask['id'], '期限の来たタスクを取得できること');
check($taskRepository->claimDue($schedulerService->now(), 'other-worker') === null, '実行中タスクを二重取得しないこと');
$claimedResult = $schedulerService->executeClaimedTask($claimedTask);
check($claimedResult['status'] === 'success', '予定確認タスクを実行できること');
check(str_contains((string)$claimedResult['result'], 'の予定は 1 件です') && str_contains((string)$claimedResult['result'], '今日の有効予定') && !str_contains((string)$claimedResult['result'], '今日の完了予定'), '予定確認通知にはactiveな予定だけを含めること');
$morningAfterRun = $taskRepository->find((int)$morningTask['id']);
check($morningAfterRun['status'] === 'pending' && $morningAfterRun['locked_by'] === null && $morningAfterRun['next_run_at'] > $schedulerService->now(), '成功した定期タスクが次回実行待ちへ戻ること');
check((int)$morningAfterRun['attempts'] === 0, '成功後に連続試行数をリセットすること');
check(substr((string)$morningAfterRun['next_run_at'], 0, 10) === date('Y-m-d', strtotime('+1 day')), '手動実行後も定期タスクが同日に再実行されないこと');
check($notificationRepository->countUnread($userId) === 1, '予定確認タスクがWeb通知を作成すること');
$unknownTaskId = $taskRepository->create($userId, '不明なタスク', 'unknown_type', [], $schedulerService->now(), null, $schedulerService->now(), 0, 1);
$claimedUnknown = $taskRepository->claimDue($schedulerService->now(), 'test-worker');
check($claimedUnknown !== null && (int)$claimedUnknown['id'] === $unknownTaskId, '失敗確認用タスクを取得できること');
$failedResult = $schedulerService->executeClaimedTask($claimedUnknown);
check($failedResult['status'] === 'failed', '未対応タスクが失敗として処理されること');
check($taskRepository->find($unknownTaskId)['status'] === 'failed', '最大試行数に達したタスクがfailedになること');
check((int)$pdo->query("SELECT COUNT(*) FROM task_executions WHERE status = 'failed'")->fetchColumn() === 1, '失敗実行履歴が記録されること');
$staleRetryId = $taskRepository->create($userId, '中断タスク', 'stale_test', [], $schedulerService->now(), null, null, 0, 3);
$staleFailedId = $taskRepository->create($userId, '中断上限タスク', 'stale_test_limit', [], $schedulerService->now(), null, null, 0, 1);
foreach ([$staleRetryId => 1, $staleFailedId => 1] as $staleId => $attempts) {
    $pdo->prepare("UPDATE scheduled_tasks SET status = 'running', attempts = :attempts, locked_at = '2000-01-01 00:00:00', locked_by = 'dead-worker' WHERE id = :id")
        ->execute(['attempts' => $attempts, 'id' => $staleId]);
    $pdo->prepare("INSERT INTO task_executions (scheduled_task_id, status, started_at) VALUES (:id, 'running', '2000-01-01 00:00:00')")
        ->execute(['id' => $staleId]);
}
check($taskRepository->recoverStaleRunning('2000-01-01 00:00:01', $schedulerService->now()) === 2, '中断した実行中タスクを回収できること');
check($taskRepository->find($staleRetryId)['status'] === 'pending', '再試行可能な中断タスクをpendingへ戻すこと');
check($taskRepository->find($staleFailedId)['status'] === 'failed', '試行上限の中断タスクをfailedにすること');
check((int)$pdo->query("SELECT COUNT(*) FROM task_executions WHERE status = 'running' AND scheduled_task_id IN ({$staleRetryId}, {$staleFailedId})")->fetchColumn() === 0, '中断した実行履歴を終了させること');
$schedulerService->cancelForUser((int)$tomorrowTask['id'], $userId);
check($taskRepository->find((int)$tomorrowTask['id'])['status'] === 'cancelled', '定期タスクを停止できること');
$schedulerService->reactivateForUser((int)$tomorrowTask['id'], $userId);
check($taskRepository->find((int)$tomorrowTask['id'])['status'] === 'pending', '定期タスクを再開できること');
$schedulerService->runNowForUser((int)$tomorrowTask['id'], $userId);
$tomorrowAfterRunNow = $taskRepository->find((int)$tomorrowTask['id']);
check($tomorrowAfterRunNow['next_run_at'] <= $schedulerService->now(), '定期タスクを即時実行待ちにできること');


// --- Phase 5: Tool Manager / Agent Engine ---
$toolRepository = new ToolRepository($pdo);
$toolService = new ToolService($toolRepository, [
    new DatetimeTool(),
    new MemorySearchTool($memoryRepository),
    new MemorySaveTool($memoryRepository),
    new ImprovementFeedbackTool(new ImprovementFeedbackRepository($pdo)),
    new ScheduleSearchTool($scheduleRepository),
    new ScheduleCreateTool($scheduleRepository, $scheduleService),
    new WebSearchTool(),
]);
$toolService->sync();
$toolService->sync();
check(count($toolRepository->all()) === 7, 'ツール定義が冪等に同期されること');
check(isset($toolService->enabledTools()['datetime_now']), 'ツールがデフォルトで有効なこと');
$openAiTools = $toolService->openAiTools();
check($openAiTools[0]['type'] === 'function' && isset($openAiTools[0]['function']['parameters']), 'OpenAI互換のツール定義を生成できること');
check($toolService->requiresApproval('schedule_create') === true && $toolService->requiresApproval('datetime_now') === false, 'ツールの権限レベルが判定できること');

$datetimeResult = $toolService->execute('datetime_now', [], $userId);
check(isset($datetimeResult['datetime'], $datetimeResult['weekday']), 'datetime_nowを実行できること');
$invalidTool = false;
try {
    $toolService->execute('memory_search', [], $userId);
} catch (InvalidArgumentException) {
    $invalidTool = true;
}
check($invalidTool, '必須入力のないツール実行を拒否すること');
$invalidTool = false;
try {
    $toolService->execute('memory_search', ['query' => 'x', 'unknown_key' => 'y'], $userId);
} catch (InvalidArgumentException) {
    $invalidTool = true;
}
check($invalidTool, '未知の入力キーを拒否すること');

$saveResult = $toolService->execute('memory_save', ['category' => 'preference', 'title' => 'Agent経路の好み', 'content' => 'コーヒーは浅煎りが好き'], $userId);
check($saveResult['action'] === 'created', 'memory_saveで記憶を作成できること');
$saveResult2 = $toolService->execute('memory_save', ['category' => 'preference', 'title' => 'Agent経路の好み', 'content' => 'コーヒーは浅煎り、紅茶も好き'], $userId);
check($saveResult2['action'] === 'updated', '同名記憶を統合更新できること');
$searchResult = $toolService->execute('memory_search', ['query' => '浅煎り'], $userId);
check($searchResult['count'] >= 1, 'memory_searchで保存した記憶を検索できること');

$scriptedLlm = new class implements ChatModelInterface {
    public array $responses = [];
    public array $captured = [];

    public function complete(array $messages, string $model, array $options = []): array
    {
        $this->captured[] = ['messages' => $messages, 'options' => $options];
        $next = array_shift($this->responses) ?? ['content' => '完了しました。', 'tool_calls' => []];
        $message = ['role' => 'assistant', 'content' => $next['content'] ?? ''];
        if (!empty($next['tool_calls'])) {
            $message['tool_calls'] = $next['tool_calls'];
        }

        return [
            'content' => $next['content'] ?? '',
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15, 'cost' => 0.0],
            'model' => $model,
            'id' => 'gen-agent-test',
            'raw' => ['choices' => [['message' => $message]]],
        ];
    }

    public function stream(array $messages, string $model, callable $onDelta, array $options = []): array
    {
        return $this->complete($messages, $model, $options);
    }
};

$agentRuns = new AgentRunRepository($pdo);
$modelsRepository = new ModelSettingsRepository($pdo);
$apiUsage = new ApiUsageRepository($pdo);
$personalities = new PersonalityRepository($pdo);

function agentToolCall(string $key, array $arguments): array
{
    return [['id' => 'tc_' . $key, 'type' => 'function', 'function' => ['name' => $key, 'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE)]]];
}

$agent = new AgentService(
    $agentRuns,
    $toolService,
    $modelsRepository,
    $apiUsage,
    $scriptedLlm,
    $personalities,
    null,
    null,
    8,
    100,
    null,
    30,
    new PermissionManager(new PermissionRepository($pdo), new ToolRepository($pdo))
);

// 承認フロー: safe -> approval -> approve -> complete
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('datetime_now', [])],
    ['content' => '', 'tool_calls' => agentToolCall('schedule_create', ['title' => 'Agent登録テスト', 'start_at' => '2030-05-01T10:00', 'end_at' => '2030-05-01T11:00'])],
    ['content' => '予定を登録しました。', 'tool_calls' => []],
];
$run = $agent->start($userId, '明日の予定を登録して');
check($run['status'] === 'waiting_approval', '承認必須ツールで実行が承認待ちになること');
$pendingStep = $agentRuns->pendingApprovalStep((int)$run['id']);
check($pendingStep !== null && $pendingStep['tool_id'] === 'schedule_create', '承認待ちステップが記録されること');
check(count($scheduleRepository->listForUser($userId, 'all', null, 'Agent登録テスト', '2000-01-01 00:00:00')) === 0, '承認前には予定が作成されないこと');
$run = $agent->resume((int)$run['id'], $userId, true);
check($run['status'] === 'completed', '承認後に実行が完了すること');
check(str_contains((string)$run['result'], '予定を登録'), '最終結果が保存されること');
check(count($scheduleRepository->listForUser($userId, 'all', null, 'Agent登録テスト', '2000-01-01 00:00:00')) === 1, '承認後に予定が作成されること');
$steps = $agentRuns->stepsForRun((int)$run['id']);
check(count($steps) === 2, 'ツール呼び出しがステップ記録されること');
check((int)$pdo->query("SELECT COUNT(*) FROM api_usage WHERE purpose = 'agent'")->fetchColumn() >= 3, 'Agent実行のAPI使用量が記録されること');
$capturedFirst = $scriptedLlm->captured[0]['options'] ?? [];
check(isset($capturedFirst['tools']) && isset($capturedFirst['tool_choice']), 'LLMへツール定義が渡されること');
$lastMessages = end($scriptedLlm->captured)['messages'];
$toolMessages = array_values(array_filter($lastMessages, static fn ($m) => ($m['role'] ?? '') === 'tool'));
check(count($toolMessages) === 2, 'ツール結果がメッセージへ再構築されること');

// 拒否フロー: 予定は作成されず完了する
$scriptedLlm->captured = [];
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('schedule_create', ['title' => '拒否テスト予定', 'start_at' => '2030-05-02T10:00'])],
    ['content' => '登録をやめました。', 'tool_calls' => []],
];
$run = $agent->start($userId, '予定を登録して');
check($run['status'] === 'waiting_approval', '2回目の実行も承認待ちになること');
$run = $agent->resume((int)$run['id'], $userId, false);
check($run['status'] === 'completed', '拒否後も実行が完了できること');
check(count($scheduleRepository->listForUser($userId, 'all', null, '拒否テスト予定', '2000-01-01 00:00:00')) === 0, '拒否した予定は作成されないこと');
$rejectSteps = $agentRuns->stepsForRun((int)$run['id']);
check($rejectSteps[0]['status'] === 'skipped', '拒否したステップがskippedになること');

// 最大ステップ数: 常にツール呼び出しを返すと失敗する
$scriptedLlmAlwaysTool = new class implements ChatModelInterface {
    public function complete(array $messages, string $model, array $options = []): array
    {
        $message = ['role' => 'assistant', 'content' => '', 'tool_calls' => agentToolCall('datetime_now', [])];
        return ['content' => '', 'usage' => [], 'model' => $model, 'id' => 'x', 'raw' => ['choices' => [['message' => $message]]]];
    }
    public function stream(array $messages, string $model, callable $onDelta, array $options = []): array
    {
        return $this->complete($messages, $model, $options);
    }
};
$loopAgent = new AgentService($agentRuns, $toolService, $modelsRepository, $apiUsage, $scriptedLlmAlwaysTool, $personalities, null, null, 5, 100, null, 30, new PermissionManager(new PermissionRepository($pdo), new ToolRepository($pdo)));
$run = $loopAgent->start($userId, '無限ループテスト');
check($run['status'] === 'failed', '無限ループが中断されること');
check(str_contains((string)$run['error_message'], '繰り返') || str_contains((string)$run['error_message'], '最大ステップ数'), '反復または最大ステップ数で中断されること');

// 上限到達時はツールを外して最終回答を生成する
$scriptedLlm->captured = [];
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('memory_search', ['query' => '上限確認1'])],
    ['content' => '', 'tool_calls' => agentToolCall('memory_search', ['query' => '上限確認2'])],
    ['content' => '途中結果を整理しました。', 'tool_calls' => []],
];
$limitedAgent = new AgentService($agentRuns, $toolService, $modelsRepository, $apiUsage, $scriptedLlm, $personalities, null, null, 2, 100, null, 30, new PermissionManager(new PermissionRepository($pdo), new ToolRepository($pdo)));
$run = $limitedAgent->start($userId, '上限確認テスト');
check($run['status'] === 'completed', '最大ステップ到達時に途中結果で完了できること');
check(str_contains((string)$run['result'], '途中結果'), '上限到達時の最終回答が保存されること');
$lastOptions = end($scriptedLlm->captured)['options'];
check(!isset($lastOptions['tools']), '上限到達後の最終回答ではツール定義を送らないこと');

// 無効化ツール: 実行せずエラー結果を返す
$datetimeRow = $toolRepository->findByKey('datetime_now');
$toolRepository->setEnabled((int)$datetimeRow['id'], false);
check(!$toolService->has('datetime_now'), '無効化したツールが利用不可になること');
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('datetime_now', [])],
    ['content' => 'ツールが使えませんでした。', 'tool_calls' => []],
];
$run = $agent->start($userId, '現在時刻を教えて');
check($run['status'] === 'completed', '無効ツールでも実行が完了できること');
$disabledSteps = $agentRuns->stepsForRun((int)$run['id']);
check($disabledSteps[0]['status'] === 'failed', '無効ツールのステップが失敗として記録されること');
$toolRepository->setEnabled((int)$datetimeRow['id'], true);

$invalidObjective = false;
try {
    $agent->start($userId, '');
} catch (InvalidArgumentException) {
    $invalidObjective = true;
}
check($invalidObjective, '空の依頼を拒否すること');

$skillRoot = sys_get_temp_dir() . '/netnavi-skills-' . bin2hex(random_bytes(4));
mkdir($skillRoot . '/travel-planner/references', 0775, true);
$skillMarkdown = <<<'MD'
---
name: travel-planner
description: 旅行予定の整理と確認項目の作成を支援する
version: 1.0.0
tags: [旅行, 予定]
---

# 旅行支援

旅行の相談では目的地、日程、移動手段、宿泊、持ち物を確認する。
詳細は references/guide.md を参照する。
MD;
file_put_contents($skillRoot . '/travel-planner/SKILL.md', $skillMarkdown);
file_put_contents($skillRoot . '/travel-planner/references/guide.md', "持ち物チェックリストを先に確認する。");

$skillRepository = new SkillRepository($pdo);
$skillService = new SkillService($skillRepository, new SkillLoader(), $skillRoot);
$scanResult = $skillService->scanAndRegister($userId);
check($scanResult['registered'] === 1 && $scanResult['errors'] === [], 'ローカルスキルをスキャン登録できること');
$skill = $skillRepository->findByName('travel-planner');
check($skill !== null && $skill['status'] === 'installed', 'スキャンしたスキルが未有効で登録されること');
check($skillService->contextFor('travel-plannerを使って旅行計画を整理して') === '', '未有効スキルがプロンプトへ注入されないこと');
check(str_contains((string)$skill['manifest_json'], 'references/guide.md'), 'スキル内ファイル一覧が保存されること');
check((int)$pdo->query("SELECT COUNT(*) FROM skill_install_history WHERE action = 'installed'")->fetchColumn() === 1, 'スキル登録履歴が記録されること');

mkdir($skillRoot . '/wrong-dir', 0775, true);
file_put_contents($skillRoot . '/wrong-dir/SKILL.md', "---\nname: mismatched-skill\ndescription: 名前不一致の確認\n---\n\n本文");
$scanWithError = $skillService->scanAndRegister($userId);
check(count($scanWithError['errors']) === 1 && $skillRepository->findByName('mismatched-skill') === null, 'ディレクトリ名とnameが一致しないスキルを登録しないこと');

$skillService->setStatus((int)$skill['id'], 'enabled', $userId);
check($skillRepository->find((int)$skill['id'])['status'] === 'enabled', 'スキルを有効化できること');
$skillService->updatePermissions((int)$skill['id'], ['memory.search', 'web_search'], $userId);
$permissions = $skillRepository->permissionsFor((int)$skill['id']);
check($permissions['memory.search'] === true && $permissions['web_search'] === true && $permissions['file.write'] === false, 'スキル権限を保存できること');

$context = $skillService->contextFor('travel-plannerを使って旅行計画を整理して');
check(str_contains($context, '第1段階: 利用可能なスキル'), 'スキル一覧がプロンプトへ含まれること');
check(str_contains($context, '旅行の相談では目的地'), '関連スキル本文がプロンプトへ含まれること');
check(str_contains($context, '持ち物チェックリスト'), '参照ファイルがプロンプトへ含まれること');
check(!str_contains($skillService->contextFor('天気について教えて'), '旅行の相談では目的地'), '無関係な会話ではスキル本文を省略すること');
$loader = new SkillLoader();
check($loader->readTextFile($skillRoot . '/travel-planner', '../SKILL.md') === null, 'スキル参照のパストラバーサルを拒否すること');
$rejected = false;
try {
    $loader->parseMarkdown("---\nname: bad-skill\n---\n\n本文");
} catch (InvalidArgumentException) {
    $rejected = true;
}
check($rejected, 'descriptionがないSKILL.mdを拒否すること');

$pasteMarkdown = <<<'MD'
---
name: note-taker
description: 簡単なメモ整理を支援する
---

# メモ整理

箇条書きで要点を整理する。
MD;
$pasteSkillId = $skillService->installMarkdown($pasteMarkdown, $userId);
check(is_file($skillRoot . '/note-taker/SKILL.md'), '貼り付けたSKILL.mdを保存できること');
$skillService->remove($pasteSkillId, $userId);
check($skillRepository->find($pasteSkillId)['status'] === 'removed' && !is_dir($skillRoot . '/note-taker'), 'スキルを削除できること');

[$serviceWithSkills, $agentWithSkills] = makeChatStack($pdo, $memoryLlm, null, $skillService);
$before = count($memoryLlm->captured);
$serviceWithSkills->sendReply($userId, null, 'travel-plannerを使って旅行計画を立てて', $agentWithSkills);
$skillMessages = $memoryLlm->captured[$before];
check(str_contains((string)$skillMessages[0]['content'], '旅行の相談では目的地'), '有効スキルがチャットプロンプトへ注入されること');
file_put_contents($skillRoot . '/travel-planner/SKILL.md', str_replace('version: 1.0.0', 'version: 1.0.1', $skillMarkdown));
$skillService->scanAndRegister($userId);
$permissionsAfterUpdate = $skillRepository->permissionsFor((int)$skill['id']);
check($permissionsAfterUpdate['memory.search'] === false && $permissionsAfterUpdate['web_search'] === false, 'スキル更新後に権限を再確認すること');
remove_tree($skillRoot);

$keyPath = sys_get_temp_dir() . '/netnavi-test-' . bin2hex(random_bytes(4)) . '.key';
$secrets = new SecretManager($keyPath);
$encrypted = $secrets->encrypt('test-secret-value');
check($encrypted !== 'test-secret-value' && $secrets->decrypt($encrypted) === 'test-secret-value', '秘密情報を暗号化・復号できること');
check($secrets->decrypt('v1:invalid') === null, '不正な暗号化データを復号しないこと');
@unlink($keyPath);


// --- Phase 6: Marketplace ---
$githubSkillMd = <<<'MD'
---
name: alpha-skill
description: Alpha skill for testing
version: 1.2.0
---

# Alpha

Test body.
MD;
$githubTree = [
    'tree' => [
        ['path' => 'README.md', 'type' => 'blob', 'mode' => '100644', 'size' => 100],
        ['path' => 'skills/alpha-skill/SKILL.md', 'type' => 'blob', 'mode' => '100644', 'size' => strlen($githubSkillMd)],
        ['path' => 'skills/alpha-skill/references/guide.md', 'type' => 'blob', 'mode' => '100644', 'size' => 50],
        ['path' => 'skills/alpha-skill/scripts/run.sh', 'type' => 'blob', 'mode' => '100644', 'size' => 30],
        ['path' => 'skills/beta-skill/SKILL.md', 'type' => 'blob', 'mode' => '100644', 'size' => 100],
        ['path' => 'skills/evil/link.md', 'type' => 'blob', 'mode' => '120000', 'size' => 10],
    ],
    'truncated' => false,
];
$fakeGitHub = static function (string $url) use ($githubTree, $githubSkillMd): array {
    if (str_contains($url, '/git/trees/')) {
        return ['status' => 200, 'body' => json_encode($githubTree)];
    }
    if (str_contains($url, 'api.github.com/repos/')) {
        return ['status' => 200, 'body' => json_encode(['default_branch' => 'main', 'license' => ['spdx_id' => 'MIT']])];
    }
    if (str_contains($url, 'raw.githubusercontent.com/')) {
        if (str_ends_with($url, 'skills/alpha-skill/SKILL.md')) {
            return ['status' => 200, 'body' => $githubSkillMd];
        }
        if (str_ends_with($url, 'skills/alpha-skill/references/guide.md')) {
            return ['status' => 200, 'body' => "# Guide\nalpha reference"];
        }
        if (str_ends_with($url, 'skills/alpha-skill/scripts/run.sh')) {
            return ['status' => 200, 'body' => "echo hi"];
        }
        if (str_ends_with($url, 'skills/beta-skill/SKILL.md')) {
            return ['status' => 200, 'body' => "---\nname: beta-skill\ndescription: Beta skill\n---\n\nbeta body"];
        }
        return ['status' => 404, 'body' => ''];
    }

    return ['status' => 404, 'body' => '{}'];
};

$marketplaceCache = sys_get_temp_dir() . '/netnavi-mkt-' . bin2hex(random_bytes(4));
$marketplace = new MarketplaceService(['o/r'], $marketplaceCache, ['github:o/r' => $fakeGitHub]);
$search = $marketplace->search('alpha');
check($search['errors'] === [] && count($search['results']) === 1, 'Marketplace検索でスキルが見つかること');
check($search['results'][0]['name'] === 'alpha-skill' && $search['results'][0]['description'] === 'Alpha skill for testing', '検索結果に説明が含まれること');
check($search['results'][0]['license'] === 'MIT', 'ライセンス情報が含まれること');
$searchAll = $marketplace->search('');
check(count($searchAll['results']) === 2, '空検索で全スキルが返ること');

$preview = $marketplace->preview('github:o/r', 'o/r@skills/alpha-skill');
check($preview['name'] === 'alpha-skill' && in_array('references/guide.md', $preview['files'], true), 'プレビューで同梱ファイルを確認できること');
$invalidRef = false;
try {
    $marketplace->preview('github:o/r', 'o/r@../etc/passwd');
} catch (InvalidArgumentException) {
    $invalidRef = true;
}
check($invalidRef, 'パストラバーサルを含むrefを拒否すること');
$invalidConnector = false;
try {
    $marketplace->preview('github:unknown/x', 'x');
} catch (InvalidArgumentException) {
    $invalidConnector = true;
}
check($invalidConnector, '未知のコネクタを拒否すること');

$mktSkillRoot = sys_get_temp_dir() . '/netnavi-mktskill-' . bin2hex(random_bytes(4));
mkdir($mktSkillRoot, 0775, true);
$mktSkillService = new SkillService($skillRepository, new SkillLoader(), $mktSkillRoot);
$mktSkillId = $marketplace->install('github:o/r', 'o/r@skills/alpha-skill', $mktSkillService, $userId);
check(is_file($mktSkillRoot . '/alpha-skill/SKILL.md'), 'MarketplaceスキルのSKILL.mdを保存できること');
check(is_file($mktSkillRoot . '/alpha-skill/references/guide.md'), '同梱referencesファイルを保存できること');
check(is_file($mktSkillRoot . '/alpha-skill/scripts/run.sh'), '同梱scriptsファイルを保存できること（実行はしない）');
$mktSkillRow = $skillRepository->find($mktSkillId);
check($mktSkillRow['source_type'] === 'github' && str_contains((string)$mktSkillRow['source_url'], 'github.com/o/r'), '取得元が記録されること');
check($mktSkillRow['version'] === '1.2.0', 'バージョンが記録されること');
check(is_file($marketplaceCache . '/o_r_tree.json'), 'カタログがキャッシュされること');

$evilFiles = ['../evil.md' => 'x'];
$evilRejected = false;
try {
    $mktSkillService->installPackage($githubSkillMd, $evilFiles, 'github', 'https://example.com', $userId);
} catch (InvalidArgumentException) {
    $evilRejected = true;
}
check($evilRejected, 'インストール時のパストラバーサルを拒否すること');
$hiddenRejected = false;
try {
    $mktSkillService->installPackage($githubSkillMd, ['.htaccess' => 'x'], 'github', 'https://example.com', $userId);
} catch (InvalidArgumentException) {
    $hiddenRejected = true;
}
check($hiddenRejected, '隠しファイルのインストールを拒否すること');
check(!is_file($mktSkillRoot . '/.htaccess') && !is_file($mktSkillRoot . '/evil.md'), '不正ファイルが書き込まれないこと');
$mktSkillService->installPackage($githubSkillMd, ['REFERENCE.md' => 'x'], 'github', 'https://example.com', $userId);
check(is_file($mktSkillRoot . '/alpha-skill/REFERENCE.md'), 'ルート直下の参考ファイルを保存できること');

// 更新フロー: 内容変更で権限がリセットされること
$mktSkillService->setStatus($mktSkillId, 'enabled', $userId);
$mktSkillService->updatePermissions($mktSkillId, ['memory.search'], $userId);
$updatedMd = str_replace('version: 1.2.0', 'version: 1.3.0', $githubSkillMd);
$mktSkillService->installPackage($updatedMd, [], 'github', 'https://github.com/o/r', $userId);
$mktPermissions = $skillRepository->permissionsFor($mktSkillId);
check($mktPermissions['memory.search'] === false, 'Marketplace更新で権限がリセットされること');
check($skillRepository->find($mktSkillId)['version'] === '1.3.0', 'Marketplace更新でバージョンが更新されること');
$history = $skillRepository->historyFor($mktSkillId, 5);
check($history !== [] && $history[0]['source_type'] === 'github', 'インストール履歴に取得元が記録されること');
remove_tree($mktSkillRoot);
remove_tree($marketplaceCache);


// simple_line_diff
check(simple_line_diff('aaa
bbb', 'aaa
bbb') === [], '差分なしなら空配列が返ること');
$d = simple_line_diff('aaa
bbb
ccc', 'aaa
xxx
ccc');
check(in_array('- bbb', $d, true) && in_array('+ xxx', $d, true) && !in_array('- aaa', $d, true), '変更行のみ差分に含まれること');
$d = simple_line_diff('aaa', 'aaa
bbb');
check(in_array('+ bbb', $d, true) && !in_array('- aaa', $d, true), '追加のみの差分が返ること');

// --- Phase 6: MCP ---
$mcpRequests = [];
$mcpTransport = static function (string $url, array $headers, string $body) use (&$mcpRequests): array {
    $mcpRequests[] = ['url' => $url, 'headers' => $headers, 'body' => json_decode($body, true)];
    $method = $mcpRequests[count($mcpRequests) - 1]['body']['method'] ?? '';
    $id = $mcpRequests[count($mcpRequests) - 1]['body']['id'] ?? null;
    $responseHeaders = [];
    if ($method === 'initialize') {
        $responseHeaders = ['mcp-session-id' => 'sess-123'];
        $result = ['protocolVersion' => '2024-11-05', 'serverInfo' => ['name' => 'fake-mcp', 'version' => '0.1'], 'capabilities' => []];
    } elseif ($method === 'tools/list') {
        $result = ['tools' => [
            ['name' => 'echo', 'description' => 'Echo text', 'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']]],
            ['name' => 'stale-tool', 'description' => 'Will be removed', 'inputSchema' => ['type' => 'object']],
        ]];
    } elseif ($method === 'tools/call') {
        $result = ['content' => [['type' => 'text', 'text' => 'echo-result']]];
    } else {
        $result = [];
    }
    if ($id === null) {
        return ['status' => 202, 'body' => '', 'headers' => $responseHeaders];
    }

    return ['status' => 200, 'body' => json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]), 'headers' => $responseHeaders];
};

$mcpClient = new McpClient('https://mcp.example.com/mcp', 'token-abc', $mcpTransport);
$mcpRequests = [];
$mcpClient->initialize();
$clientTools = $mcpClient->listTools();
check(count($clientTools) === 2 && $clientTools[0]['name'] === 'echo', 'MCP tools/listを取得できること');
check(($mcpRequests[2]['headers']['Mcp-Session-Id'] ?? null) === 'sess-123', 'MCPセッションIDを引き継ぐこと');
check(($mcpRequests[0]['headers']['Authorization'] ?? null) === 'Bearer token-abc', 'Bearer認証ヘッダを送信すること');
$callResult = $mcpClient->callTool('echo', ['text' => 'hi']);
check(is_array($callResult['content'] ?? null), 'MCP tools/callを実行できること');
check(($mcpRequests[3]['body']['params']['name'] ?? null) === 'echo', 'tools/callのパラメータが正しいこと');
$badClient = false;
try {
    new McpClient('ftp://example.com');
} catch (InvalidArgumentException) {
    $badClient = true;
}
check($badClient, 'http(s)以外のエンドポイントを拒否すること');

// SSE応答の解釈
$sseTransport = static function (string $url, array $headers, string $body): array {
    $decoded = json_decode($body, true);
    $id = $decoded['id'] ?? 1;
    $sse = "event: message\ndata: {\"jsonrpc\":\"2.0\",\"id\":{$id},\"result\":{\"content\":[{\"type\":\"text\",\"text\":\"sse-ok\"}]}}\n\n";

    return ['status' => 200, 'body' => $sse, 'headers' => []];
};
$sseClient = new McpClient('https://mcp.example.com/mcp', null, $sseTransport);
$sseResult = $sseClient->callTool('echo', []);
check(($sseResult['content'][0]['text'] ?? null) === 'sse-ok', 'SSE形式の応答を解釈できること');

// McpService
$mcpServers = new McpServerRepository($pdo);
$systemSettings = new SystemSettingRepository($pdo);
$mcpKeyPath = sys_get_temp_dir() . '/netnavi-mcp-' . bin2hex(random_bytes(4)) . '.key';
$mcpSecrets = new SecretManager($mcpKeyPath);
$mcpFactory = static function (array $server, ?string $token) use (&$mcpTransport): McpClient {
    return new McpClient((string)$server['endpoint'], $token, $mcpTransport);
};
$mcpService = new McpService($mcpServers, $toolRepository, $systemSettings, $mcpSecrets, $mcpFactory);
$mcpServerId = $mcpService->register('test-mcp', 'https://mcp.example.com/mcp', 'bearer', 'secret-token');
check($mcpServerId > 0, 'MCPサーバーを登録できること');
$mcpServerRow = $mcpServers->find($mcpServerId);
check(str_contains((string)$mcpServerRow['auth_secret_ref'], 'mcp_token_'), 'トークン参照が記録されること');
$storedToken = $systemSettings->get((string)$mcpServerRow['auth_secret_ref'], '');
check($storedToken !== '' && $storedToken !== 'secret-token', 'トークンが暗号化して保存されること');
$duplicateServer = false;
try {
    $mcpService->register('test-mcp', 'https://mcp.example.com/mcp', 'none', '');
} catch (InvalidArgumentException) {
    $duplicateServer = true;
}
check($duplicateServer, '同名サーバーの重複登録を拒否すること');

$mcpRequests = [];
$syncResult = $mcpService->testAndSync($mcpServerId);
check($syncResult['tools'] === 2 && count($syncResult['synced']) === 2, 'MCPツールを同期できること');
check($mcpServers->find($mcpServerId)['status'] === 'connected', '接続成功でステータスがconnectedになること');
$echoKey = McpService::toolKey($mcpServerId, 'echo');
$mcpToolRow = $toolRepository->findByKey($echoKey);
check($mcpToolRow !== null && $mcpToolRow['implementation_type'] === 'mcp' && $mcpToolRow['permission_level'] === 'approval', 'MCPツールがapproval権限で登録されること');
check(($mcpRequests[0]['headers']['Authorization'] ?? null) === 'Bearer secret-token', '保存したトークンで接続すること');

// stale removal: tools/listが減った場合に行が削除されること
$staleKey = McpService::toolKey($mcpServerId, 'stale-tool');
check($toolRepository->findByKey($staleKey) !== null, 'staleツールが同期で登録されること');
$toolRepository->deleteStaleMcp($mcpServerId, [$echoKey]);
check($toolRepository->findByKey($staleKey) === null && $toolRepository->findByKey($echoKey) !== null, '古いMCPツール行が削除されること');

// proxies: 有効化したサーバーのみ
check($mcpService->proxies() === [], '無効サーバーのプロキシは生成されないこと');
$mcpService->setEnabled($mcpServerId, true);
$proxies = $mcpService->proxies();
check(count($proxies) === 1 && $proxies[0]->key() === $echoKey, '有効サーバーのプロキシが生成されること');
check($proxies[0]->permissionLevel() === 'approval', 'MCPプロキシが承認必須であること');
$proxyResult = $proxies[0]->execute(['text' => 'hi'], $userId);
check(($proxyResult['text'] ?? null) === 'echo-result', 'MCPプロキシ経由でツールを実行できること');

// 削除でトークンとツール行が消えること
$mcpService->deleteServer($mcpServerId);
check($mcpServers->find($mcpServerId) === null, 'MCPサーバーを削除できること');
check($toolRepository->findByKey($echoKey) === null, '関連ツール行が削除されること');
check($systemSettings->get('mcp_token_' . $mcpServerId, '') === '', 'トークンが削除されること');
@unlink($mcpKeyPath);


// --- Chat + Tool 統合テスト ---
[$chatSvc, $chatAgent] = makeChatStack($pdo, $scriptedLlm);
$chatRuns = new AgentRunRepository($pdo);

// 1. 自動実行ツール: datetime_nowを使う応答
$scriptedLlm->captured = [];
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('datetime_now', [])],
    ['content' => '現在時刻をお伝えしました。', 'tool_calls' => []],
];
$events = [];
$r = $chatSvc->sendReply($userId, null, '今何時？', $chatAgent, static function (array $e) use (&$events): void {
    $events[] = $e;
});
check($r['status'] === 'completed' && $r['content'] === '現在時刻をお伝えしました。', 'チャットでツール利用の応答が完了すること');
check(in_array('tool_start', array_column($events, 'type'), true) && in_array('tool_end', array_column($events, 'type'), true), 'ツール実行イベントが発火すること');
$chatRunRow = $chatRuns->findForUser((int)$r['run_id'], $userId);
check($chatRunRow['trigger_type'] === 'chat' && $chatRunRow['conversation_id'] !== null, 'チャット実行がtrigger_type=chatで記録されること');
$chatSteps = $chatRuns->stepsForRun((int)$r['run_id']);
check(count($chatSteps) === 1 && $chatSteps[0]['tool_id'] === 'datetime_now' && $chatSteps[0]['status'] === 'success', 'ツール実行ステップが記録されること');

// 2. 複数ツール連続実行
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('datetime_now', [])],
    ['content' => '', 'tool_calls' => agentToolCall('memory_save', ['category' => 'preference', 'title' => '統合テスト記憶', 'content' => 'テスト用の記憶'])],
    ['content' => '時刻を確認し記憶しました。', 'tool_calls' => []],
];
$r = $chatSvc->sendReply($userId, null, '今の時刻を確認してメモして', $chatAgent);
check($r['status'] === 'completed', '複数ツール連続実行が完了すること');
check(count($chatRuns->stepsForRun((int)$r['run_id'])) === 2, '複数ステップが記録されること');

// 2b. LLM判断の改善フィードバック記録
$feedbackBefore = (int)$pdo->query('SELECT COUNT(*) FROM improvement_feedback')->fetchColumn();
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('improvement_feedback', ['operation' => 'chat', 'observed_issue' => '検索結果を確認せず古い日付を案内した', 'suspected_cause' => '日付確認の手順が不足していた'])],
    ['content' => '記録しました。', 'tool_calls' => []],
];
$r = $chatSvc->sendReply($userId, null, 'さっきの回答は間違っていた', $chatAgent);
check($r['status'] === 'completed', '改善フィードバック記録後にチャットが完了すること');
check((int)$pdo->query('SELECT COUNT(*) FROM improvement_feedback')->fetchColumn() === $feedbackBefore + 1, 'LLMのツール呼び出しで改善フィードバックが保存されること');

// 3. 承認必須ツール: schedule_create
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('schedule_create', ['title' => 'チャット承認テスト', 'start_at' => '2030-06-01T10:00'])],
    ['content' => '予定を登録しました。', 'tool_calls' => []],
];
$events = [];
$r = $chatSvc->sendReply($userId, null, '予定を登録して', $chatAgent, static function (array $e) use (&$events): void {
    $events[] = $e;
});
check($r['status'] === 'waiting_approval', '承認必須ツールで承認待ちになること');
check(in_array('approval_wait', array_column($events, 'type'), true), '承認待ちイベントが発火すること');
$convMessages = (new MessageRepository($pdo))->listByConversation((int)$r['conversation_id']);
check(count(array_filter($convMessages, static fn ($m) => $m['role'] === 'assistant')) === 0, '承認待ち中はassistantメッセージを保存しないこと');
check(count($scheduleRepository->listForUser($userId, 'all', null, 'チャット承認テスト', '2000-01-01 00:00:00')) === 0, '承認前に予定が作成されないこと');
$pending = $chatSvc->pendingApproval($userId, (int)$r['conversation_id']);
check($pending !== null && $pending['tool'] === 'schedule_create' && $pending['run_id'] === (int)$r['run_id'], '承認待ち情報を取得できること');

// 4. 承認待ち中の新規送信は拒否
$blocked = false;
try {
    $chatSvc->sendReply($userId, (int)$r['conversation_id'], '別のメッセージ', $chatAgent);
} catch (InvalidArgumentException) {
    $blocked = true;
}
check($blocked, '承認待ち中の新規送信を拒否すること');

// 5. 承認で実行再開
$scriptedLlm->responses = [
    ['content' => '予定を登録しました。', 'tool_calls' => []],
];
$r2 = $chatSvc->resumeRun($userId, (int)$r['run_id'], true, $chatAgent);
check($r2['status'] === 'completed', '承認後に完了すること');
check(count($scheduleRepository->listForUser($userId, 'all', null, 'チャット承認テスト', '2000-01-01 00:00:00')) === 1, '承認後に予定が作成されること');
$convMessages = (new MessageRepository($pdo))->listByConversation((int)$r['conversation_id']);
check(count(array_filter($convMessages, static fn ($m) => $m['role'] === 'assistant')) === 1, '完了後にassistantメッセージが保存されること');

// 6. 二重承認の防止: 同じrunを再度承認できない
$doubleApprove = false;
try {
    $chatSvc->resumeRun($userId, (int)$r['run_id'], true, $chatAgent);
} catch (InvalidArgumentException) {
    $doubleApprove = true;
}
check($doubleApprove, '完了済みの実行を再承認できないこと');
check(count($scheduleRepository->listForUser($userId, 'all', null, 'チャット承認テスト', '2000-01-01 00:00:00')) === 1, '二重承認で予定が増えないこと');

// 7. 拒否フロー
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('schedule_create', ['title' => 'チャット拒否テスト', 'start_at' => '2030-06-02T10:00'])],
    ['content' => '登録をやめました。', 'tool_calls' => []],
];
$r = $chatSvc->sendReply($userId, null, '予定を登録して', $chatAgent);
check($r['status'] === 'waiting_approval', '拒否テストでも承認待ちになること');
$scriptedLlm->responses = [
    ['content' => '登録をやめました。', 'tool_calls' => []],
];
$r3 = $chatSvc->resumeRun($userId, (int)$r['run_id'], false, $chatAgent);
check($r3['status'] === 'completed', '拒否後も完了できること');
check(count($scheduleRepository->listForUser($userId, 'all', null, 'チャット拒否テスト', '2000-01-01 00:00:00')) === 0, '拒否した予定は作成されないこと');

// 8. キャンセルフロー
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('schedule_create', ['title' => 'キャンセルテスト', 'start_at' => '2030-06-03T10:00'])],
];
$r = $chatSvc->sendReply($userId, null, '予定を登録して', $chatAgent);
check($r['status'] === 'waiting_approval', 'キャンセルテストで承認待ちになること');
$cancelResult = $chatSvc->cancelRun($userId, (int)$r['run_id'], $chatAgent);
check($cancelResult['status'] === 'cancelled', '承認待ちをキャンセルできること');
check(count($scheduleRepository->listForUser($userId, 'all', null, 'キャンセルテスト', '2000-01-01 00:00:00')) === 0, 'キャンセルで予定は作成されないこと');
$cancelMessages = (new MessageRepository($pdo))->listByConversation((int)$r['conversation_id']);
$lastCancel = end($cancelMessages);
check($lastCancel['role'] === 'assistant' && str_contains($lastCancel['content'], 'キャンセル'), 'キャンセル通知が会話に残ること');
// キャンセル後は新規送信できること
$scriptedLlm->responses = [['content' => '了解です。', 'tool_calls' => []]];
$rAfter = $chatSvc->sendReply($userId, (int)$r['conversation_id'], '次の話題', $chatAgent);
check($rAfter['status'] === 'completed', 'キャンセル後に新規送信できること');

// 9. 期限切れ承認
$scriptedLlm->responses = [
    ['content' => '', 'tool_calls' => agentToolCall('schedule_create', ['title' => '期限切れテスト', 'start_at' => '2030-06-04T10:00'])],
];
$r = $chatSvc->sendReply($userId, null, '予定を登録して', $chatAgent);
check($r['status'] === 'waiting_approval', '期限切れテストで承認待ちになること');
$pdo->exec("UPDATE agent_runs SET approval_expires_at = datetime('now', '-1 hour') WHERE id = " . (int)$r['run_id']);
$expired = false;
try {
    $chatSvc->resumeRun($userId, (int)$r['run_id'], true, $chatAgent);
} catch (InvalidArgumentException $e) {
    $expired = str_contains($e->getMessage(), '期限');
}
check($expired, '期限切れの承認を拒否すること');
check(count($scheduleRepository->listForUser($userId, 'all', null, '期限切れテスト', '2000-01-01 00:00:00')) === 0, '期限切れで予定は作成されないこと');
$expiredRun = $chatRuns->findForUser((int)$r['run_id'], $userId);
check($expiredRun['status'] === 'failed', '期限切れで実行が失敗終了すること');

// 10. Tool非対応モデルのフォールバック
$fallbackLlm = new class implements ChatModelInterface {
    public int $calls = 0;
    public function complete(array $messages, string $model, array $options = []): array
    {
        $this->calls++;
        if ($this->calls === 1 && isset($options['tools'])) {
            throw new RuntimeException('OpenRouter APIエラー (HTTP 400): tools is not supported for this model');
        }
        return [
            'content' => 'ツールなしで応答しました。',
            'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5, 'total_tokens' => 10, 'cost' => 0.0],
            'model' => $model,
            'id' => 'gen-fallback',
            'raw' => ['choices' => [['message' => ['role' => 'assistant', 'content' => 'ツールなしで応答しました。']]]],
        ];
    }
    public function stream(array $messages, string $model, callable $onDelta, array $options = []): array
    {
        return $this->complete($messages, $model, $options);
    }
};
[$fallbackChat, $fallbackAgent] = makeChatStack($pdo, $fallbackLlm);
$r = $fallbackChat->sendReply($userId, null, 'フォールバック確認', $fallbackAgent);
check($r['status'] === 'completed' && $r['content'] === 'ツールなしで応答しました。', 'Tool非対応モデルでフォールバック応答できること');
check($fallbackLlm->calls === 2, 'ツールなしで1回だけリトライされること');

// 11. LLMエラー時もユーザーへメッセージが残り、会話履歴が壊れないこと
$errorLlm = new class implements ChatModelInterface {
    public function complete(array $messages, string $model, array $options = []): array
    {
        throw new RuntimeException('OpenRouter APIエラー (HTTP 500): upstream error');
    }
    public function stream(array $messages, string $model, callable $onDelta, array $options = []): array
    {
        return $this->complete($messages, $model, $options);
    }
};
[$errorChat, $errorAgent] = makeChatStack($pdo, $errorLlm);
$r = $errorChat->sendReply($userId, null, 'エラー発生させて', $errorAgent);
check($r['status'] === 'failed', 'LLMエラーで実行が失敗すること');
check(str_contains($r['content'], '完了できませんでした'), '失敗時にユーザー向けメッセージが返ること');
$errorMessages = (new MessageRepository($pdo))->listByConversation((int)$r['conversation_id']);
check(count(array_filter($errorMessages, static fn ($m) => $m['role'] === 'assistant')) === 1, '失敗時もassistantメッセージが保存されること');
check((int)$pdo->query("SELECT COUNT(*) FROM api_usage WHERE purpose = 'chat' AND status = 'error'")->fetchColumn() >= 1, 'チャットのエラー使用量が記録されること');

// 12. 同一ツール呼び出しの反復防止
$repeatLlm = new class implements ChatModelInterface {
    public function complete(array $messages, string $model, array $options = []): array
    {
        $message = ['role' => 'assistant', 'content' => '', 'tool_calls' => agentToolCall('datetime_now', [])];
        return ['content' => '', 'usage' => [], 'model' => $model, 'id' => 'x', 'raw' => ['choices' => [['message' => $message]]]];
    }
    public function stream(array $messages, string $model, callable $onDelta, array $options = []): array
    {
        return $this->complete($messages, $model, $options);
    }
};
[$repeatChat, $repeatAgent] = makeChatStack($pdo, $repeatLlm);
$r = $repeatChat->sendReply($userId, null, '反復テスト', $repeatAgent);
check($r['status'] === 'failed' && str_contains((string)$r['content'], '完了できませんでした'), 'チャットでも反復ループが中断されること');


// ---- 権限管理（PermissionManager） ----
{
    $toolRepo = new ToolRepository($pdo);
    $permRepo = new PermissionRepository($pdo);
    $permManager = new PermissionManager($permRepo, $toolRepo);

    $toolRepo->insertMcp([
        'key' => 'mcp_1_get_weather',
        'name' => 'get_weather',
        'description' => '天気取得',
        'schema' => '{"type":"object","properties":{}}',
        'ref' => '1:get_weather',
    ]);
    $toolRepo->insertMcp([
        'key' => 'mcp_1_delete_schedule',
        'name' => 'delete_schedule',
        'description' => '予定削除',
        'schema' => '{"type":"object","properties":{}}',
        'ref' => '1:delete_schedule',
    ]);

    $weatherTool = new McpProxyTool('mcp_1_get_weather', 'get_weather', 'get_weather', 'desc', ['type' => 'object', 'properties' => new stdClass()], 'http://127.0.0.1:9/mcp', null, null);
    $deleteTool = new McpProxyTool('mcp_1_delete_schedule', 'delete_schedule', 'delete_schedule', 'desc', ['type' => 'object', 'properties' => new stdClass()], 'http://127.0.0.1:9/mcp', null, null);
    $adminUser = 1;

    check($deleteTool->dangerous() === true, 'MCPツール名にdeleteを含む場合dangerousであること');
    check($weatherTool->dangerous() === false, 'MCPツール名が安全な場合dangerousでないこと');

    $roTool = new McpProxyTool('mcp_1_get_weather', 'get_weather', 'get_weather', 'desc', ['type' => 'object'], 'http://127.0.0.1:9/mcp', null, null, ['readOnlyHint' => true]);
    check($roTool->dangerous() === false, 'readOnlyHintアノテーションで強制確認にならないこと');
    $desTool = new McpProxyTool('mcp_1_get_weather', 'get_weather', 'get_weather', 'desc', ['type' => 'object'], 'http://127.0.0.1:9/mcp', null, null, ['destructiveHint' => true]);
    check($desTool->dangerous() === true, 'destructiveHintアノテーションで強制確認になること');

    $v = $permManager->decide($adminUser, $weatherTool, 'conv', '1');
    check($v['decision'] === 'ask', 'MCPツールはデフォルトで毎回確認になること');

    $permManager->setMode($adminUser, 'mcp_1_get_weather', 'always');
    $v = $permManager->decide($adminUser, $weatherTool, 'conv', '1');
    check($v['decision'] === 'auto' && $v['reason'] === 'always', '常時許可で自動実行になること');

    $permManager->setMode($adminUser, 'mcp_1_delete_schedule', 'always');
    $v = $permManager->decide($adminUser, $deleteTool, 'conv', '1');
    check($v['decision'] === 'ask' && $v['reason'] === 'forced_approval', '危険ツールは常時許可でも強制確認になること');

    $permManager->setMode($adminUser, 'mcp_1_get_weather', 'session');
    $v = $permManager->decide($adminUser, $weatherTool, 'conv', '100');
    check($v['decision'] === 'ask', 'セッションモード初回は確認が必要なこと');

    $permManager->recordApprovalGrant($adminUser, $weatherTool, 'conv', '100');
    $v = $permManager->decide($adminUser, $weatherTool, 'conv', '100');
    check($v['decision'] === 'auto' && $v['reason'] === 'session', 'セッション許可が同一会話で有効なこと');

    $v = $permManager->decide($adminUser, $weatherTool, 'conv', '200');
    check($v['decision'] === 'ask', 'セッション許可が別会話に引き継がれないこと');

    $permManager->setMode($adminUser, 'mcp_1_delete_schedule', 'session');
    $permManager->recordApprovalGrant($adminUser, $deleteTool, 'conv', '100');
    $v = $permManager->decide($adminUser, $deleteTool, 'conv', '100');
    check($v['decision'] === 'ask' && $v['reason'] === 'forced_approval', '危険ツールは承認後も毎回確認なこと');

    $permManager->setMode($adminUser, 'mcp_1_get_weather', 'always');
    $v = $permManager->decide($adminUser, $weatherTool, 'conv', '1');
    check($v['decision'] === 'auto', '変更前は常時許可が有効なこと');
    $toolRepo->updateMcp([
        'key' => 'mcp_1_get_weather',
        'name' => 'get_weather',
        'description' => '天気取得',
        'schema' => '{"type":"object","properties":{"city":{"type":"string"}},"required":["city"]}',
        'ref' => '1:get_weather',
    ]);
    $v = $permManager->decide($adminUser, $weatherTool, 'conv', '1');
    check($v['decision'] === 'ask', '定義変更後は権限が失効して毎回確認に戻ること');

    $permManager->setMode($adminUser, 'mcp_1_get_weather', 'ask');
    check($permRepo->findMode($adminUser, 'mcp_1_get_weather') === null, '既定値への変更で権限行が削除されること');

    $hist = $permRepo->history($adminUser);
    check(count($hist) >= 3, '権限変更履歴が記録されること');

    $invalidRejected = false;
    try {
        $permManager->setMode($adminUser, 'mcp_1_get_weather', 'yolo');
    } catch (InvalidArgumentException $e) {
        $invalidRejected = true;
    }
    check($invalidRejected, '不正な権限モードが拒否されること');

    $permManager->setMode($adminUser, 'mcp_1_get_weather', 'always');
    $permManager->revokeForTools(['mcp_1_get_weather']);
    $v = $permManager->decide($adminUser, $weatherTool, 'conv', '1');
    check($v['decision'] === 'ask', 'revoke後は毎回確認に戻ること');
}


// ---- Web検索（SearchService / PageFetcher） ----
{
    // モックプロバイダー
    $mockProvider = new class implements \App\Search\SearchProviderInterface {
        public array $results = [];
        public bool $fail = false;
        public function id(): string { return 'mock'; }
        public function label(): string { return 'モック'; }
        public function available(): bool { return true; }
        public function unavailableReason(): string { return ''; }
        public function search(string $query, int $maxResults = 5): array
        {
            if ($this->fail) {
                throw new RuntimeException('mock failure');
            }
            return $this->results;
        }
    };
    $unavailableProvider = new class implements \App\Search\SearchProviderInterface {
        public function id(): string { return 'brave'; }
        public function label(): string { return 'Brave'; }
        public function available(): bool { return false; }
        public function unavailableReason(): string { return 'APIキー未設定'; }
        public function search(string $query, int $maxResults = 5): array { throw new RuntimeException('not available'); }
    };

    $service = new SearchService(['mock' => $mockProvider, 'brave' => $unavailableProvider], 'mock');

    // 関連性評価: 無関係な結果を除外
    $mockProvider->results = [
        ['title' => '岡山県矢掛町の天気予報 - tenki.jp', 'url' => 'https://tenki.jp/weather/okayama', 'snippet' => '矢掛町の天気予報。明日の気温と降水確率'],
        ['title' => '音楽配信サイト', 'url' => 'https://music.example.com/', 'snippet' => '最新の楽曲を配信中'],
        ['title' => 'ECサイトでお買い物', 'url' => 'https://shop.example.com/', 'snippet' => 'セール開催中'],
    ];
    $assessed = $service->assessRelevance('岡山県矢掛町の明日の天気', $mockProvider->results);
    check(count($assessed['kept']) === 1, '無関係な検索結果が除外されること');
    check($assessed['kept'][0]['url'] === 'https://tenki.jp/weather/okayama', '関連性の高い結果が残ること');
    check($assessed['dropped'] === 2, '除外件数が記録されること');

    // 関連性の低い結果しかない場合
    $mockProvider->results = [
        ['title' => '全く関係ないページ', 'url' => 'https://x.example.com/', 'snippet' => 'xyz'],
    ];
    $assessed = $service->assessRelevance('岡山県矢掛町の明日の天気', $mockProvider->results);
    check($assessed['kept'] === [], '関連性の低い結果しかない場合は全て除外されること');

    // URL指定タスクでは完全一致した結果を保持する
    $mockProvider->results = [
        ['title' => 'Our Approach', 'url' => 'https://third-intelligence.com/ja/our-approach', 'snippet' => ''],
    ];
    $assessed = $service->assessRelevance('https://third-intelligence.com/ja/our-approach を要約して', $mockProvider->results);
    check(count($assessed['kept']) === 1 && $assessed['kept'][0]['relevance_score'] === 1.0, '指定URLと一致する検索結果が保持されること');

    // 検索実行 + フォールバック: 既定失敗時に他プロバイダーへ（braveは利用不可なのでエラー記録）
    $mockProvider->fail = true;
    $thrown = false;
    try {
        $service->search('test query');
    } catch (RuntimeException $e) {
        $thrown = str_contains($e->getMessage(), 'すべての検索プロバイダーで失敗');
    }
    check($thrown, '全プロバイダー失敗時に例外になること');
    $mockProvider->fail = false;

    // 地域検証: 一致しない場合に警告
    $pages = [
        ['url' => 'https://a.example.com/', 'title' => 't', 'text' => '東京都心の明日の天気は晴れです。気温は15℃になります。'],
    ];
    $verification = $service->verify('岡山県矢掛町の明日の天気', $pages);
    check($verification['regions'] !== null && $verification['regions']['matched'] === [], '地域不一致が検出できること');
    check($verification['warnings'] !== [], '地域不一致の警告が出ること');

    // 地域一致の場合は警告なし（地域について）
    $pages2 = [
        ['url' => 'https://a.example.com/', 'title' => 't', 'text' => '矢掛町の天気予報。明日12月19日は晴れ、気温12℃です。'],
    ];
    $verification2 = $service->verify('岡山県矢掛町の明日の天気', $pages2);
    check(in_array('矢掛町', $verification2['regions']['matched'], true) || in_array('岡山', $verification2['regions']['matched'], true), '地域一致が検出できること');

    // 日付検証: 明日の日付が含まれない場合に警告
    $verification3 = $service->verify('明日の天気', [['url' => 'https://b.example.com/', 'title' => 't', 'text' => '全国の天気概況です。']]);
    check($verification3['dates'] !== null && $verification3['dates']['found'] === false, '日付不一致が検出できること');
    $tomorrow = date('n月j日', strtotime('+1 day'));
    $verification4 = $service->verify('明日の天気', [['url' => 'https://b.example.com/', 'title' => 't', 'text' => '明日' . $tomorrow . 'の天気は晴れです。']]);
    check($verification4['dates']['found'] === true, '日付一致が検出できること');

    // 矛盾検出: 気温が大きく異なる2ソース
    $conflictPages = [
        ['url' => 'https://a.example.com/', 'title' => 'a', 'text' => '気温は12℃です。', 'error' => null],
        ['url' => 'https://b.example.com/', 'title' => 'b', 'text' => '気温は25℃です。', 'error' => null],
    ];
    $verification5 = $service->verify('天気', $conflictPages);
    check($verification5['contradictions'] !== [], '情報源間の数値矛盾が検出できること');

    // 矛盾なし: 近い数値
    $okPages = [
        ['url' => 'https://a.example.com/', 'title' => 'a', 'text' => '気温は12℃です。', 'error' => null],
        ['url' => 'https://b.example.com/', 'title' => 'b', 'text' => '気温は13℃です。', 'error' => null],
    ];
    $verification6 = $service->verify('天気', $okPages);
    check($verification6['contradictions'] === [], '近い数値では矛盾警告が出ないこと');

    // WebSearchToolの統合: 関連性なしの場合の応答
    $emptyService = new SearchService(['mock' => $mockProvider], 'mock');
    $mockProvider->results = [['title' => 'xyz', 'url' => 'https://x.example.com/', 'snippet' => 'zzz']];
    $tool = new WebSearchTool($emptyService);
    $out = $tool->execute(['query' => '岡山県矢掛町の明日の天気'], 1);
    check($out['has_useful_results'] === false, '関連性の低い結果のみの場合に失敗扱いになること');
    check(str_contains($out['note'], '有効な検索結果'), '無効判定の説明が含まれること');
}

// ---- SSRF対策（PageFetcher） ----
{
    $fetcher = new PageFetcher();

    // 拒否すべきURL群
    $blocked = [
        'http://localhost/admin',
        'http://127.0.0.1/phpmyadmin',
        'http://127.0.0.1:8080/internal',
        'http://169.254.169.254/latest/meta-data',
        'http://[::1]/',
        'http://192.168.1.1/router',
        'http://10.0.0.1/internal',
        'http://172.16.0.1/internal',
        'http://0.0.0.0/',
        'ftp://example.com/file',
        'file:///etc/passwd',
        'gopher://example.com/',
        'http://metadata.google.internal/',
        'http://foo.internal/x',
        'http://printer.local/x',
    ];
    foreach ($blocked as $badUrl) {
        $rejected = false;
        try {
            $fetcher->validateUrl($badUrl);
        } catch (RuntimeException $e) {
            $rejected = true;
        }
        check($rejected, 'SSRF拒否: ' . $badUrl);
    }

    // 認証情報つきURLは拒否
    $rejected = false;
    try {
        $fetcher->validateUrl('http://user:pass@example.com/');
    } catch (RuntimeException $e) {
        $rejected = true;
    }
    check($rejected, '認証情報つきURLが拒否されること');

    // 正常なURLは検証を通る（example.comは公開DNS解決可能）
    try {
        [$host, $port, $ip] = $fetcher->validateUrl('https://example.com/path');
        check($host === 'example.com' && $port === 443, '正常なHTTPS URLが検証を通ること');
    } catch (RuntimeException $e) {
        check(false, '正常なURLが拒否されないこと: ' . $e->getMessage());
    }

    // テキスト抽出: script等が除去される
    $extracted = $fetcher->extractText('<html><head><title>テストページ</title><style>body{color:red}</style></head><body><nav>ナビ</nav><script>alert(1)</script><main>本文テスト内容</main><footer>フッタ</footer></body></html>');
    check($extracted['title'] === 'テストページ', 'タイトルが抽出されること');
    check(str_contains($extracted['text'], '本文テスト内容'), '本文が抽出されること');
    check(!str_contains($extracted['text'], 'alert'), 'scriptが除去されること');
    check(!str_contains($extracted['text'], 'ナビ'), 'nav要素が除去されること');
    check(!str_contains($extracted['text'], 'フッタ'), 'footer要素が除去されること');

    // JavaScript描画でbodyが空でもmeta descriptionを fallback として使う
    $extracted = $fetcher->extractText('<html><head><title>空ページ</title><meta name="description" content="概要本文"></head><body><div id="__nuxt"></div><script>window.app={};</script></body></html>');
    check($extracted['text'] === '概要本文', '本文が空ならmeta descriptionを使うこと');
    check($extracted['text_source'] === 'meta_description', 'meta description由来が分かること');
    $longExtracted = $fetcher->extractText('<html><body>' . str_repeat('あ', 8100) . '</body></html>');
    check($longExtracted['truncated'] === true && mb_strlen($longExtracted['text']) === 8000, '長文抽出でtruncatedが返ること');

    // Studio.Design: snapshot_pathと現在ページuuidからpage-view JSONのURLを組み立てる
    $studioHtml = <<<'HTML'
<html><body><script>window.__pinia={project:{snapshot_path:"https:\u002F\u002Fstorage.googleapis.com\u002Fstudio-publish\u002Fproject\u002Fsnapshot\u002F"},pages:[{id:"ja\u002Four-approach",type:"page",uuid:"1553b3d0-b4d8-48e3-9bc4-ae302882a394"}]};</script></body></html>
HTML;
    $snapshotMethod = new ReflectionMethod(PageFetcher::class, 'studioSnapshotUrl');
    $snapshotMethod->setAccessible(true);
    $snapshotUrl = $snapshotMethod->invoke($fetcher, $studioHtml, 'https://example.com/ja/our-approach');
    check($snapshotUrl === 'https://storage.googleapis.com/studio-publish/project/snapshot/page-views/1553b3d0-b4d8-48e3-9bc4-ae302882a394.json', 'Studio snapshot JSONのURLを組み立てられること');
    $evilStudioHtml = str_replace('storage.googleapis.com', 'evil.example.com', $studioHtml);
    check($snapshotMethod->invoke($fetcher, $evilStudioHtml, 'https://example.com/ja/our-approach') === null, 'Studio snapshotの外部URL制限が効くこと');

    $collectMethod = new ReflectionMethod(PageFetcher::class, 'collectStudioText');
    $collectMethod->setAccessible(true);
    $studioTexts = [];
    $collectMethod->invokeArgs($fetcher, [[
        'children' => [
            ['content' => ['type' => 'text', 'data' => '  タイトル  '], 'children' => []],
            ['children' => [['content' => ['type' => 'text', 'data' => '<p>本文&amp;概要</p>'], 'children' => []]]],
            ['content' => ['type' => 'img', 'data' => '画像URL'], 'children' => []],
            ['style' => ['display' => 'none'], 'content' => ['type' => 'text', 'data' => '非表示テキスト'], 'children' => []],
        ],
    ], &$studioTexts]);
    check($studioTexts === ['タイトル', '本文&概要'], 'Studio JSONからテキストだけを抽出できること');

    // Braveプロバイダー: キーなしでは利用不可
    $brave = new \App\Search\BraveSearchProvider('');
    check(!$brave->available(), 'Braveはキーなしで利用不可になること');
    check($brave->unavailableReason() !== '', '利用不可の理由が明示されること');
}


// ---- OpenRouter耐性（エラー分類・リトライ・フォールバック） ----
{
    // エラー分類
    $e = OpenRouterException::classify(429, json_encode(['error' => ['message' => 'google/gemma:free is temporarily rate-limited upstream. Please retry shortly.', 'metadata' => ['provider_name' => 'Google']]]));
    check($e->kind === OpenRouterException::KIND_RATE_LIMIT_UPSTREAM, 'Provider側429を識別できること');
    check($e->providerName === 'Google', 'provider名が記録されること');
    check($e->retryable() && $e->fallbackEligible(), '上流429がリトライ・フォールバック対象であること');

    $e = OpenRouterException::classify(429, json_encode(['error' => ['message' => 'Rate limit exceeded: free-models-per-day']]));
    check($e->kind === OpenRouterException::KIND_RATE_LIMIT_OPENROUTER, 'OpenRouter側429を識別できること');

    $e = OpenRouterException::classify(429, '{}', ['Retry-After' => '30', 'X-RateLimit-Limit' => '50', 'X-RateLimit-Remaining' => '0']);
    check($e->retryAfterSeconds === 30, 'Retry-Afterヘッダが解釈できること');
    check(isset($e->rateLimitHeaders['X-RateLimit-Limit']), 'レート制限ヘッダが保存されること');

    $e = OpenRouterException::classify(401, json_encode(['error' => ['message' => 'Invalid API key']]));
    check($e->kind === OpenRouterException::KIND_AUTH && !$e->retryable() && !$e->fallbackEligible(), '認証エラーはリトライ・フォールバック対象外であること');

    $e = OpenRouterException::classify(402, json_encode(['error' => ['message' => 'Insufficient credits']]));
    check($e->kind === OpenRouterException::KIND_INSUFFICIENT_BALANCE, '残高不足を識別できること');

    $e = OpenRouterException::classify(400, json_encode(['error' => ['message' => 'Invalid parameter']]));
    check($e->kind === OpenRouterException::KIND_BAD_REQUEST && !$e->retryable(), 'リクエスト不正はリトライ対象外であること');

    $e = OpenRouterException::classify(503, 'upstream provider overloaded');
    check($e->kind === OpenRouterException::KIND_PROVIDER_UNAVAILABLE && $e->retryable(), 'Provider混雑を識別できること');

    // モック transport によるリトライ検証
    $successBody = json_encode(['choices' => [['message' => ['content' => 'OK']]], 'model' => 'm1', 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3]]);

    // 2回失敗→3回目成功
    $calls = 0;
    $sleeps = [];
    $service = new OpenRouterService([
        'api_key' => 'test',
        'sleep_hook' => function (float $w) use (&$sleeps) { $sleeps[] = $w; },
        'transport' => function () use (&$calls, $successBody) {
            $calls++;
            if ($calls < 3) {
                return ['status' => 429, 'body' => json_encode(['error' => ['message' => 'rate-limited upstream']])];
            }
            return ['status' => 200, 'body' => $successBody];
        },
    ]);
    // クールダウン汚染を避けるため専用モデル名を使う
    $r = $service->complete([['role' => 'user', 'content' => 'hi']], 'test-model-retry-' . uniqid());
    check($r['content'] === 'OK', 'リトライ後に成功すること');
    check($calls === 3, '3回目で成功したこと（実calls=' . $calls . '）');
    check((int)$r['retries'] === 2, 'リトライ回数が記録されること');
    check(count($sleeps) === 2 && $sleeps[1] > $sleeps[0], '指数バックオフで待機時間が増えること');

    // Retry-Afterの利用
    $sleeps = [];
    $calls = 0;
    $service = new OpenRouterService([
        'api_key' => 'test',
        'sleep_hook' => function (float $w) use (&$sleeps) { $sleeps[] = $w; },
        'transport' => function () use (&$calls, $successBody) {
            $calls++;
            if ($calls === 1) {
                return ['status' => 429, 'body' => '{}', 'headers' => ['Retry-After' => '7']];
            }
            return ['status' => 200, 'body' => $successBody];
        },
    ]);
    $service->complete([['role' => 'user', 'content' => 'hi']], 'test-model-ra-' . uniqid());
    check(count($sleeps) === 1 && abs($sleeps[0] - 7.0) < 0.5, 'Retry-Afterが優先されること（actual=' . ($sleeps[0] ?? -1) . '）');

    // 最大リトライ回数を超えない
    $calls = 0;
    $service = new OpenRouterService([
        'api_key' => 'test',
        'sleep_hook' => function () {},
        'transport' => function () use (&$calls) {
            $calls++;
            return ['status' => 429, 'body' => '{}'];
        },
    ]);
    $model429 = 'test-model-cap-' . uniqid();
    $thrown = null;
    try {
        $service->complete([['role' => 'user', 'content' => 'hi']], $model429);
    } catch (OpenRouterException $ex) {
        $thrown = $ex;
    }
    check($thrown !== null, '常時429は最終的に失敗すること');
    check($calls === 3, '最大試行回数（3）を超えないこと（actual=' . $calls . '）');

    // クールダウン: 上限到達後は即失敗しAPIを呼ばない（cache_dir使用時）
    $tmpCache = sys_get_temp_dir() . '/nn-cd-' . uniqid();
    mkdir($tmpCache);
    $calls = 0;
    $service = new OpenRouterService([
        'api_key' => 'test',
        'cache_dir' => $tmpCache,
        'sleep_hook' => function () {},
        'transport' => function () use (&$calls) {
            $calls++;
            return ['status' => 429, 'body' => '{}'];
        },
    ]);
    $cdModel = 'test-model-cd-' . uniqid();
    try { $service->complete([['role' => 'user', 'content' => 'hi']], $cdModel); } catch (OpenRouterException) {}
    $callsAfterFirst = $calls;
    try { $service->complete([['role' => 'user', 'content' => 'hi']], $cdModel); } catch (OpenRouterException) {}
    check($calls === $callsAfterFirst, 'クールダウン中はAPIを呼ばないこと');
    array_map('unlink', glob($tmpCache . '/*') ?: []);
    rmdir($tmpCache);

    // 400エラーはリトライしない
    $calls = 0;
    $service = new OpenRouterService([
        'api_key' => 'test',
        'sleep_hook' => function () {},
        'transport' => function () use (&$calls) {
            $calls++;
            return ['status' => 400, 'body' => json_encode(['error' => ['message' => 'bad request']])];
        },
    ]);
    try { $service->complete([['role' => 'user', 'content' => 'hi']], 'test-model-400-' . uniqid()); } catch (OpenRouterException) {}
    check($calls === 1, '400エラーはリトライしないこと');

    // フォールバック: メイン失敗→フォールバック成功
    $calls = [];
    $service = new OpenRouterService([
        'api_key' => 'test',
        'sleep_hook' => function () {},
        'transport' => function (array $payload) use (&$calls, $successBody) {
            $calls[] = $payload['model'];
            if ($payload['model'] === 'main-model') {
                return ['status' => 429, 'body' => json_encode(['error' => ['message' => 'rate-limited upstream']])];
            }
            return ['status' => 200, 'body' => $successBody];
        },
    ]);
    $r = $service->complete([['role' => 'user', 'content' => 'hi']], 'main-model', ['_fallback_models' => ['fallback-model'], '_max_switches' => 1]);
    check(!empty($r['fallback_used']), 'フォールバックへ切り替わること');
    check(in_array('fallback-model', $calls, true), 'フォールバックモデルが呼ばれること');

    // フォールバックなし設定なら切り替わらない
    $calls = [];
    try {
        $service->complete([['role' => 'user', 'content' => 'hi']], 'main-model');
    } catch (OpenRouterException) {}
    check(!in_array('fallback-model', $calls, true), 'フォールバック未指定なら切り替わらないこと');

    // 認証エラーはフォールバックしない
    $calls = [];
    $service = new OpenRouterService([
        'api_key' => 'test',
        'sleep_hook' => function () {},
        'transport' => function (array $payload) use (&$calls) {
            $calls[] = $payload['model'];
            return ['status' => 401, 'body' => json_encode(['error' => ['message' => 'invalid key']])];
        },
    ]);
    try {
        $service->complete([['role' => 'user', 'content' => 'hi']], 'main-model', ['_fallback_models' => ['fb1', 'fb2'], '_max_switches' => 2]);
    } catch (OpenRouterException) {}
    check(count(array_unique($calls)) === 1, '認証エラーではフォールバックしないこと');

    // 無限切替防止: 全モデル失敗でも有限で終わる
    $calls = [];
    $service = new OpenRouterService([
        'api_key' => 'test',
        'sleep_hook' => function () {},
        'transport' => function (array $payload) use (&$calls) {
            $calls[] = $payload['model'];
            return ['status' => 503, 'body' => 'overloaded'];
        },
    ]);
    try {
        $service->complete([['role' => 'user', 'content' => 'hi']], 'm0', ['_fallback_models' => ['m1', 'm2'], '_max_switches' => 2]);
    } catch (OpenRouterException) {}
    $uniqueModels = array_unique($calls);
    check(count($uniqueModels) <= 3, 'モデル切り替えが有限であること（' . count($uniqueModels) . 'モデル）');
    check(count($calls) <= 9, '総試行が有限であること（' . count($calls) . '回）');

    // 制御キーがAPIへ送られないこと
    $seenPayload = null;
    $service = new OpenRouterService([
        'api_key' => 'test',
        'transport' => function (array $payload) use (&$seenPayload, $successBody) {
            $seenPayload = $payload;
            return ['status' => 200, 'body' => $successBody];
        },
    ]);
    $service->complete([['role' => 'user', 'content' => 'hi']], 'm-test', ['_fallback_models' => ['x'], 'temperature' => 0.5]);
    check(!isset($seenPayload['_fallback_models']) && isset($seenPayload['temperature']), '制御キーがAPIへ送られないこと');

    // AgentService側: fallbackChainのツール対応フィルタ（catalogが無い環境ではnull許容で残る）
    $usageRows = [];
}


// ---- 追加検証: AI権限変更不可・本文取得失敗・usage記録 ----
{
    // AIが権限を変更できないこと: ツール一覧に権限変更系のツールが存在しない
    $toolRepo2 = new ToolRepository($pdo);
    $tools = new ToolService($toolRepo2, [new DatetimeTool(), new MemorySearchTool(new MemoryRepository($pdo))]);
    foreach ($tools->openAiTools() as $def) {
        $name = (string)($def['function']['name'] ?? '');
        check(!str_contains($name, 'permission') && !str_contains($name, 'mode'), '権限変更系ツールが存在しないこと: ' . $name);
    }
    // PermissionManager::setModeはユーザー認証なしの経路から呼ばれない（設計上コントローラのみ）。
    // 少なくともAIへの公開インターフェース(openAiTools)に変換されないことを確認
    check(!method_exists(ToolService::class, 'setMode'), 'ToolServiceに権限変更メソッドがないこと');

    // 本文取得失敗時: エラーが記録され例外で全体が止まらない
    $failFetcher = new class extends PageFetcher {
        public function fetch(string $url): array
        {
            if (str_contains($url, 'fail.example.com')) {
                throw new RuntimeException('HTTP 500');
            }
            return ['url' => $url, 'final_url' => $url, 'title' => 't', 'text' => '本文テスト', 'fetched_at' => date('Y-m-d H:i:s')];
        }
    };
    $svc = new SearchService([], 'html', $failFetcher);
    $pages = $svc->fetchPages([
        ['url' => 'https://fail.example.com/a', 'title' => 'x', 'snippet' => ''],
        ['url' => 'https://ok.example.com/b', 'title' => 'y', 'snippet' => ''],
    ], 2);
    check(count($pages) === 2, '一部失敗でも全件処理されること');
    check($pages[0]['error'] === 'HTTP 500', '失敗理由が記録されること');
    check($pages[1]['error'] === null && $pages[1]['text'] !== '', '成功分は本文があること');

    // usage記録: meta/retry_countが保存される
    $usageRepo = new ApiUsageRepository($pdo);
    $usageRepo->create([
        'user_id' => 1,
        'purpose' => 'chat',
        'requested_model_id' => 'm1',
        'actual_model_id' => 'm2',
        'prompt_tokens' => 10,
        'completion_tokens' => 5,
        'total_tokens' => 15,
        'estimated_cost' => 0.0001,
        'status' => 'success',
        'retry_count' => 2,
        'meta' => ['fallback_used' => true, 'requested_model' => 'm1'],
    ]);
    $row = $pdo->query('SELECT * FROM api_usage ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    check((int)$row['retry_count'] === 2, 'retry_countが保存されること');
    $meta = json_decode((string)$row['meta_json'], true);
    check(is_array($meta) && ($meta['fallback_used'] ?? false) === true, 'meta_jsonが保存されること');
    check($row['requested_model_id'] === 'm1' && $row['actual_model_id'] === 'm2', '要求/実モデルが個別に記録されること');
}


// ---- LLMイベント通知（リトライ・モデル切替のUI表示用） ----
{
    $events = [];
    $calls = 0;
    $successBody2 = json_encode(['choices' => [['message' => ['content' => 'OK']]], 'model' => 'm1', 'usage' => []]);
    $svc2 = new OpenRouterService([
        'api_key' => 'test',
        'sleep_hook' => function () {},
        'transport' => function (array $payload) use (&$calls, $successBody2) {
            $calls++;
            if (($payload['model'] ?? '') === 'm1') {
                return ['status' => 429, 'body' => '{}'];
            }
            return ['status' => 200, 'body' => $successBody2];
        },
    ]);
    $r = $svc2->complete([['role' => 'user', 'content' => 'hi']], 'm1', [
        '_fallback_models' => ['m2'],
        '_on_event' => function (array $event) use (&$events) { $events[] = $event; },
    ]);
    $types = array_column($events, 'type');
    check(in_array('retry', $types, true), 'リトライイベントが通知されること');
    check(in_array('model_switch', $types, true), 'モデル切替イベントが通知されること');
    $switch = null;
    foreach ($events as $ev) {
        if ($ev['type'] === 'model_switch') {
            $switch = $ev;
        }
    }
    check($switch !== null && $switch['from'] === 'm1' && $switch['to'] === 'm2', '切替元・切替先が通知されること');
}


// ---- UpdateService: コミットハッシュ・zip展開・コピー ----
{
    $updateRoot = sys_get_temp_dir() . '/netnavi-update-test-' . getmypid();
    @mkdir($updateRoot . '/storage/cache', 0755, true);
    $updateApp = new App\Core\App($updateRoot, ['database.path' => ':memory:', 'UPDATE_REPO' => 'towakey/netnavi']);
    $updater = new App\Services\UpdateService($updateApp, 'towakey/netnavi', 'main');

    // currentCommit: 未作成→null、不正→null、正常→ハッシュ
    check($updater->currentCommit() === null, 'コミット未記録ならnull');
    file_put_contents($updateRoot . '/storage/deployed-commit.txt', "not-a-hash!!\n");
    check($updater->currentCommit() === null, '不正なハッシュはnull');
    file_put_contents($updateRoot . '/storage/deployed-commit.txt', "91b76a5deadbeef\n");
    check($updater->currentCommit() === '91b76a5deadbeef', '正常なハッシュが読めること');

    if (extension_loaded('zip')) {
        $ref = new ReflectionClass(App\Services\UpdateService::class);
        $extract = $ref->getMethod('extractZip');
        $copyTree = $ref->getMethod('copyTree');

        // extractZip: 正常zipの展開
        $zipPath = $updateRoot . '/test.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('repo-sha/app/test.php', "<?php echo 1;");
        $zip->addFromString('repo-sha/public/index.php', "<?php echo 2;");
        $zip->close();
        $destDir = $updateRoot . '/extract';
        @mkdir($destDir, 0755, true);
        $extract->invoke($updater, $zipPath, $destDir);
        check(is_file($destDir . '/repo-sha/app/test.php'), 'zipが正常に展開されること');

        // extractZip: パストラバーサルを拒否
        $evilZip = $updateRoot . '/evil.zip';
        $zip2 = new ZipArchive();
        $zip2->open($evilZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip2->addFromString('../evil.php', "<?php echo 3;");
        $zip2->close();
        $rejected = false;
        try {
            $extract->invoke($updater, $evilZip, $destDir);
        } catch (RuntimeException $e) {
            $rejected = str_contains($e->getMessage(), '不正なパス');
        }
        check($rejected, 'パストラバーサルを含むzipを拒否すること');
        check(!is_file($updateRoot . '/evil.php'), 'トラバーサルファイルが書き出されないこと');

        // copyTree: 上書きのみ・削除なし・トップレベル除外
        $srcRoot = $updateRoot . '/src';
        $dstRoot = $updateRoot . '/dst';
        @mkdir($srcRoot . '/app/Services', 0755, true);
        @mkdir($srcRoot . '/public/assets', 0755, true);
        @mkdir($dstRoot . '/app', 0755, true);
        file_put_contents($srcRoot . '/app/Services/New.php', 'new');
        file_put_contents($srcRoot . '/public/index.php', 'pub');
        file_put_contents($dstRoot . '/storage-file.txt', 'keep me');
        $copied = $copyTree->invoke($updater, $srcRoot, $dstRoot, ['public'], '');
        check(is_file($dstRoot . '/app/Services/New.php'), 'copyTreeでファイルがコピーされること');
        check(is_file($dstRoot . '/storage-file.txt'), 'copyTreeが既存ファイルを削除しないこと');
        check(!is_file($dstRoot . '/public/index.php'), 'トップレベル除外が効くこと');
    } else {
        echo "skip: zip拡張なしのためzip系テストをスキップ\n";
    }

    // 後始末
    $clean = function (string $dir) use (&$clean): void {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $clean($path) : @unlink($path);
        }
        @rmdir($dir);
    };
    $clean($updateRoot);
}

// ---- WeatherTool: 地名解決・予報整形・キャッシュ ----
{
    $geoJson = json_encode([['lat' => '34.6275', 'lon' => '133.5870', 'display_name' => '矢掛町, 小田郡, 岡山県, 日本']]);
    $forecastJson = json_encode([
        'timezone' => 'Asia/Tokyo',
        'current_weather' => ['temperature' => 6.2, 'weathercode' => 3, 'windspeed' => 7.9, 'time' => '2026-12-21T00:00'],
        'daily' => [
            'time' => ['2026-12-21', '2026-12-22'],
            'weathercode' => [3, 0],
            'temperature_2m_max' => [10.9, 12.6],
            'temperature_2m_min' => [4.8, 3.4],
            'precipitation_probability_max' => [8, 0],
        ],
    ]);

    $makeHttp = function (?string $geo, ?string $fc) use (&$calls) {
        return function (string $url) use ($geo, $fc, &$calls) {
            $calls[] = $url;
            if (str_contains($url, 'nominatim')) {
                return ['status' => 200, 'body' => $geo ?? '[]'];
            }
            return ['status' => 200, 'body' => $fc ?? '{}'];
        };
    };

    $cacheFile = sys_get_temp_dir() . '/netnavi-geocode-test-' . getmypid() . '.json';
    @unlink($cacheFile);

    // 正常系: 地名解決+予報の整形
    $calls = [];
    $tool = new App\Tools\WeatherTool($makeHttp($geoJson, $forecastJson), $cacheFile);
    $out = $tool->execute(['location' => '矢掛町'], 1);
    check($out['found'] === true, '天気: 地点が解決されること');
    check($out['resolved_location'] === '矢掛町, 小田郡, 岡山県, 日本', '天気: 解決地名が入ること');
    check($out['current']['weather'] === '曇り', '天気: 現在の天気が日本語ラベルであること');
    check($out['current']['temperature'] === 6.2, '天気: 現在の気温が入ること');
    check(count($out['daily']) === 2, '天気: 日別予報が入ること');
    check($out['daily'][0]['weather'] === '曇り' && $out['daily'][1]['weather'] === '快晴', '天気: weathercodeが日本語化されること');
    check($out['daily'][0]['precipitation_probability'] === 8, '天気: 降水確率が入ること');
    check(count($calls) === 2, '天気: 地名解決と予報の2回だけ外部アクセスすること');
    check(str_contains($calls[0], urlencode('矢掛町')), '天気: 地名がURLエンコードされること');

    // キャッシュ: 2回目は地名解決を呼ばない
    $calls = [];
    $out2 = $tool->execute(['location' => '矢掛町'], 1);
    check(count($calls) === 1, '天気: キャッシュ利用で地名解決を再呼出しないこと');
    check($out2['found'] === true, '天気: キャッシュでも解決できること');

    // 地点未解決: found=falseで例外にしない（LLMが別表記で再試行できるよう）
    $tool404 = new App\Tools\WeatherTool($makeHttp(null, $forecastJson), sys_get_temp_dir() . '/netnavi-geocode-test2-' . getmypid() . '.json');
    $out3 = $tool404->execute(['location' => 'xyzzy'], 1);
    check($out3['found'] === false, '天気: 未解決でfound=falseになること');
    check(str_contains($out3['message'], '見つかりません'), '天気: 未解決メッセージがあること');

    // 外部API障害: 例外（ToolServiceが失敗として扱う）
    $toolDown = new App\Tools\WeatherTool(fn (string $url) => ['status' => 503, 'body' => ''], sys_get_temp_dir() . '/netnavi-geocode-test3-' . getmypid() . '.json');
    $threw = false;
    try {
        $toolDown->execute(['location' => '東京'], 1);
    } catch (RuntimeException $e) {
        $threw = true;
    }
    check($threw, '天気: API障害時は例外になること');

    // 入力バリデーション
    $threw = false;
    try {
        $tool->execute([], 1);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check($threw, '天気: location必須であること');
    check($tool->permissionLevel() === 'safe' && $tool->dangerous() === false, '天気: 自動実行可能でdangerousでないこと');

    @unlink($cacheFile);
}

// ---- 新ツール群: calculator / wikipedia / file tools ----
{
    // calculator
    $calc = new App\Tools\CalculatorTool();
    check(abs($calc->execute(['expression' => '(100+250)*1.1'], 1)['result'] - 385.0) < 0.000001, '計算: 括弧と小数');
    check($calc->execute(['expression' => '2^3^2'], 1)['result'] == 512.0, '計算: 累乗は右結合');
    check($calc->execute(['expression' => '10%3'], 1)['result'] == 1.0, '計算: 剰余');
    check(abs($calc->execute(['expression' => 'sqrt(2)'], 1)['result'] - 1.41421356) < 0.0001, '計算: sqrt');
    check($calc->execute(['expression' => '-3+5'], 1)['result'] == 2.0, '計算: 単項マイナス');
    check($calc->execute(['expression' => 'floor(3.9)'], 1)['result'] == 4.0 - 1.0, '計算: floor');
    $divZero = false;
    try { $calc->execute(['expression' => '1/0'], 1); } catch (InvalidArgumentException $e) { $divZero = true; }
    check($divZero, '計算: 0除算はエラー');
    $evil = false;
    try { $calc->execute(['expression' => 'system("ls")'], 1); } catch (Throwable $e) { $evil = true; }
    check($evil, '計算: 関数インジェクションは拒否');
    check($calc->permissionLevel() === 'safe', '計算: safe権限');

    // wikipedia（モック）
    $searchJson = json_encode(['query' => ['search' => [
        ['title' => 'PHP'],
        ['title' => 'PHP (曖昧さ回避)'],
    ]]]);
    $extractJson = json_encode(['query' => ['pages' => ['123' => ['title' => 'PHP', 'extract' => 'PHPは汎用スクリプト言語である。']]]]);
    $wiki = new App\Tools\WikipediaTool(function (string $url) use ($searchJson, $extractJson) {
        if (str_contains($url, 'list=search')) {
            return ['status' => 200, 'body' => $searchJson];
        }
        return ['status' => 200, 'body' => $extractJson];
    });
    $wout = $wiki->execute(['query' => 'PHP'], 1);
    check($wout['found'] === true && $wout['title'] === 'PHP', 'wikipedia: 記事が取得できること');
    check(str_contains($wout['extract'], 'スクリプト言語'), 'wikipedia: 本文が入ること');
    check($wout['other_candidates'] === ['PHP (曖昧さ回避)'], 'wikipedia: 他候補が返ること');
    check(str_contains($wout['url'], 'ja.wikipedia.org/wiki/PHP'), 'wikipedia: URLが返ること');

    $wikiEmpty = new App\Tools\WikipediaTool(fn (string $url) => ['status' => 200, 'body' => json_encode(['query' => ['search' => []]])]);
    check($wikiEmpty->execute(['query' => 'xyzzy'], 1)['found'] === false, 'wikipedia: 0件でfound=false');
    check($wiki->permissionLevel() === 'approval', 'wikipedia: 承認権限');

    // file tools（一時ワークスペース）
    $wsRoot = sys_get_temp_dir() . '/netnavi-ws-test-' . getmypid();
    $read = new App\Tools\FileReadTool($wsRoot);
    $write = new App\Tools\FileWriteTool($wsRoot);
    $list = new App\Tools\FileListTool($wsRoot);
    $delete = new App\Tools\FileDeleteTool($wsRoot);

    $wo = $write->execute(['filename' => 'memo.txt', 'content' => 'テスト内容'], 1);
    check($wo['saved'] === true && $wo['overwritten'] === false, 'ファイル: 新規保存');
    check($read->execute(['filename' => 'memo.txt'], 1)['content'] === 'テスト内容', 'ファイル: 読み込み');
    $write->execute(['filename' => 'memo.txt', 'content' => '追記', 'mode' => 'append'], 1);
    check($read->execute(['filename' => 'memo.txt'], 1)['content'] === 'テスト内容追記', 'ファイル: 追記');
    check($write->execute(['filename' => 'memo.txt', 'content' => '上書き'], 1)['overwritten'] === true, 'ファイル: 上書き時フラグ');
    $lo = $list->execute([], 1);
    check($lo['count'] === 1 && $lo['files'][0]['filename'] === 'memo.txt', 'ファイル: 一覧');

    // トラバーサル拒否
    foreach (['../evil.txt', '..\evil.txt', 'a/b.txt', '..'] as $bad) {
        $rejected = false;
        try { $write->execute(['filename' => $bad, 'content' => 'x'], 1); } catch (InvalidArgumentException $e) { $rejected = true; }
        check($rejected, 'ファイル: トラバーサル拒否 ' . $bad);
    }
    check(!is_file(sys_get_temp_dir() . '/evil.txt'), 'ファイル: ワークスペース外に書き出されないこと');

    // 削除
    check($delete->execute(['filename' => 'memo.txt'], 1)['deleted'] === true, 'ファイル: 削除');
    check($read->execute(['filename' => 'memo.txt'], 1)['found'] === false, 'ファイル: 削除後は見つからない');
    check($delete->dangerous() === true, 'ファイル: 削除はdangerous');
    check($write->permissionLevel() === 'approval' && $read->permissionLevel() === 'safe', 'ファイル: 権限レベル');

    // read_url入力バリデーション
    $readUrl = new App\Tools\ReadUrlTool();
    $threw = false;
    try { $readUrl->execute([], 1); } catch (InvalidArgumentException $e) { $threw = true; }
    check($threw, 'read_url: url必須');
    check($readUrl->permissionLevel() === 'approval', 'read_url: 承認権限');

    $emptyReadUrl = new App\Tools\ReadUrlTool(new class extends PageFetcher {
        public function fetch(string $url): array
        {
            return ['url' => $url, 'final_url' => $url, 'title' => '空', 'text' => '', 'text_source' => 'html', 'fetched_at' => '2026-12-21 00:00:00'];
        }
    });
    $emptyOut = $emptyReadUrl->execute(['url' => 'https://example.com/empty'], 1);
    check($emptyOut['empty_content'] === true && str_contains($emptyOut['warning'], 'JavaScript描画'), 'read_url: 本文空の警告が返ること');
    check($emptyOut['extraction_method'] === 'html', 'read_url: 抽出方法が返ること');

    // 後始末
    if (is_dir($wsRoot)) {
        foreach (glob($wsRoot . '/*/*') ?: [] as $f) { @unlink($f); }
        foreach (glob($wsRoot . '/*') ?: [] as $d) { @rmdir($d); }
        @rmdir($wsRoot);
    }
}


$themeService = new App\Services\ThemeService();
$presetTheme = $themeService->validateInput(['preset' => 'violet']);
check($presetTheme['preset'] === 'violet' && $presetTheme['colors'] === App\Services\ThemeService::PRESETS['violet']['colors'], 'テーマ: プリセット保存');
$customTheme = $themeService->validateInput([
    'preset' => 'custom',
    'colors' => ['bg' => '101010', 'panel' => '#202020', 'text' => '#EEEEEE', 'cyan' => '#abcdef', 'blue' => '#123456'],
]);
check($customTheme['preset'] === 'custom' && $customTheme['colors']['bg'] === '#101010', 'テーマ: カスタム色の正規化');
check($themeService->forUser(['theme_settings_json' => $themeService->encode($customTheme)])['colors'] === $customTheme['colors'], 'テーマ: 保存JSONを読めること');
$invalidTheme = false;
try {
    $themeService->validateInput(['preset' => 'custom', 'colors' => ['bg' => 'red']]);
} catch (InvalidArgumentException) {
    $invalidTheme = true;
}
check($invalidTheme, 'テーマ: 不正色を拒否');
$themeCss = $themeService->renderCss($themeService->defaults());
check(str_contains($themeCss, '--cyan-rgb:64,220,255') && str_contains($themeCss, '--bg:#07111f'), 'テーマ: CSS変数を出力');

echo "All tests passed.
";
