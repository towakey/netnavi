<?php

declare(strict_types=1);

namespace App\Tools;

final class FileListTool extends WorkspaceFileTool
{
    public function key(): string
    {
        return 'file_list';
    }

    public function name(): string
    {
        return 'ファイル一覧の取得';
    }

    public function description(): string
    {
        return 'ワークスペース内のファイル一覧（名前・サイズ・更新日時）を返します。';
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
        $dir = $this->workspaceDir($userId);
        $files = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !is_file($dir . '/' . $entry)) {
                continue;
            }
            $files[] = [
                'filename' => $entry,
                'size' => filesize($dir . '/' . $entry),
                'modified_at' => date('Y-m-d H:i:s', filemtime($dir . '/' . $entry)),
            ];
            if (count($files) >= 100) {
                break;
            }
        }

        return ['count' => count($files), 'files' => $files];
    }
}
