<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ScheduleRepository;
use DateTimeImmutable;

final class ScheduleService
{
    public function __construct(private readonly ScheduleRepository $schedules)
    {
    }

    public function input(array $input, bool $withStatus): array
    {
        $title = trim((string)($input['title'] ?? ''));
        $description = trim((string)($input['description'] ?? ''));
        $location = trim((string)($input['location'] ?? ''));
        if ($title === '' || mb_strlen($title) > 120) {
            throw new \InvalidArgumentException('予定タイトルは1〜120文字にしてください。');
        }
        if (mb_strlen($description) > 2000) {
            throw new \InvalidArgumentException('予定の説明は2000文字以内にしてください。');
        }
        if (mb_strlen($location) > 120) {
            throw new \InvalidArgumentException('場所は120文字以内にしてください。');
        }

        $allDay = !empty($input['all_day']);
        $start = $this->parseDateTimeLocal((string)($input['start_at'] ?? ''), '開始日時');
        $end = trim((string)($input['end_at'] ?? '')) === ''
            ? null
            : $this->parseDateTimeLocal((string)$input['end_at'], '終了日時');

        if ($allDay) {
            $startAt = $start->format('Y-m-d') . ' 00:00:00';
            $endAt = ($end ?? $start)->format('Y-m-d') . ' 23:59:59';
        } else {
            $startAt = $start->format('Y-m-d H:i:s');
            $endAt = $end?->format('Y-m-d H:i:s');
        }
        if ($endAt !== null && $endAt < $startAt) {
            throw new \InvalidArgumentException('終了日時は開始日時以降にしてください。');
        }

        $status = 'active';
        if ($withStatus) {
            $status = (string)($input['status'] ?? '');
            if (!in_array($status, ScheduleRepository::STATUSES, true)) {
                throw new \InvalidArgumentException('予定ステータスが不正です。');
            }
        }

        return [
            'title' => $title,
            'description' => $description,
            'location' => $location,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'all_day' => $allDay,
            'recurrence_rule' => null,
            'status' => $status,
        ];
    }

    public function calendarFor(int $userId, string $month): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $month = date('Y-m');
        }
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01');
        if ($first === false) {
            $first = new DateTimeImmutable('first day of this month');
        }

        $gridStart = $first->modify('-' . ((int)$first->format('N') - 1) . ' days');
        $last = $first->modify('last day of this month');
        $gridEnd = $last->modify('+' . (7 - (int)$last->format('N')) . ' days');
        $events = $this->schedules->between(
            $userId,
            $gridStart->format('Y-m-d') . ' 00:00:00',
            $gridEnd->format('Y-m-d') . ' 23:59:59'
        );

        $days = [];
        for ($day = $gridStart; $day <= $gridEnd; $day = $day->modify('+1 day')) {
            $days[$day->format('Y-m-d')] = [
                'date' => $day->format('Y-m-d'),
                'day' => (int)$day->format('j'),
                'in_month' => $day->format('Y-m') === $first->format('Y-m'),
                'is_today' => $day->format('Y-m-d') === date('Y-m-d'),
                'events' => [],
            ];
        }

        foreach ($events as $event) {
            $eventStart = substr((string)$event['start_at'], 0, 10);
            $eventEnd = substr((string)($event['end_at'] ?? $event['start_at']), 0, 10);
            $start = max($eventStart, $gridStart->format('Y-m-d'));
            $end = min($eventEnd, $gridEnd->format('Y-m-d'));
            for ($date = $start; $date <= $end && isset($days[$date]); $date = date('Y-m-d', strtotime($date . ' +1 day'))) {
                $days[$date]['events'][] = $event;
            }
        }

        return [
            'month' => $first->format('Y-m'),
            'label' => $first->format('Y年n月'),
            'previous' => $first->modify('-1 month')->format('Y-m'),
            'next' => $first->modify('+1 month')->format('Y-m'),
            'weeks' => array_chunk(array_values($days), 7),
        ];
    }

    public function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    public static function timeLabel(array $schedule): string
    {
        if (!empty($schedule['all_day'])) {
            return '終日';
        }
        $label = substr((string)$schedule['start_at'], 11, 5);
        if (!empty($schedule['end_at'])) {
            $label .= '〜' . substr((string)$schedule['end_at'], 11, 5);
        }

        return $label;
    }

    public static function inputValue(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return str_replace(' ', 'T', substr($value, 0, 16));
    }

    private function parseDateTimeLocal(string $value, string $label): DateTimeImmutable
    {
        $value = trim($value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
        if ($date === false || $date->format('Y-m-d\TH:i') !== $value) {
            throw new \InvalidArgumentException($label . 'の形式が不正です。');
        }

        return $date;
    }
}
