<?php

declare(strict_types=1);

namespace App\Search;

/**
 * APIキー不要のHTMLスクレイピング検索。DuckDuckGo lite → Bing の順にフォールバックする。
 * shortcut: 無料HTML検索はエンジン側の構造変更・IPブロックで壊れ得る。確実な運用には正式APIを使うこと。
 */
final class HtmlSearchProvider implements SearchProviderInterface
{
    public function id(): string
    {
        return 'html';
    }

    public function label(): string
    {
        return 'HTML検索（DuckDuckGo/Bing・キー不要）';
    }

    public function available(): bool
    {
        return true;
    }

    public function unavailableReason(): string
    {
        return '';
    }

    public function search(string $query, int $maxResults = 5): array
    {
        $errors = [];
        foreach (['duckduckgo', 'bing'] as $engine) {
            try {
                $html = $this->fetch($engine, $query);
                $results = $this->parse($engine, $html, $maxResults);
                if ($results === null) {
                    $errors[] = $engine . ': 応答を解析できませんでした';
                    continue;
                }

                return $results;
            } catch (\RuntimeException $e) {
                $errors[] = $engine . ': ' . $e->getMessage();
            }
        }

        throw new \RuntimeException('すべての検索エンジンで失敗しました: ' . implode('; ', $errors));
    }

    private function fetch(string $engine, string $query): string
    {
        $url = $engine === 'bing'
            ? 'https://www.bing.com/search?q=' . rawurlencode($query)
            : 'https://lite.duckduckgo.com/lite/?q=' . rawurlencode($query);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36',
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $html = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($html === false || $status >= 400 || $html === '') {
            throw new \RuntimeException('HTTP ' . $status . ' ' . $error);
        }

        return (string)$html;
    }

    /** @return array<int, array>|null 解析不能ならnull */
    private function parse(string $engine, string $html, int $maxResults): ?array
    {
        if (str_contains($html, 'anomaly') && !str_contains($html, 'result-link')) {
            return null;
        }

        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);

        return $engine === 'bing' ? $this->parseBing($xpath, $html, $maxResults) : $this->parseDuckDuckGo($xpath, $html, $maxResults);
    }

    private function parseDuckDuckGo(\DOMXPath $xpath, string $html, int $maxResults): ?array
    {
        $noResults = str_contains($html, 'No results');

        $links = [];
        foreach ($xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " result-link ")]') ?: [] as $anchor) {
            if (!$anchor instanceof \DOMElement) {
                continue;
            }
            $href = html_entity_decode($anchor->getAttribute('href'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('/uddg=([^&]+)/', $href, $udf)) {
                $href = rawurldecode($udf[1]);
            }
            if (!preg_match('#^https?://#i', $href)) {
                continue;
            }
            $links[] = ['title' => trim((string)$anchor->textContent), 'url' => $href];
        }

        $snippets = [];
        foreach ($xpath->query('//td[contains(concat(" ", normalize-space(@class), " "), " result-snippet ")]') ?: [] as $cell) {
            $snippets[] = trim((string)$cell->textContent);
        }

        if ($links === []) {
            return $noResults ? [] : null;
        }

        $results = [];
        foreach (array_slice($links, 0, $maxResults) as $index => $link) {
            $results[] = [
                'title' => $link['title'],
                'url' => $link['url'],
                'snippet' => $snippets[$index] ?? '',
            ];
        }

        return $results;
    }

    private function parseBing(\DOMXPath $xpath, string $html, int $maxResults): ?array
    {
        $noResults = str_contains($html, 'There are no results');

        $items = $xpath->query('//li[contains(concat(" ", normalize-space(@class), " "), " b_algo ")]');
        if ($items === false || $items->length === 0) {
            return $noResults ? [] : null;
        }

        $results = [];
        foreach ($items as $item) {
            $anchor = $xpath->query('.//h2/a', $item)->item(0);
            if (!$anchor instanceof \DOMElement) {
                continue;
            }
            $url = $this->decodeBingUrl($anchor->getAttribute('href'));
            if (!preg_match('#^https?://#i', $url)) {
                continue;
            }
            $captionNode = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " b_caption ")]//p', $item)->item(0);
            $results[] = [
                'title' => trim((string)$anchor->textContent),
                'url' => $url,
                'snippet' => $captionNode !== null ? trim((string)$captionNode->textContent) : '',
            ];
            if (count($results) >= $maxResults) {
                break;
            }
        }

        return $results === [] ? ($noResults ? [] : null) : $results;
    }

    // Bingの ck/a リダイレクトはuパラメータに "a1"+base64url で実URLを持つ。デコード失敗時は元のURLを返す。
    private function decodeBingUrl(string $url): string
    {
        if (!str_contains($url, 'bing.com/ck/a') || !preg_match('/[?&]u=([^&]+)/', $url, $m)) {
            return $url;
        }
        $encoded = rawurldecode($m[1]);
        if (!str_starts_with($encoded, 'a1')) {
            return $url;
        }
        $decoded = base64_decode(strtr(substr($encoded, 2), '-_', '+/'), true);

        return is_string($decoded) && preg_match('#^https?://#i', $decoded) ? $decoded : $url;
    }
}
