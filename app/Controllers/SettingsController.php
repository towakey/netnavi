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
                redirect('settings.php');
            }

            $action = (string)($_POST['action'] ?? '');
            try {
                match ($action) {
                    'personality' => $this->updatePersonality(),
                    'models' => $this->updateModels(),
                    'openrouter' => $this->updateOpenRouterKey(),
                    'password' => $this->changePassword((int)$auth->user()['id']),
                    default => throw new \InvalidArgumentException('不明な設定操作です。'),
                };
            } catch (\InvalidArgumentException $e) {
                set_flash($e->getMessage(), 'error');
            }
            redirect('settings.php');
        }

        $this->show();
    }

    private function show(): void
    {
        $auth = ServiceFactory::auth($this->app);
        $user = $auth->user();

        View::render($this->app, 'settings', [
            'title' => 'Settings',
            'user' => $user,
            'personality' => (new PersonalityRepository($this->app->db()))->active(),
            'models' => (new ModelSettingsRepository($this->app->db()))->all(),
            'openRouterStatus' => $this->openRouterStatus(),
            'passwordMinLength' => (int)$this->app->config('security.password_min_length', 12),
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
                if (trim((string)($row['model_id'] ?? '')) === '' || trim((string)($row['display_name'] ?? '')) === '') {
                    throw new \InvalidArgumentException('モデルIDと表示名は必須です。');
                }
                $repository->update($id, [
                    'model_id' => $row['model_id'],
                    'display_name' => $row['display_name'],
                    'is_free' => isset($row['is_free']),
                    'input_cost_per_1m' => (float)($row['input_cost_per_1m'] ?? 0),
                    'output_cost_per_1m' => (float)($row['output_cost_per_1m'] ?? 0),
                    'enabled' => isset($row['enabled']),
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
