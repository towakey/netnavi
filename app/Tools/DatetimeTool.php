<?php

declare(strict_types=1);

namespace App\Tools;

final class DatetimeTool implements ToolInterface
{
    public function key(): string
    {
        return 'datetime_now';
    }

    public function name(): string
    {
        return '現在日時の取得';
    }

    public function description(): string
    {
        return '現在の日時・曜日を取得します。予定の相対日付（明日・来週など）を解釈する前に使ってください。';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass(), 'required' => []];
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
        $weekdays = ['日', '月', '火', '水', '木', '金', '土'];
        $now = new \DateTimeImmutable('now');

        return [
            'datetime' => $now->format('Y-m-d H:i:s'),
            'date' => $now->format('Y-m-d'),
            'time' => $now->format('H:i'),
            'weekday' => $weekdays[(int)$now->format('w')],
            'timezone' => date_default_timezone_get(),
        ];
    }
}
