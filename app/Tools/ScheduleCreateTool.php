<?php

declare(strict_types=1);

namespace App\Tools;

use App\Repositories\ScheduleRepository;
use App\Services\ScheduleService;

final class ScheduleCreateTool implements ToolInterface
{
    public function __construct(
        private readonly ScheduleRepository $schedules,
        private readonly ScheduleService $service
    ) {
    }

    public function key(): string
    {
        return 'schedule_create';
    }

    public function name(): string
    {
        return '予定の登録';
    }

    public function description(): string
    {
        return 'ユーザーの予定を新規登録します。ユーザーの承認後に実行されます。start_at/end_atはYYYY-MM-DDTHH:MM形式、終日の場合はall_day=trueとしてください。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'description' => '予定のタイトル', 'maxLength' => 120],
                'start_at' => ['type' => 'string', 'description' => '開始日時 YYYY-MM-DDTHH:MM', 'maxLength' => 16],
                'end_at' => ['type' => 'string', 'description' => '終了日時 YYYY-MM-DDTHH:MM（省略可）', 'maxLength' => 16],
                'all_day' => ['type' => 'boolean', 'description' => '終日予定かどうか'],
                'location' => ['type' => 'string', 'description' => '場所（省略可）', 'maxLength' => 120],
                'description' => ['type' => 'string', 'description' => '補足説明（省略可）', 'maxLength' => 2000],
            ],
            'required' => ['title', 'start_at'],
        ];
    }

    public function permissionLevel(): string
    {
        return 'approval';
    }

    public function dangerous(): bool
    {
        return false;
    }

    public function execute(array $input, int $userId): array
    {
        $data = $this->service->input([
            'title' => (string)$input['title'],
            'start_at' => (string)$input['start_at'],
            'end_at' => (string)($input['end_at'] ?? ''),
            'all_day' => !empty($input['all_day']) ? '1' : '',
            'location' => (string)($input['location'] ?? ''),
            'description' => (string)($input['description'] ?? ''),
        ], false);

        $id = $this->schedules->create($userId, $data);

        return [
            'schedule_id' => $id,
            'title' => $data['title'],
            'start_at' => $data['start_at'],
            'end_at' => $data['end_at'],
        ];
    }
}
