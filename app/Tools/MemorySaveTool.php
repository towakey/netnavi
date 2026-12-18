<?php

declare(strict_types=1);

namespace App\Tools;

use App\Repositories\MemoryRepository;

final class MemorySaveTool implements ToolInterface
{
    public function __construct(private readonly MemoryRepository $memories)
    {
    }

    public function key(): string
    {
        return 'memory_save';
    }

    public function name(): string
    {
        return '長期記憶の保存';
    }

    public function description(): string
    {
        return 'ユーザーについての重要な情報を長期記憶へ保存します。同名の記憶がある場合は内容を統合更新します。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'category' => ['type' => 'string', 'description' => 'profile/preference/project/experience/knowledge/routine のいずれか', 'maxLength' => 30],
                'title' => ['type' => 'string', 'description' => '短い見出し', 'maxLength' => 120],
                'content' => ['type' => 'string', 'description' => '保存する具体的な情報', 'maxLength' => 2000],
            ],
            'required' => ['category', 'title', 'content'],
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
        $category = strtolower(trim((string)$input['category']));
        if (!in_array($category, MemoryRepository::CATEGORIES, true)) {
            throw new \InvalidArgumentException('カテゴリは ' . implode('/', MemoryRepository::CATEGORIES) . ' のいずれかです。');
        }
        $title = trim((string)$input['title']);
        $content = trim((string)$input['content']);
        if ($title === '' || $content === '') {
            throw new \InvalidArgumentException('titleとcontentは必須です。');
        }

        $existing = $this->memories->findByTitle($userId, $category, $title);
        if ($existing !== null) {
            $this->memories->integrate(
                (int)$existing['id'],
                $userId,
                $content,
                (int)$existing['importance'],
                (float)$existing['confidence'],
                (string)$existing['status'],
                'agent-tool'
            );

            return ['memory_id' => (int)$existing['id'], 'action' => 'updated', 'title' => $title];
        }

        $id = $this->memories->create($userId, $category, $title, $content, 'agent-tool');

        return ['memory_id' => $id, 'action' => 'created', 'title' => $title];
    }
}
