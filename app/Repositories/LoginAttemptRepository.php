<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class LoginAttemptRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function record(string $username, string $ip, bool $succeeded): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO login_attempts (username, ip_address, succeeded) VALUES (:username, :ip, :succeeded)'
        );
        $stmt->execute([
            'username' => mb_substr($username, 0, 120),
            'ip' => mb_substr($ip, 0, 64),
            'succeeded' => $succeeded ? 1 : 0,
        ]);
    }

    public function countRecent(string $username, string $ip, int $windowMinutes): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM login_attempts
             WHERE username = :username
               AND ip_address = :ip
               AND succeeded = 0
               AND created_at >= datetime('now', '-' || :minutes || ' minutes')"
        );
        $stmt->execute([
            'username' => mb_substr($username, 0, 120),
            'ip' => mb_substr($ip, 0, 64),
            'minutes' => max(1, $windowMinutes),
        ]);

        return (int)$stmt->fetchColumn();
    }

    public function clear(string $username, string $ip): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM login_attempts WHERE username = :username AND ip_address = :ip');
        $stmt->execute([
            'username' => mb_substr($username, 0, 120),
            'ip' => mb_substr($ip, 0, 64),
        ]);
    }
}
