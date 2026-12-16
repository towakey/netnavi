<?php

declare(strict_types=1);

namespace App\Tools;

final class WebSearchTool implements ToolInterface
{
    public function key(): string
    {
        return 'web_search';
    }

    public function name(): string
    {
        return 'Web検索';
    }

    public function description(): string
    {
        return 'Web検索を実行し、結果のタイトル・URL・スニペットを返します。検索語句は外部サービスへ送信されます。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => '検索キーワード', 'maxLength' => 200],
            ],
            'required' => ['query'],
        ];
    }

    public function permissionLevel(): string
    {
        return 'approval';
    }

    public function execute(array $input, int $userId): array
    {
        $query = trim((string)$input['query']);
        if ($query === '') {
            throw new \InvalidArgumentException('queryは必須です。');
        }

        // shortcut: DuckDuckGo liteのHTML解析はサイト構造変更で壊れ得る。公式API等へ移行するまでの暫定実装。
        $url = 'https://lite.duckduckgo.com/lite/?q=' . rawurlencode($query);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_USERAGENT => 'NETNAVI/1.0 (+personal agent)',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $html = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($html === false || $status >= 400) {
            throw new \RuntimeException('Web検索に失敗しました (HTTP ' . $status . '): ' . $error);
        }

        return ['query' => $query, 'results' => $this->parseResults((string)$html)];
    }

    private function parseResults(string $html): array
    {
        $results = [];
        if (!preg_match_all('/<a[^>]+class="result-link"[^>]+href="([^"]+)"[^>]*>(.*?)<\/a>/s', $html, $matches, PREG_SET_ORDER)) {
            return $results;
        }

        $snippets = [];
        preg_match_all('/<td[^>]+class="result-snippet"[^>]*>(.*?)<\/td>/s', $html, $snippetMatches);
        foreach ((array)($snippetMatches[1] ?? []) as $snippet) {
            $snippets[] = trim(html_entity_decode(strip_tags($snippet), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        foreach (array_slice($matches, 0, 5) as $index => $match) {
            $href = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
            if (preg_match('/uddg=([^&]+)/', $href, $udf)) {
                $href = rawurldecode($udf[1]);
            }
            $results[] = [
                'title' => trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'url' => $href,
                'snippet' => $snippets[$index] ?? '',
            ];
        }

        return $results;
    }
}
