<?php

declare(strict_types=1);

namespace App\Search;

/**
 * 検索プロバイダーの共通インターフェース。
 * 新しい検索サービスはこのインターフェースを実装してSearchServiceへ登録する。
 */
interface SearchProviderInterface
{
    /** プロバイダー識別子（設定保存用） */
    public function id(): string;

    /** 表示名 */
    public function label(): string;

    /** APIキー等が不足していて利用できない場合false */
    public function available(): bool;

    /** 利用できない理由（available=falseの場合の説明） */
    public function unavailableReason(): string;

    /**
     * 検索を実行する。
     *
     * @return array<int, array{title:string, url:string, snippet:string}>
     * @throws \RuntimeException 検索リクエスト自体の失敗時（0件は空配列で返す）
     */
    public function search(string $query, int $maxResults = 5): array;
}
