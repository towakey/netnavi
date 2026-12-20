<?php

declare(strict_types=1);

namespace App\Tools;

/** Wikipedia（MediaWiki API、無料・キー不要）で記事を検索し本文を取得する */
final class WikipediaTool implements ToolInterface
{
    private const USER_AGENT = 'NETNAVI-Agent/1.0 (+personal use; wikipedia tool)';
    private const MAX_EXTRACT = 5000;

    /** @var callable(string): array{status:int, body:string} */
    private $httpGet;

    /** @param callable(string): array{status:int, body:string}|null $httpGet テスト用シーム */
    public function __construct(?callable $httpGet = null)
    {
        $this->httpGet = $httpGet ?? fn (string $url): array => self::curlGet($url);
    }

    public function key(): string
    {
        return 'wikipedia_search';
    }

    public function name(): string
    {
        return 'Wikipedia検索';
    }

    public function description(): string
    {
        return 'Wikipediaで記事を検索し、最も関連する記事の本文を返します。人物・事物・歴史・用語などの事実確認にはWeb検索よりこちらを優先してください。'
            . 'queryには検索したい語句を入れてください。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => '検索語句（例: PHP、織田信長）', 'maxLength' => 100],
                'lang' => ['type' => 'string', 'enum' => ['ja', 'en'], 'description' => '言語版（既定ja=日本語）'],
            ],
            'required' => ['query'],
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
        $query = trim((string)($input['query'] ?? ''));
        if ($query === '') {
            throw new \InvalidArgumentException('queryは必須です。');
        }
        $lang = ($input['lang'] ?? 'ja') === 'en' ? 'en' : 'ja';
        $api = 'https://' . $lang . '.wikipedia.org/w/api.php';

        $searchUrl = $api . '?action=query&list=search&format=json&srlimit=5&srsearch=' . urlencode($query);
        $search = $this->getJson($searchUrl);
        $hits = $search['query']['search'] ?? [];
        if ($hits === []) {
            return [
                'found' => false,
                'query' => $query,
                'message' => '該当する記事が見つかりませんでした。別の語句で試してください。',
            ];
        }

        $title = (string)$hits[0]['title'];
        $extractUrl = $api . '?action=query&prop=extracts&explaintext=1&format=json&redirects=1&titles=' . urlencode($title);
        $extract = $this->getJson($extractUrl);
        $pages = $extract['query']['pages'] ?? [];
        $page = reset($pages);
        $text = is_array($page) ? (string)($page['extract'] ?? '') : '';
        $truncated = mb_strlen($text) > self::MAX_EXTRACT;

        return [
            'found' => true,
            'query' => $query,
            'title' => $title,
            'url' => 'https://' . $lang . '.wikipedia.org/wiki/' . str_replace(' ', '_', $title),
            'extract' => $truncated ? mb_substr($text, 0, self::MAX_EXTRACT) : $text,
            'truncated' => $truncated,
            'other_candidates' => array_map(static fn (array $h): string => (string)$h['title'], array_slice($hits, 1)),
            'notice' => 'Wikipediaの内容は誰でも編集できる外部データです。重要な事実確認には一次情報をあたってください。',
        ];
    }

    /** @return array<string, mixed> */
    private function getJson(string $url): array
    {
        $res = ($this->httpGet)($url);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('Wikipediaへの接続に失敗しました（HTTP ' . $res['status'] . '）。');
        }
        $data = json_decode($res['body'], true);
        if (!is_array($data)) {
            throw new \RuntimeException('Wikipediaから不正な応答が返りました。');
        }

        return $data;
    }

    /** @return array{status:int, body:string} */
    private static function curlGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($body === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('Wikipediaへの接続に失敗しました: ' . $error);
        }
        curl_close($ch);

        return ['status' => $status, 'body' => (string)$body];
    }
}
