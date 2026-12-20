<?php

declare(strict_types=1);

namespace App\Tools;

final class FileWriteTool extends WorkspaceFileTool
{
    private const MAX_WRITE = 100000;

    public function key(): string
    {
        return 'file_write';
    }

    public function name(): string
    {
        return 'ファイルの保存';
    }

    public function description(): string
    {
        return 'ワークスペースにテキストファイルを保存します。同名ファイルは上書きされます。modeにappendを指定すると追記になります。10万文字まで。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'filename' => ['type' => 'string', 'description' => 'ファイル名（例: memo.txt）', 'maxLength' => 100],
                'content' => ['type' => 'string', 'description' => '保存する内容'],
                'mode' => ['type' => 'string', 'enum' => ['overwrite', 'append'], 'description' => 'overwrite(既定)=上書き / append=追記'],
            ],
            'required' => ['filename', 'content'],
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
        $path = $this->resolvePath($userId, (string)($input['filename'] ?? ''));
        $content = (string)($input['content'] ?? '');
        if (mb_strlen($content) > self::MAX_WRITE) {
            throw new \InvalidArgumentException('内容が長すぎます（10万文字まで）。');
        }
        $append = ($input['mode'] ?? 'overwrite') === 'append';
        $existed = is_file($path);
        $flags = $append ? FILE_APPEND : 0;
        if (file_put_contents($path, $content, $flags | LOCK_EX) === false) {
            throw new \RuntimeException('ファイルの書き込みに失敗しました。');
        }

        return [
            'saved' => true,
            'filename' => basename($path),
            'size' => filesize($path),
            'mode' => $append ? 'append' : 'overwrite',
            'overwritten' => !$append && $existed,
        ];
    }
}
