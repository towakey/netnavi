<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Webページ本文の安全な取得。
 *
 * SSRF対策:
 * - http/httpsスキームのみ許可
 * - DNS解決した全IPがプライベート/予約/リンクローカル/メタデータ用でないことを検証
 * - 検証済みIPへ固定して接続するためDNSリバインディングを防ぐ
 * - リダイレクトは自前で辿り、各ホップで同じ検証を行う
 *
 * shortcut: IPv6専用サイトは非対応（IPv4のみ解決する）。必要になったらAAAA解決を追加。
 */
class PageFetcher
{
    private const MAX_REDIRECTS = 3;
    private const MAX_BYTES = 524288; // 512KB
    private const TEXT_LIMIT = 8000;
    private const TIMEOUT = 10;

    /** メタデータ等の明示的なブロック対象 */
    private const BLOCKED_HOSTS = ['localhost', 'metadata.google.internal'];

    /**
     * URLを取得し、本文テキストを抽出する。
     *
     * @return array{url:string, final_url:string, title:string, text:string, text_source:string, truncated:bool, fetched_at:string}
     * @throws \RuntimeException 取得失敗・拒否時
     */
    public function fetch(string $url): array
    {
        $result = $this->fetchBody($url);
        $extracted = $this->extractText($result['body']);
        $studioText = $this->fetchStudioSnapshotText($result['body'], $result['final_url']);
        if (mb_strlen($studioText) > mb_strlen((string)$extracted['text'])) {
            $extracted['text'] = mb_substr($studioText, 0, self::TEXT_LIMIT);
            $extracted['text_source'] = 'studio_snapshot';
            $extracted['truncated'] = mb_strlen($studioText) > self::TEXT_LIMIT;
        }
        $extracted['url'] = $url;
        $extracted['final_url'] = $result['final_url'];
        $extracted['fetched_at'] = date('Y-m-d H:i:s');

        return $extracted;
    }

    /** @return array{body:string, final_url:string} */
    private function fetchBody(string $url): array
    {
        $current = $url;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$host, $port, $pinnedIp] = $this->validateUrl($current);

            $result = $this->fetchOnce($current, $host, $port, $pinnedIp);
            if ($result['redirect'] === null) {
                return ['body' => $result['body'], 'final_url' => $current];
            }
            $current = $this->resolveRedirect($current, $result['redirect']);
        }

        throw new \RuntimeException('リダイレクト回数の上限を超えました。');
    }

    /**
     * URLを検証し、接続に使うIPを返す。
     * @return array{0:string, 1:int, 2:string} host, port, pinnedIp
     */
    public function validateUrl(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            throw new \RuntimeException('http/https以外のURLは取得できません。');
        }
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host === '' || str_contains($host, '%') || isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('不正なURLです。');
        }
        if (in_array($host, self::BLOCKED_HOSTS, true) || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            throw new \RuntimeException('内部アドレスへの接続は拒否されました。');
        }
        // IP直書きURLも同じ基準で検証する
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $this->assertPublicIp($host);

            return [$host, $this->portFor($parts), $host];
        }

        $ips = gethostbynamel($host);
        if ($ips === false || $ips === []) {
            throw new \RuntimeException('ホスト名を解決できませんでした。');
        }
        foreach ($ips as $ip) {
            $this->assertPublicIp($ip);
        }

        return [$host, $this->portFor($parts), (string)$ips[0]];
    }

    private function assertPublicIp(string $ip): void
    {
        // プライベート・予約レンジ（ループバック、リンクローカル、CGNAT等を含む）を拒否
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new \RuntimeException('プライベート/予約済みIPアドレスへの接続は拒否されました。');
        }
        // クラウドメタデータ等の明示ブロック（169.254.169.254はリンクローカルだが念のため明示）
        if (in_array($ip, ['169.254.169.254', '0.0.0.0'], true)) {
            throw new \RuntimeException('接続が拒否されました。');
        }
    }

    private function portFor(array $parts): int
    {
        if (isset($parts['port'])) {
            return (int)$parts['port'];
        }

        return strtolower((string)($parts['scheme'] ?? 'http')) === 'https' ? 443 : 80;
    }

    /** @return array{body:string, redirect:?string} */
    private function fetchOnce(string $url, string $host, int $port, string $pinnedIp): array
    {
        $ch = curl_init($url);
        // 検証済みIPへ固定して接続する（DNS再解決によるすり替え防止）
        $resolve = [$host . ':' . $port . ':' . $pinnedIp];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            CURLOPT_USERAGENT => 'NETNAVI-Agent/1.0 (+personal use)',
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => $resolve,
            CURLOPT_RANGE => '0-' . (self::MAX_BYTES - 1),
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        if (!is_string($raw)) {
            // MAXFILESIZE超過もここに来る。サイズ超過は致命的ではないので本文なし扱いとする
            throw new \RuntimeException('取得に失敗しました: ' . $error);
        }
        $headers = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);

        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            if (preg_match('/^location:\s*(\S+)/im', $headers, $m)) {
                return ['body' => '', 'redirect' => trim($m[1])];
            }
            throw new \RuntimeException('リダイレクト先を特定できませんでした。');
        }

        // 200またはRange指定への206を許可する
        if (!in_array($status, [200, 206], true) || $body === '') {
            throw new \RuntimeException('HTTP ' . $status . ' ' . $error);
        }

        return ['body' => $body, 'redirect' => null];
    }

    private function resolveRedirect(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        if ($parts === false) {
            throw new \RuntimeException('リダイレクト解決に失敗しました。');
        }
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $scheme . '://' . $host . $port . $location;
        }
        $path = (string)($parts['path'] ?? '/');
        $dir = preg_replace('#/[^/]*$#', '/', $path);

        return $scheme . '://' . $host . $port . $dir . $location;
    }

    /** Studio.Designでは初期HTMLが空でも、公開snapshot JSONに本文があるためそれを補助利用する */
    private function fetchStudioSnapshotText(string $html, string $pageUrl): string
    {
        $snapshotUrl = $this->studioSnapshotUrl($html, $pageUrl);
        if ($snapshotUrl === null) {
            return '';
        }

        try {
            $decoded = json_decode($this->fetchBody($snapshotUrl)['body'], true);
        } catch (\Throwable) {
            return '';
        }
        if (!is_array($decoded)) {
            return '';
        }

        $texts = [];
        $this->collectStudioText($decoded, $texts);

        return implode("\n", array_values(array_unique($texts)));
    }

    private function studioSnapshotUrl(string $html, string $pageUrl): ?string
    {
        if (!str_contains($html, 'window.__pinia') || !preg_match('/snapshot_path:"([^"]+)"/', $html, $snapshotMatch)) {
            return null;
        }
        $snapshotPath = $this->decodeStudioString($snapshotMatch[1]);
        $snapshotParts = parse_url($snapshotPath);
        if (!is_array($snapshotParts)
            || strtolower((string)($snapshotParts['scheme'] ?? '')) !== 'https'
            || strtolower((string)($snapshotParts['host'] ?? '')) !== 'storage.googleapis.com'
            || !str_starts_with((string)($snapshotParts['path'] ?? ''), '/studio-publish/')
        ) {
            return null;
        }

        $pagePath = trim(rawurldecode((string)parse_url($pageUrl, PHP_URL_PATH)), '/');
        if (!preg_match_all(
            '/id:"([^"]+)",type:"page",uuid:"([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})"/i',
            $html,
            $matches,
            PREG_SET_ORDER
        )) {
            return null;
        }
        foreach ($matches as $match) {
            if ($this->decodeStudioString($match[1]) === $pagePath) {
                return rtrim($snapshotPath, '/') . '/page-views/' . strtolower($match[2]) . '.json';
            }
        }

        return null;
    }

    private function decodeStudioString(string $value): string
    {
        return (string)preg_replace_callback(
            '/\\\\u([0-9a-fA-F]{4})/',
            fn (array $m) => html_entity_decode('&#x' . $m[1] . ';', ENT_QUOTES, 'UTF-8'),
            $value
        );
    }

    private function collectStudioText(mixed $node, array &$texts): void
    {
        if (!is_array($node)) {
            return;
        }
        // shortcut: display:noneのsubtreeは省く。モバイル専用要素も落ちるが、重複よりdesktop表示を優先する。必要ならviewport指定対応へ。
        $style = $node['style'] ?? null;
        if (is_array($style) && strtolower((string)($style['display'] ?? '')) === 'none') {
            return;
        }
        $content = $node['content'] ?? null;
        if (is_array($content) && ($content['type'] ?? null) === 'text' && is_string($content['data'] ?? null)) {
            $text = trim(html_entity_decode(strip_tags($content['data']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $text = trim((string)preg_replace('/\s+/u', ' ', $text));
            if ($text !== '') {
                $texts[] = $text;
            }
        }
        foreach ($node as $child) {
            $this->collectStudioText($child, $texts);
        }
    }

    /** HTMLから不要要素を除去し、本文テキストを抽出する */
    public function extractText(string $html): array
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . mb_substr($html, 0, self::MAX_BYTES));
        libxml_use_internal_errors($previous);

        $title = '';
        foreach ($doc->getElementsByTagName('title') as $node) {
            $title = trim((string)$node->textContent);
            break;
        }

        $xpath = new \DOMXPath($doc);
        $description = '';
        foreach (['//meta[translate(@name, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")="description"]/@content', '//meta[@property="og:description"]/@content'] as $query) {
            $nodes = $xpath->query($query);
            if ($nodes !== false && $nodes->length > 0) {
                $description = trim((string)$nodes->item(0)->textContent);
                break;
            }
        }

        // 本文と無関係な要素を除去
        foreach (['script', 'style', 'noscript', 'nav', 'header', 'footer', 'form', 'aside', 'iframe', 'svg', 'button'] as $tag) {
            $nodes = $xpath->query('//' . $tag);
            if ($nodes === false) {
                continue;
            }
            $remove = [];
            foreach ($nodes as $node) {
                $remove[] = $node;
            }
            foreach ($remove as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $body = $doc->getElementsByTagName('body')->item(0);
        $text = $body !== null ? (string)$body->textContent : (string)$doc->textContent;
        // 空白を正規化して読みやすくする
        $text = preg_replace('/[ \t]+/', ' ', $text);
        $text = preg_replace('/\n\s*\n+/', "\n", (string)$text);
        $text = trim((string)$text);
        $textSource = 'html';
        if (mb_strlen($text) < 120 && $description !== '') {
            $text = trim(($text === '' ? '' : $text . "\n") . $description);
            $textSource = 'meta_description';
        }

        return [
            'title' => mb_substr($title, 0, 200),
            'text' => mb_substr($text, 0, self::TEXT_LIMIT),
            'text_source' => $textSource,
            'truncated' => mb_strlen($text) > self::TEXT_LIMIT,
        ];
    }
}
