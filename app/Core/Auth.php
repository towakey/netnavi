<?php

declare(strict_types=1);

namespace App\Core;

use App\Repositories\LoginAttemptRepository;
use App\Repositories\UserRepository;

final class Auth
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly LoginAttemptRepository $attempts,
        private readonly int $maxAttempts,
        private readonly int $windowMinutes
    ) {
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function user(): ?array
    {
        $id = $_SESSION['user_id'] ?? null;
        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
            return null;
        }

        return $this->users->find((int)$id);
    }

    public function attempt(string $username, string $password, string $ip): bool
    {
        $username = trim($username);
        if ($this->attempts->countRecent($username, $ip, $this->windowMinutes) >= $this->maxAttempts) {
            return false;
        }

        $user = $this->users->findByUsername($username);
        if ($user === null || !password_verify($password, $user['password_hash'])) {
            $this->attempts->record($username, $ip, false);
            return false;
        }

        $this->attempts->clear($username, $ip);
        $this->users->touchLogin((int)$user['id']);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];

        return true;
    }

    public function logout(): void
    {
        unset($_SESSION['user_id']);
        session_regenerate_id(true);
    }

    public function requireLogin(): void
    {
        if (!$this->check()) {
            redirect('login.php');
        }
    }
}
