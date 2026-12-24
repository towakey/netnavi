<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\ModelSettingsRepository;
use App\Repositories\PersonalityRepository;
use App\Repositories\SystemSettingRepository;
use App\Repositories\UserRepository;
use App\Services\OpenRouterService;
use App\Services\ThemeService;
use App\Services\UpdateService;

final class SettingsController
{
    public function __construct(private readonly App $app)
    {
    }

    public function handle(): void
    {
        $auth = ServiceFactory::auth($this->app);
        $auth->requireLogin();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
                set_flash('CSRFトークンが無効です。画面を再読み込みしてください。', 'error');
                if (wants_json()) {
                    json_flash_response();
                }
                redirect('settings.php');
            }

            $action = (string)($_POST['action'] ?? '');
            try {
                match ($action) {
                    'personality' => $this->updatePersonality(),
                    'theme' => $this->updateTheme((int)$auth->user()['id']),
                    'models' => $this->updateModels(),
                    'openrouter' => $this->updateOpenRouterKey(),
                    'search' => $this->updateSearch(),
                    'apply_update' => $this->applyUpdate(),
                    'password' => $this->changePassword((int)$auth->user()['id']),
                    default => throw new \InvalidArgumentException('不明な設定操作です。'),
                };
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                set_flash($e->getMessage(), 'error');
            }
            if (wants_json()) {
                json_flash_response(['action' => $action]);
            }
            redirect('settings.php');
        }

        $this->show();
    }

    private function show(): void
    {
        $auth = ServiceFactory::auth($this->app);
        $user = $auth->user();

        $modelList = $this->availableModels();
        View::render($this->app, 'settings', [
            'title' => 'Settings',
            'user' => $user,
            'personality' => (new PersonalityRepository($this->app->db()))->active(),
            'theme' => (new ThemeService())->forUser($user),
            'themePresets' => ThemeService::PRESETS,
            'themeColorLabels' => ThemeService::COLOR_LABELS,
            'models' => (new ModelSettingsRepository($this->app->db()))->all(),
            'openRouterStatus' => $this->openRouterStatus(),
            'availableModels' => $modelList['models'],
            'modelListError' => $modelList['error'],
            'modelListStale' => $modelList['stale'],
            'passwordMinLength' => (int)$this->app->config('security.password_min_length', 12),
            'searchProviderStatus' => ServiceFactory::searchService($this->app)->providerStatus(),
            'currentSearchProvider' => (new SystemSettingRepository($this->app->db()))->get('search_provider', 'html'),
            'updateStatus' => UpdateService::fromApp($this->app)->status(isset($_GET['refresh_update'])),
            'updateRepo' => (string)$this->app->config('update.repo', 'towakey/netnavi'),
            'cronScriptPath' => $this->app->root('cron/run.php'),
            'cronLogPath' => $this->app->root('storage/logs/cron.log'),
            'cronHomePath' => dirname($this->app->root()),
        ]);
    }

    private function updatePersonality(): void
    {
        $required = ['name', 'base_personality', 'tone', 'response_style', 'behavior_policy', 'relationship', 'behavior_constraints'];
        foreach ($required as $field) {
            if (trim((string)($_POST[$field] ?? '')) === '') {
                throw new \InvalidArgumentException('人格設定の必須項目が空です。');
            }
        }

        (new PersonalityRepository($this->app->db()))->updateActive([
            'name' => $_POST['name'],
            'base_personality' => $_POST['base_personality'],
            'tone' => $_POST['tone'],
            'response_style' => $_POST['response_style'],
            'behavior_policy' => $_POST['behavior_policy'],
            'relationship' => $_POST['relationship'],
            'behavior_constraints' => $_POST['behavior_constraints'],
            'custom_instructions' => (string)($_POST['custom_instructions'] ?? ''),
        ]);
        set_flash('人格設定を更新しました。');
    }

    private function updateTheme(int $userId): void
    {
        $themeService = new ThemeService();
        $theme = $themeService->validateInput($_POST);
        (new UserRepository($this->app->db()))->updateThemeSettings($userId, $themeService->encode($theme));
        set_flash('テーマカラーを保存しました。');
    }

    private function updateModels(): void
    {
        $repository = new ModelSettingsRepository($this->app->db());
        $knownIds = array_map(static fn (array $model): int => (int)$model['id'], $repository->all());
        $posted = $_POST['models'] ?? [];
        if (!is_array($posted)) {
            throw new \InvalidArgumentException('モデル設定の形式が不正です。');
        }

        $this->app->db()->beginTransaction();
        try {
            foreach ($knownIds as $id) {
                if (!isset($posted[$id]) || !is_array($posted[$id])) {
                    continue;
                }
                $row = $posted[$id];
                $modelId = trim((string)($row['model_id'] ?? ''));
                if ($modelId === '' || trim((string)($row['display_name'] ?? '')) === '') {
                    throw new \InvalidArgumentException('モデルIDと表示名は必須です。');
                }
                if (mb_strlen($modelId) > 200 || preg_match('/[\s\p{C}]/u', $modelId)) {
                    throw new \InvalidArgumentException('モデルIDの形式が不正です。');
                }
                $fallbackId = trim((string)($row['fallback_model_id'] ?? ''));
                if ($fallbackId !== '' && (mb_strlen($fallbackId) > 600 || preg_match('/[\s\p{C}]/u', str_replace(',', '', $fallbackId)))) {
                    throw new \InvalidArgumentException('フォールバックモデルIDの形式が不正です。');
                }
                $repository->update($id, [
                    'model_id' => $modelId,
                    'display_name' => $row['display_name'],
                    'is_free' => isset($row['is_free']),
                    'input_cost_per_1m' => (float)($row['input_cost_per_1m'] ?? 0),
                    'output_cost_per_1m' => (float)($row['output_cost_per_1m'] ?? 0),
                    'enabled' => isset($row['enabled']),
                    'fallback_model_id' => $fallbackId,
                    'fallback_enabled' => isset($row['fallback_enabled']),
                ]);
            }
            $this->app->db()->commit();
        } catch (\Throwable $e) {
            if ($this->app->db()->inTransaction()) {
                $this->app->db()->rollBack();
            }
            if ($e instanceof \InvalidArgumentException) {
                throw $e;
            }
            throw new \InvalidArgumentException('モデル設定を保存できませんでした。');
        }

        set_flash('モデル設定を更新しました。');
    }

    private function updateOpenRouterKey(): void
    {
        $settings = new SystemSettingRepository($this->app->db());
        if (isset($_POST['clear_key'])) {
            $settings->set('openrouter_api_key_encrypted', '');
            set_flash('アプリに保存したOpenRouter APIキーを削除しました。');
            return;
        }

        $apiKey = trim((string)($_POST['openrouter_api_key'] ?? ''));
        if ($apiKey === '') {
            throw new \InvalidArgumentException('OpenRouter APIキーを入力してください。');
        }
        if (mb_strlen($apiKey) < 20 || mb_strlen($apiKey) > 300 || preg_match('/\s/', $apiKey)) {
            throw new \InvalidArgumentException('OpenRouter APIキーの形式が不正です。');
        }

        $encrypted = ServiceFactory::secretManager($this->app)->encrypt($apiKey);
        $settings->set('openrouter_api_key_encrypted', $encrypted);
        set_flash('OpenRouter APIキーを保存しました。');
    }

    private function updateSearch(): void
    {
        $settings = new SystemSettingRepository($this->app->db());
        $provider = trim((string)($_POST['search_provider'] ?? 'html'));
        if (!in_array($provider, ['html', 'brave'], true)) {
            throw new \InvalidArgumentException('不明な検索プロバイダーです。');
        }
        $settings->set('search_provider', $provider);

        if (isset($_POST['clear_brave_key'])) {
            $settings->set('brave_api_key_encrypted', '');
        } else {
            $braveKey = trim((string)($_POST['brave_api_key'] ?? ''));
            if ($braveKey !== '') {
                if (mb_strlen($braveKey) < 10 || mb_strlen($braveKey) > 300 || preg_match('/\s/', $braveKey)) {
                    throw new \InvalidArgumentException('Brave APIキーの形式が不正です。');
                }
                $settings->set('brave_api_key_encrypted', ServiceFactory::secretManager($this->app)->encrypt($braveKey));
            }
        }

        set_flash('検索設定を保存しました。');
    }

    private function availableModels(): array
    {
        $cachePath = $this->app->root('storage/cache/openrouter-models-v2.json');
        $cached = $this->readModelCache($cachePath);
        $refresh = isset($_GET['refresh_models']);
        if (!$refresh && $cached !== null && (time() - (int)$cached['fetched_at']) < 21600) {
            return ['models' => $cached['models'], 'error' => false, 'stale' => false];
        }

        try {
            $models = (new OpenRouterService(ServiceFactory::openRouterConfig($this->app)))->listModels();
            file_put_contents(
                $cachePath,
                json_encode(['fetched_at' => time(), 'models' => $models], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                LOCK_EX
            );

            return ['models' => $models, 'error' => false, 'stale' => false];
        } catch (\Throwable $e) {
            $this->app->logger()->error('openrouter model list failed', ['error' => $e->getMessage()]);
            return [
                'models' => $cached['models'] ?? [],
                'error' => true,
                'stale' => $cached !== null,
            ];
        }
    }

    private function readModelCache(string $cachePath): ?array
    {
        if (!is_file($cachePath)) {
            return null;
        }

        $decoded = json_decode((string)file_get_contents($cachePath), true);
        if (!is_array($decoded) || !isset($decoded['fetched_at'], $decoded['models']) || !is_array($decoded['models'])) {
            return null;
        }

        return [
            'fetched_at' => (int)$decoded['fetched_at'],
            'models' => $decoded['models'],
        ];
    }

    private function openRouterStatus(): array
    {
        $encrypted = (new SystemSettingRepository($this->app->db()))->get('openrouter_api_key_encrypted', '');
        $databaseConfigured = false;
        $databaseValid = true;

        if ($encrypted !== '') {
            try {
                $apiKey = ServiceFactory::secretManager($this->app)->decrypt($encrypted);
                $databaseConfigured = is_string($apiKey) && $apiKey !== '';
                $databaseValid = $databaseConfigured;
            } catch (\Throwable) {
                $databaseValid = false;
            }
        }

        $envConfigured = trim((string)$this->app->config('openrouter.api_key', '')) !== '';
        $source = $databaseConfigured ? 'database' : ($envConfigured ? 'env' : 'none');

        return [
            'configured' => $databaseConfigured || $envConfigured,
            'source' => $source,
            'database_valid' => $databaseValid,
            'database_present' => $encrypted !== '',
        ];
    }

    private function applyUpdate(): void
    {
        $sha = trim((string)($_POST['sha'] ?? ''));
        if ($sha === '') {
            throw new \InvalidArgumentException('更新対象のコミットが指定されていません。');
        }
        $updater = UpdateService::fromApp($this->app);
        // 改ざん防止: 直前に確認した最新コミットと一致する場合だけ適用する
        $latest = $updater->latestCommit(true);
        if (!hash_equals($latest['sha'], $sha)) {
            throw new \InvalidArgumentException('更新対象が最新コミットと一致しません。再確認してください。');
        }
        $result = $updater->apply($sha);
        $migrated = count($result['migrated'] ?? []);
        set_flash('更新を適用しました（' . $result['copied'] . 'ファイルコピー' . ($migrated > 0 ? '・マイグレーション' . $migrated . '件適用' : '') . '）。', 'success');
    }

    private function changePassword(int $userId): void
    {
        $current = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $minLength = (int)$this->app->config('security.password_min_length', 12);

        $users = new UserRepository($this->app->db());
        $user = $users->find($userId);
        if ($user === null || !password_verify($current, $user['password_hash'])) {
            throw new \InvalidArgumentException('現在のパスワードが正しくありません。');
        }
        if (mb_strlen($new) < $minLength) {
            throw new \InvalidArgumentException('新しいパスワードは' . $minLength . '文字以上にしてください。');
        }
        if ($new !== $confirm) {
            throw new \InvalidArgumentException('新しいパスワードと確認入力が一致しません。');
        }

        $users->updatePassword($userId, password_hash($new, PASSWORD_DEFAULT));
        set_flash('パスワードを変更しました。');
    }
}
