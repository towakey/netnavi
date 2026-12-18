<?php

declare(strict_types=1);

namespace App\Tools;

use App\Repositories\MemoryRepository;

final class MemorySearchTool implements ToolInterface
{
    public function __construct(private readonly MemoryRepository $memories)
    {
    }

    public function key(): string
    {
        return 'memory_search';
    }

    public function name(): string
    {
        return '長期記憶の検索';
    }

    public function description(): string
    {
        return 'ユーザーの長期記憶（プロフィール・好み・プロジェクト・経験・知識・ルーティン）を検索します。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => '検索キーワード', 'maxLength' => 200],
                'limit' => ['type' => 'integer', 'description' => '最大件数（1〜10）'],
            ],
            'required' => ['query'],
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
        $limit = max(1, min(10, (int)($input['limit'] ?? 5)));
        $rows = $this->memories->searchActive($userId, (string)$input['query'], $limit);

        return [
            'count' => count($rows),
            'memories' => array_map(static fn (array $row): array => [
                'category' => $row['category'],
                'title' => $row['title'],
                'content' => str_limit((string)$row['content'], 400),
            ], $rows),
        ];
    }
}
