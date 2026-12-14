<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\View;
use App\Repositories\UserRepository;

final class SetupController
{
    public function __construct(private readonly App $app)
    {
    }

    public function handle(): void
    {
        $users = new UserRepository($this->app->db());
        if (!$this->app->config('security.allow_web_setup', false) || $users->count() > 0) {
            set_flash('Webセットアップは無効です。CLIでユーザーを作成してください。', 'error');
            redirect('login.php');
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            View::render($this->app, 'setup', [
                'title' => '初期セットアップ',
                'user' => null,
                'passwordMinLength' => (int)$this->app->config('security.password_min_length', 12),
            ]);
            return;
        }

        if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
            set_flash('CSRFトークンが無効です。', 'error');
            redirect('setup.php');
        }

        $username = trim((string)($_POST['username'] ?? ''));
        $displayName = trim((string)($_POST['display_name'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $minLength = (int)$this->app->config('security.password_min_length', 12);

        if (!preg_match('/\A[A-Za-z0-9_.-]{3,40}\z/', $username)) {
            set_flash('ユーザー名は3〜40文字の英数字・_・.・-にしてください。', 'error');
            redirect('setup.php');
        }
        if ($displayName === '') {
            $displayName = $username;
        }
        if (mb_strlen($password) < $minLength) {
            set_flash('パスワードは' . $minLength . '文字以上にしてください。', 'error');
            redirect('setup.php');
        }
        if ($password !== $confirm) {
            set_flash('パスワードと確認入力が一致しません。', 'error');
            redirect('setup.php');
        }

        $users->create($username, password_hash($password, PASSWORD_DEFAULT), $displayName, 'admin');
        set_flash('初期ユーザーを作成しました。NETNAVI_ALLOW_WEB_SETUP を false に戻してください。');
        redirect('login.php');
    }
}
