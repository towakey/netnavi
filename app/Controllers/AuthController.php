<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;
use App\Core\View;

final class AuthController
{
    public function __construct(private readonly App $app)
    {
    }

    public function showLogin(): void
    {
        $auth = ServiceFactory::auth($this->app);
        if ($auth->check()) {
            redirect('index.php');
        }

        View::render($this->app, 'login', [
            'title' => 'ログイン',
            'user' => null,
        ]);
    }

    public function login(): void
    {
        if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
            set_flash('CSRFトークンが無効です。画面を再読み込みしてください。', 'error');
            redirect('login.php');
        }

        $auth = ServiceFactory::auth($this->app);
        $ok = $auth->attempt(
            (string)($_POST['username'] ?? ''),
            (string)($_POST['password'] ?? ''),
            (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown')
        );

        if (!$ok) {
            set_flash('ユーザー名またはパスワードが正しくありません。', 'error');
            redirect('login.php');
        }

        redirect('index.php');
    }

    public function logout(): void
    {
        ServiceFactory::auth($this->app)->logout();
        redirect('login.php');
    }
}
