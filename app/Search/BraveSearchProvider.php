<?php

declare(strict_types=1);

namespace App\Search;

/**
 * Brave Search APIプロバイダー。APIキーが必要（Settingsで暗号化保存）。
 * https://api.search.brave.com/app/documentation/web-search/get-started
 */
final class BraveSearchProvider implements SearchProviderInterface
{
    public function __construct(private readonly string $apiKey)
    {
    }

    public function id(): string
    {
        return 'brave';
    }

    public function label(): string
    {
        return 'Brave Search API';
    }

    public function available(): bool
    {
        return $this->apiKey !== '';
    }

    public function unavailableReason(): string
    {
        return $this->available() ? '' : 'Brave Search APIキーが設定されていません。';
    }

    public function search(string $query, int $maxResults = 5): array
    {
        if (!$this->available()) {
            throw new \RuntimeException($this->unavailableReason());
        }

        $url = 'https://api.search.brave.com/res/v1/web/search?q=' . rawurlencode($query) . '&count=' . min(20, max(1, $maxResults));
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Accept-Encoding: gzip',
                'X-Subscription-Token: ' . $this->apiKey,
            ],
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false || $status !== 200) {
            throw new \RuntimeException('Brave Search APIエラー: HTTP ' . $status . ' ' . $error);
        }

        $data = json_decode((string)$body, true);
        $items = $data['web']['results'] ?? [];
        if (!is_array($items)) {
            throw new \RuntimeException('Brave Search APIの応答を解析できませんでした。');
        }

        $results = [];
        foreach ($items as $item) {
            $pageUrl = (string)($item['url'] ?? '');
            if (!preg_match('#^https?://#i', $pageUrl)) {
                continue;
            }
            $results[] = [
                'title' => trim((string)($item['title'] ?? '')),
                'url' => $pageUrl,
                'snippet' => trim((string)($item['description'] ?? '')),
            ];
        }

        return $results;
    }
}
