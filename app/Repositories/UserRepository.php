<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class UserRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(string $username, string $passwordHash, string $displayName, string $role = 'user'): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (username, password_hash, display_name, role)
             VALUES (:username, :password_hash, :display_name, :role)'
        );
        $stmt->execute([
            'username' => trim($username),
            'password_hash' => $passwordHash,
            'display_name' => trim($displayName),
            'role' => $role,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $user = $stmt->fetch();
        return $user === false ? null : $user;
    }

    public function findByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE username = :username');
        $stmt->execute(['username' => trim($username)]);
        $user = $stmt->fetch();
        return $user === false ? null : $user;
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        return $this->pdo->query('SELECT * FROM users ORDER BY id')->fetchAll();
    }

    public function count(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    public function touchLogin(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->execute(['id' => $id]);
    }

    public function updatePassword(int $id, string $passwordHash): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET password_hash = :hash, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->execute(['hash' => $passwordHash, 'id' => $id]);
    }

    public function updateFeedbackApiToken(int $id, string $encryptedToken): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET feedback_api_token_encrypted = :token, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->execute(['token' => $encryptedToken, 'id' => $id]);
    }

    public function updateThemeSettings(int $id, string $themeSettingsJson): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET theme_settings_json = :theme, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->execute(['theme' => $themeSettingsJson, 'id' => $id]);
    }
}
