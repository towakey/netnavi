<?php

declare(strict_types=1);

namespace App\Tools;

interface ToolInterface
{
    /** ツール識別子（LLMへ渡す関数名） */
    public function key(): string;

    /** 表示名 */
    public function name(): string;

    /** LLMへ渡す説明文 */
    public function description(): string;

    /** JSON Schema風の入力定義（type=object, properties, required） */
    public function inputSchema(): array;

    /** safe: 自動実行可 / approval: ユーザー承認必須 / admin: 管理者のみ */
    public function permissionLevel(): string;

    /** @return array JSON化可能な実行結果 */
    public function execute(array $input, int $userId): array;
}
