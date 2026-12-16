<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ScheduleRepository;
use App\Repositories\ScheduledTaskRepository;
use App\Repositories\UserRepository;
use DateTimeImmutable;

final class SchedulerService
{
    private const DEFAULT_TASKS = [
        'schedule_morning_digest' => [
            'name' => '今日の予定確認',
            'time' => '07:30',
            'priority' => 10,
        ],
        'schedule_tomorrow_digest' => [
            'name' => '明日の予定確認',
            'time' => '20:00',
            'priority' => 5,
        ],
    ];

    public function __construct(
        private readonly ScheduledTaskRepository $tasks,
        private readonly ScheduleRepository $schedules,
        private readonly NotificationService $notifications,
        private readonly UserRepository $users
    ) {
    }

    public function ensureDefaultTasksForAllUsers(): void
    {
        foreach ($this->users->all() as $user) {
            $this->ensureDefaultTasks((int)$user['id']);
        }
    }

    public function ensureDefaultTasks(int $userId): void
    {
        foreach (self::DEFAULT_TASKS as $type => $definition) {
            if ($this->tasks->findByType($userId, $type) !== null) {
                continue;
            }
            $nextRunAt = $this->nextDailyAt($definition['time'], $this->now());
            try {
                $this->tasks->create(
                    $userId,
                    $definition['name'],
                    $type,
                    ['time' => $definition['time']],
                    $nextRunAt,
                    'daily',
                    $nextRunAt,
                    $definition['priority'],
                    3
                );
            } catch (\PDOException $e) {
                if ($this->tasks->findByType($userId, $type) === null) {
                    throw $e;
                }
            }
        }
    }

    public function runDueTasks(int $limit = 10, ?string $workerId = null): array
    {
        $workerId ??= 'cron-' . getmypid();
        $this->ensureDefaultTasksForAllUsers();
        $this->tasks->recoverStaleRunning(date('Y-m-d H:i:s', time() - 1800), $this->now());

        $results = [];
        for ($i = 0; $i < max(1, $limit); $i++) {
            $task = $this->tasks->claimDue($this->now(), $workerId);
            if ($task === null) {
                break;
            }
            $results[] = $this->executeClaimedTask($task);
        }

        return $results;
    }

    public function executeClaimedTask(array $task): array
    {
        try {
            $result = $this->executeTask($task);
            $finishedAt = $this->now();
            $nextRunAt = $this->nextRunAfterExecution($task, $finishedAt);
            $this->tasks->markRunSuccess((int)$task['id'], (int)$task['execution_id'], $nextRunAt, $result, $finishedAt);

            return ['task_id' => (int)$task['id'], 'status' => 'success', 'result' => $result];
        } catch (\Throwable $e) {
            $finishedAt = $this->now();
            $attempts = (int)$task['attempts'];
            $maxAttempts = max(1, (int)$task['max_attempts']);
            $finalFailure = $attempts >= $maxAttempts;
            $retryAt = $finalFailure ? null : date('Y-m-d H:i:s', time() + min(120, 15 * $attempts) * 60);
            $this->tasks->markRunFailure(
                (int)$task['id'],
                (int)$task['execution_id'],
                $finalFailure ? 'failed' : 'pending',
                $retryAt,
                $e->getMessage(),
                $finishedAt
            );

            return ['task_id' => (int)$task['id'], 'status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    public function cancelForUser(int $id, int $userId): void
    {
        if (!$this->tasks->cancelForUser($id, $userId)) {
            throw new \InvalidArgumentException('実行中でないタスクが見つかりません。');
        }
    }

    public function reactivateForUser(int $id, int $userId): void
    {
        $task = $this->tasks->findForUser($id, $userId);
        if ($task === null) {
            throw new \InvalidArgumentException('指定されたタスクが見つかりません。');
        }
        $nextRunAt = $this->nextRunForTask($task, $this->now()) ?? $this->now();
        if (!$this->tasks->reactivateForUser($id, $userId, $nextRunAt)) {
            throw new \InvalidArgumentException('このタスクは再開できません。');
        }
    }

    public function runNowForUser(int $id, int $userId): void
    {
        if (!$this->tasks->runNowForUser($id, $userId, $this->now())) {
            throw new \InvalidArgumentException('このタスクは即時実行待ちにできません。');
        }
    }

    public function nextRunForTask(array $task, string $after): ?string
    {
        if (($task['recurrence_rule'] ?? null) !== 'daily') {
            return null;
        }

        return $this->nextDailyAt($this->dailyTime($task), $after);
    }

    private function nextRunAfterExecution(array $task, string $finishedAt): ?string
    {
        if (($task['recurrence_rule'] ?? null) !== 'daily') {
            return null;
        }
        $nextDay = (new DateTimeImmutable($finishedAt))->modify('+1 day');
        $next = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $nextDay->format('Y-m-d') . ' ' . $this->dailyTime($task));
        if ($next === false) {
            throw new \InvalidArgumentException('定期実行時刻が不正です。');
        }

        return $next->format('Y-m-d H:i:00');
    }

    public function nextDailyAt(string $time, string $after): string
    {
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            $time = '07:00';
        }
        $base = new DateTimeImmutable($after);
        $candidate = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $base->format('Y-m-d') . ' ' . $time);
        if ($candidate === false) {
            throw new \InvalidArgumentException('定期実行時刻が不正です。');
        }
        if ($candidate <= $base) {
            $candidate = $candidate->modify('+1 day');
        }

        return $candidate->format('Y-m-d H:i:00');
    }

    public function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private function dailyTime(array $task): string
    {
        $payload = json_decode((string)($task['payload_json'] ?? '{}'), true);
        $time = is_array($payload) ? (string)($payload['time'] ?? '07:00') : '07:00';

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '07:00';
    }

    private function executeTask(array $task): string
    {
        $userId = (int)($task['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new \RuntimeException('タスクにユーザーが紐付いていません。');
        }

        return match ((string)$task['task_type']) {
            'schedule_morning_digest' => $this->scheduleDigest($userId, date('Y-m-d'), '今日', 'schedule-morning'),
            'schedule_tomorrow_digest' => $this->scheduleDigest($userId, date('Y-m-d', strtotime('+1 day')), '明日', 'schedule-tomorrow'),
            default => throw new \RuntimeException('未対応のタスク種別です: ' . (string)$task['task_type']),
        };
    }

    private function scheduleDigest(int $userId, string $date, string $dayLabel, string $dedupePrefix): string
    {
        $events = array_values(array_filter(
            $this->schedules->forDate($userId, $date),
            static fn (array $event): bool => $event['status'] === 'active'
        ));
        $dateLabel = date('n月j日', strtotime($date));
        $count = count($events);
        $lines = [];
        if ($count === 0) {
            $lines[] = $dateLabel . '（' . $dayLabel . '）の予定はありません。';
        } else {
            $lines[] = $dateLabel . '（' . $dayLabel . '）の予定は ' . $count . ' 件です。';
            foreach (array_slice($events, 0, 5) as $event) {
                $line = '・' . ScheduleService::timeLabel($event) . ' ' . $event['title'];
                if (trim((string)$event['location']) !== '') {
                    $line .= ' @ ' . $event['location'];
                }
                $lines[] = $line;
            }
            if ($count > 5) {
                $lines[] = 'ほか ' . ($count - 5) . ' 件';
            }
        }

        $body = implode("\n", $lines);
        $this->notifications->notifyWeb(
            $userId,
            'schedule_digest',
            $dayLabel . 'の予定確認',
            $body,
            ['date' => $date, 'count' => $count],
            $dedupePrefix . ':' . $userId . ':' . $date
        );

        return $body;
    }
}
