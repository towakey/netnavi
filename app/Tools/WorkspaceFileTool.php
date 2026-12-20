<?php

declare(strict_types=1);

namespace App\Tools;

/** ワークスペースファイルツール共通のパス解決。ユーザーごとの専用ディレクトリに閉じ込める */
abstract class WorkspaceFileTool implements ToolInterface
{
    public function __construct(private readonly ?string $workspaceRoot = null)
    {
    }

    /** ファイル名を検証してワークスペース内の絶対パスを返す。トラバーサルは例外 */
    protected function resolvePath(int $userId, string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new \InvalidArgumentException('ファイル名が空または長すぎます。');
        }
        if ($name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, chr(92)) || str_contains($name, chr(0))) {
            throw new \InvalidArgumentException('ファイル名にパス区切りや .. は使えません。');
        }

        return $this->workspaceDir($userId) . '/' . $name;
    }

    protected function workspaceDir(int $userId): string
    {
        $root = $this->workspaceRoot ?? dirname(__DIR__, 2) . '/storage/workspace';
        $dir = $root . '/' . $userId;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir;
    }
}
