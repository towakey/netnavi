<?php

declare(strict_types=1);

namespace App\Marketplace;

interface MarketplaceConnectorInterface
{
    /** コネクタ識別子 */
    public function key(): string;

    /** 表示名 */
    public function label(): string;

    /**
     * スキルを検索する。
     * @return array<int, array{ref:string, name:string, description:string, provider:string, repo_url:string, license:string, version:string}>
     */
    public function search(string $query, int $limit = 20): array;

    /**
     * スキルパッケージを取得する。
     * @return array{markdown:string, files:array<string, string>, name:string, description:string, version:string, license:string, repo_url:string}
     *   filesは skill ディレクトリ内の相対パス => 内容（SKILL.mdは含まない）
     */
    public function fetch(string $ref): array;
}
