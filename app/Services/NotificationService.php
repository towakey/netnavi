<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\NotificationRepository;

final class NotificationService
{
    public function __construct(private readonly NotificationRepository $notifications)
    {
    }

    public function notifyWeb(int $userId, string $type, string $title, string $body, array $payload = [], ?string $dedupeKey = null): bool
    {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '') {
            throw new \InvalidArgumentException('通知タイトルと本文が必要です。');
        }

        return $this->notifications->createWeb($userId, $type, $title, $body, $payload, $dedupeKey, date('Y-m-d H:i:s')) !== null;
    }

    public function markAllRead(int $userId): int
    {
        return $this->notifications->markAllRead($userId, date('Y-m-d H:i:s'));
    }
}
