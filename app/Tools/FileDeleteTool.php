<?php

declare(strict_types=1);

namespace App\Tools;

final class FileDeleteTool extends WorkspaceFileTool
{
    public function key(): string
    {
        return 'file_delete';
    }

    public function name(): string
    {
        return 'ファイルの削除';
    }

    public function description(): string
    {
        return 'ワークスペース内のファイルを削除します。削除したファイルは元に戻せません。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'filename' => ['type' => 'string', 'description' => '削除するファイル名', 'maxLength' => 100],
            ],
            'required' => ['filename'],
        ];
    }

    public function permissionLevel(): string
    {
        return 'approval';
    }

    public function dangerous(): bool
    {
        return true;
    }

    public function execute(array $input, int $userId): array
    {
        $path = $this->resolvePath($userId, (string)($input['filename'] ?? ''));
        if (!is_file($path)) {
            return ['deleted' => false, 'filename' => basename($path), 'message' => 'ファイルが見つかりません。'];
        }
        if (!unlink($path)) {
            throw new \RuntimeException('ファイルの削除に失敗しました。');
        }

        return ['deleted' => true, 'filename' => basename($path)];
    }
}
