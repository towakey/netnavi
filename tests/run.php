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
use App\Repositories\MessageRepository;
use App\Repositories\ModelSettingsRepository;
use App\Repositories\PersonalityRepository;
use App\Repositories\UserRepository;
use App\Services\ConversationService;
use App\Services\SecretManager;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('TEST FAILED: ' . $message);
    }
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

$keyPath = sys_get_temp_dir() . '/netnavi-test-' . bin2hex(random_bytes(4)) . '.key';
$secrets = new SecretManager($keyPath);
$encrypted = $secrets->encrypt('test-secret-value');
check($encrypted !== 'test-secret-value' && $secrets->decrypt($encrypted) === 'test-secret-value', '秘密情報を暗号化・復号できること');
check($secrets->decrypt('v1:invalid') === null, '不正な暗号化データを復号しないこと');
@unlink($keyPath);

echo "All tests passed.\n";
