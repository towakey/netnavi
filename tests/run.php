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
use App\Repositories\MemoryRepository;
use App\Repositories\MessageRepository;
use App\Repositories\ModelSettingsRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\PersonalityRepository;
use App\Repositories\ScheduleRepository;
use App\Repositories\ScheduledTaskRepository;
use App\Repositories\AgentRunRepository;
use App\Repositories\SkillRepository;
use App\Repositories\ToolRepository;
use App\Repositories\UserRepository;
use App\Services\ConversationService;
use App\Services\MemoryService;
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
use App\Tools\MemorySaveTool;
use App\Tools\MemorySearchTool;
use App\Tools\ScheduleCreateTool;
use App\Tools\ScheduleSearchTool;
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
        new ScheduleSearchTool($scheduleRepository),
        new ScheduleCreateTool($scheduleRepository, new ScheduleService($scheduleRepository)),
        new WebSearchTool(),
    ]);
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
        30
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

foreach (['users', 'conversations', 'messages', 'agent_personality', 'memories', 'model_settings', 'api_usage', 'skills', 'tool_definitions', 'mcp_servers', 'notifications'] as $table) {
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
    new ScheduleSearchTool($scheduleRepository),
    new ScheduleCreateTool($scheduleRepository, $scheduleService),
    new WebSearchTool(),
]);
$toolService->sync();
$toolService->sync();
check(count($toolRepository->all()) === 6, 'ツール定義が冪等に同期されること');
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
    100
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
$loopAgent = new AgentService($agentRuns, $toolService, $modelsRepository, $apiUsage, $scriptedLlmAlwaysTool, $personalities, null, null, 5, 100);
$run = $loopAgent->start($userId, '無限ループテスト');
check($run['status'] === 'failed', '無限ループが中断されること');
check(str_contains((string)$run['error_message'], '繰り返') || str_contains((string)$run['error_message'], '最大ステップ数'), '反復または最大ステップ数で中断されること');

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

echo "All tests passed.\n";
