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
use App\Repositories\PersonalityRepository;
use App\Repositories\SkillRepository;
use App\Repositories\UserRepository;
use App\Services\ConversationService;
use App\Services\MemoryService;
use App\Services\SecretManager;
use App\Services\SkillLoader;
use App\Services\SkillService;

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

$service = new ConversationService(
    $pdo,
    new ConversationRepository($pdo),
    new MessageRepository($pdo),
    new PersonalityRepository($pdo),
    new ModelSettingsRepository($pdo),
    new ApiUsageRepository($pdo),
    $fakeLlm,
    30,
    8000
);

$result = $service->sendReply($userId, null, 'こんにちは。これはテストです。');
check($result['content'] === 'テスト応答です。', '会話サービスが応答を返すこと');
check($result['usage']['total_tokens'] === 15, 'API使用量が正規化されること');

$streamed = '';
$streamResult = $service->streamReply($userId, null, 'ストリーミング確認', static function (string $delta) use (&$streamed): void {
    $streamed .= $delta;
});
check($streamed === 'テスト応答です。', 'ストリーミング差分が連結されること');
check($streamResult['content'] === 'テスト応答です。', 'ストリーミング結果が保存対象になること');

$messages = (new MessageRepository($pdo))->listByConversation((int)$result['conversation_id']);
check(count($messages) === 2, 'ユーザー/アシスタント両方のメッセージが保存されること');
check((int)(new ApiUsageRepository($pdo))->totalsByUser($userId)['requests'] === 2, 'API使用量が記録されること');

$otherUserId = $users->create('other', password_hash('long-enough-password', PASSWORD_DEFAULT), 'Other', 'user');
$accessDenied = false;
try {
    $service->sendReply($otherUserId, (int)$result['conversation_id'], '他人の会話への投稿');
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

$serviceWithMemory = new ConversationService(
    $pdo,
    new ConversationRepository($pdo),
    new MessageRepository($pdo),
    new PersonalityRepository($pdo),
    new ModelSettingsRepository($pdo),
    new ApiUsageRepository($pdo),
    $memoryLlm,
    30,
    8000,
    new MemoryService(
        $memoryRepository,
        new ModelSettingsRepository($pdo),
        new ApiUsageRepository($pdo),
        $memoryLlm
    )
);

$memoryResult = $serviceWithMemory->sendReply($userId, null, '私の好きな色は青です。覚えておいて。');
check($memoryResult['memory']['created'] === 1, '会話から記憶を抽出できること');
$extracted = $memoryRepository->findByTitle($userId, 'preference', '好きな色');
check($extracted !== null && $extracted['status'] === 'active', '抽出記憶が有効状態で保存されること');

$before = count($memoryLlm->captured);
$serviceWithMemory->sendReply($userId, (int)$memoryResult['conversation_id'], '私の好きな色は何？');
$chatMessages = $memoryLlm->captured[$before];
check(str_contains((string)$chatMessages[0]['content'], 'ユーザーの好きな色は青'), '関連記憶がチャットプロンプトへ注入されること');
check((int)$pdo->query("SELECT COUNT(*) FROM api_usage WHERE purpose = 'memory'")->fetchColumn() >= 2, '記憶抽出のAPI使用量が記録されること');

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

$serviceWithSkills = new ConversationService(
    $pdo,
    new ConversationRepository($pdo),
    new MessageRepository($pdo),
    new PersonalityRepository($pdo),
    new ModelSettingsRepository($pdo),
    new ApiUsageRepository($pdo),
    $memoryLlm,
    30,
    8000,
    null,
    $skillService
);
$before = count($memoryLlm->captured);
$serviceWithSkills->sendReply($userId, null, 'travel-plannerを使って旅行計画を立てて');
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

echo "All tests passed.\n";
