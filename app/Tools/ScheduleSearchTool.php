<?php

declare(strict_types=1);

namespace App\Tools;

use App\Repositories\ScheduleRepository;
use App\Services\ScheduleService;

final class ScheduleSearchTool implements ToolInterface
{
    public function __construct(private readonly ScheduleRepository $schedules)
    {
    }

    public function key(): string
    {
        return 'schedule_search';
    }

    public function name(): string
    {
        return '予定の検索';
    }

    public function description(): string
    {
        return 'ユーザーの予定を検索します。date（Y-m-d）指定でその日の予定、query指定でキーワード検索、どちらも無ければ今後の予定を返します。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD形式の日付', 'maxLength' => 10],
                'query' => ['type' => 'string', 'description' => 'タイトル・場所・説明の検索キーワード', 'maxLength' => 100],
            ],
            'required' => [],
        ];
    }

    public function permissionLevel(): string
    {
        return 'safe';
    }

    public function dangerous(): bool
    {
        return false;
    }

    public function execute(array $input, int $userId): array
    {
        $date = trim((string)($input['date'] ?? ''));
        $query = trim((string)($input['query'] ?? ''));

        if ($date !== '') {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($dt === false || $dt->format('Y-m-d') !== $date) {
                throw new \InvalidArgumentException('dateはYYYY-MM-DD形式で指定してください。');
            }
            $rows = $this->schedules->forDate($userId, $date);
        } else {
            $rows = $this->schedules->listForUser($userId, 'upcoming', 'active', $query, date('Y-m-d H:i:s'));
        }

        $rows = array_slice($rows, 0, 10);

        return [
            'count' => count($rows),
            'schedules' => array_map(static fn (array $row): array => [
                'id' => (int)$row['id'],
                'title' => $row['title'],
                'start_at' => $row['start_at'],
                'end_at' => $row['end_at'],
                'all_day' => (bool)$row['all_day'],
                'time' => ScheduleService::timeLabel($row),
                'location' => $row['location'],
                'status' => $row['status'],
            ], $rows),
        ];
    }
}
