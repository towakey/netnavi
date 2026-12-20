<?php

declare(strict_types=1);

namespace App\Tools;

final class FileReadTool extends WorkspaceFileTool
{
    private const MAX_READ = 20000;

    public function key(): string
    {
        return 'file_read';
    }

    public function name(): string
    {
        return 'ファイルの読み込み';
    }

    public function description(): string
    {
        return 'ワークスペース内のファイルを読み込みます。ファイル名だけを指定してください。長いファイルは先頭2万文字まで返します。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'filename' => ['type' => 'string', 'description' => 'ファイル名（例: memo.txt）', 'maxLength' => 100],
            ],
            'required' => ['filename'],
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
        $path = $this->resolvePath($userId, (string)($input['filename'] ?? ''));
        if (!is_file($path)) {
            return ['found' => false, 'filename' => basename($path), 'message' => 'ファイルが見つかりません。file_listで一覧を確認してください。'];
        }
        $content = (string)file_get_contents($path);
        $truncated = mb_strlen($content) > self::MAX_READ;

        return [
            'found' => true,
            'filename' => basename($path),
            'size' => strlen($content),
            'content' => $truncated ? mb_substr($content, 0, self::MAX_READ) : $content,
            'truncated' => $truncated,
        ];
    }
}
