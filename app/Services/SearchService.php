<?php

declare(strict_types=1);

namespace App\Services;

use App\Search\SearchProviderInterface;

/**
 * 検索プロバイダーの選択・実行と、検索結果の関連性評価・検証を行う。
 *
 * 設計方針:
 * - 検索リクエストの成功と、目的の情報取得の成功を区別する
 * - 関連性の低い結果はLLMへ渡さない
 * - 地域・日付の不一致や情報源間の数値矛盾はルールベースで検出し、警告として返す
 * - 外部コンテンツは常に信頼できないデータとして扱う
 */
final class SearchService
{
    /** 検索対象地域の抽出に使う都道府県（主要都市は町村市区パターンで拾う） */
    private const PREFECTURES = [
        '北海道', '青森', '岩手', '宮城', '秋田', '山形', '福島', '茨城', '栃木', '群馬', '埼玉', '千葉',
        '東京', '神奈川', '新潟', '富山', '石川', '福井', '山梨', '長野', '岐阜', '静岡', '愛知', '三重',
        '滋賀', '京都', '大阪', '兵庫', '奈良', '和歌山', '鳥取', '島根', '岡山', '広島', '山口',
        '徳島', '香川', '愛媛', '高知', '福岡', '佐賀', '長崎', '熊本', '大分', '宮崎', '鹿児島', '沖縄',
    ];

    /** 関連性判定の最低スコア。これ未満しか無ければ「有効な検索結果なし」 */
    private const RELEVANCE_THRESHOLD = 0.45;

    /**
     * @param array<string, SearchProviderInterface> $providers
     */
    public function __construct(
        private readonly array $providers,
        private readonly string $defaultProviderId = 'html',
        private readonly ?PageFetcher $fetcher = null
    ) {
    }

    /** @return array<string, array{id:string,label:string,available:bool,reason:string}> Settings表示用 */
    public function providerStatus(): array
    {
        $out = [];
        foreach ($this->providers as $id => $provider) {
            $out[$id] = [
                'id' => $id,
                'label' => $provider->label(),
                'available' => $provider->available(),
                'reason' => $provider->unavailableReason(),
            ];
        }

        return $out;
    }

    /**
     * 検索を実行する。既定プロバイダーが失敗した場合は利用可能な他プロバイダーへフォールバックする。
     *
     * @return array{results: array<int, array>, provider: string, errors: array<int, string>}
     * @throws \RuntimeException 全プロバイダー失敗時
     */
    public function search(string $query, int $maxResults = 5): array
    {
        $order = array_keys($this->providers);
        // 既定プロバイダーを先頭に
        if (in_array($this->defaultProviderId, $order, true)) {
            $order = array_merge([$this->defaultProviderId], array_diff($order, [$this->defaultProviderId]));
        }

        $errors = [];
        foreach ($order as $id) {
            $provider = $this->providers[$id];
            if (!$provider->available()) {
                $errors[] = $id . ': ' . $provider->unavailableReason();
                continue;
            }
            try {
                $results = $provider->search($query, $maxResults);

                return ['results' => $results, 'provider' => $id, 'errors' => $errors];
            } catch (\Throwable $e) {
                $errors[] = $id . ': ' . $e->getMessage();
            }
        }

        throw new \RuntimeException('すべての検索プロバイダーで失敗しました: ' . implode('; ', $errors));
    }

    /**
     * クエリとの関連性で結果を採点し、閾値未満を除外する。
     *
     * @return array{kept: array<int, array>, dropped: int, total: int}
     */
    public function assessRelevance(string $query, array $results): array
    {
        $bigrams = $this->bigrams($query);
        $latinTokens = $this->extractLatinTokens($query);
        $phrase = preg_replace('/\s+/', '', mb_strtolower($query));
        $mentionedUrls = [];
        if (preg_match_all('#https?://[^\s<>"\'）)]+#u', $query, $urlMatches)) {
            $mentionedUrls = array_map(fn (string $url) => rtrim($url, '/.,。)）'), $urlMatches[0]);
        }

        $kept = [];
        $dropped = 0;
        foreach ($results as $result) {
            $haystack = mb_strtolower((string)($result['title'] ?? '') . "\n" . (string)($result['snippet'] ?? ''));
            $haystackCompact = preg_replace('/\s+/', '', $haystack);

            // 日本語は分かち書きできないため、文字バイグラムの被覆率を主軸にする。
            // 厳格に採点し、質問と無関係な結果（地域名だけ一致する観光ページ等）を確実に除外する。
            $coverage = 0.0;
            if ($bigrams !== []) {
                $hits = 0;
                foreach ($bigrams as $bigram) {
                    if (str_contains((string)$haystackCompact, $bigram)) {
                        $hits++;
                    }
                }
                $coverage = $hits / count($bigrams);
            }
            $latinRatio = 0.0;
            if ($latinTokens !== []) {
                $latinHits = 0;
                foreach ($latinTokens as $token) {
                    if (str_contains($haystack, $token)) {
                        $latinHits++;
                    }
                }
                $latinRatio = $latinHits / count($latinTokens);
            }

            $score = max($coverage, $latinRatio);
            if ($phrase !== '' && mb_strlen($phrase) >= 4 && str_contains((string)$haystackCompact, (string)$phrase)) {
                $score = min(1.0, $score + 0.3);
            }

            // 地域指定があるクエリで地域言及が無い結果は減点し、言及があれば加点する
            $regions = $this->extractRegions($query);
            if ($regions !== []) {
                $regionHit = false;
                foreach ($regions as $region) {
                    foreach ($this->regionVariants($region) as $variant) {
                        if (str_contains($haystack, mb_strtolower($variant))) {
                            $regionHit = true;
                            break 2;
                        }
                    }
                }
                $score += $regionHit ? 0.1 : -0.2;
            }

            // URL指定タスクでは、完全一致した検索結果を本文類似度だけで落とさない
            $resultUrl = rtrim((string)($result['url'] ?? ''), '/.,。)）');
            if ($resultUrl !== '' && in_array($resultUrl, $mentionedUrls, true)) {
                $score = 1.0;
            }

            $result['relevance_score'] = round($score, 2);
            if ($score >= self::RELEVANCE_THRESHOLD) {
                $kept[] = $result;
            } else {
                $dropped++;
            }
        }

        usort($kept, fn (array $a, array $b) => $b['relevance_score'] <=> $a['relevance_score']);

        return ['kept' => $kept, 'dropped' => $dropped, 'total' => count($results)];
    }

    /** クエリの文字バイグラム（助詞・空白で分割してから生成）。日本語の関連性判定用。 */
    private function bigrams(string $query): array
    {
        $segments = preg_split('/[\s\x{3000}のはがをにへでもとや、。]/u', $query, -1, PREG_SPLIT_NO_EMPTY);
        $bigrams = [];
        foreach ($segments ?: [] as $segment) {
            $len = mb_strlen($segment);
            if ($len < 2) {
                if ($len === 1) {
                    $bigrams[] = $segment;
                }
                continue;
            }
            for ($i = 0; $i < $len - 1; $i++) {
                $bigrams[] = mb_substr($segment, $i, 2);
            }
        }

        return array_values(array_unique($bigrams));
    }

    /** 英数字トークン（2文字以上） */
    private function extractLatinTokens(string $query): array
    {
        preg_match_all('/[a-zA-Z0-9]{2,}/', mb_strtolower($query), $m);

        return array_values(array_unique($m[0]));
    }

    /**
     * 取得本文とクエリの整合性を検証する。
     *
     * @param array<int, array{url:string, text:string, title:string}> $pages
     * @return array{regions: array{targets: array<int,string>, matched: array<int,string>}|null,
     *               dates: array{expected: array<int,string>, found: bool}|null,
     *               contradictions: array<int, string>,
     *               warnings: array<int, string>}
     */
    public function verify(string $query, array $pages): array
    {
        $warnings = [];
        $verification = [
            'regions' => null,
            'dates' => null,
            'contradictions' => [],
            'warnings' => [],
        ];

        $allText = '';
        foreach ($pages as $page) {
            $allText .= "\n" . (string)($page['text'] ?? '');
        }

        // 地域の一致
        $regions = $this->extractRegions($query);
        if ($regions !== []) {
            $matched = [];
            foreach ($regions as $region) {
                foreach ($this->regionVariants($region) as $variant) {
                    if (str_contains($allText, $variant)) {
                        $matched[] = $region;
                        break;
                    }
                }
            }
            $verification['regions'] = ['targets' => $regions, 'matched' => array_values(array_unique($matched))];
            if ($matched === []) {
                $warnings[] = '対象地域（' . implode('・', $regions) . '）への言及が取得したページに見つかりませんでした。地域が一致しない可能性があります。';
            }
        }

        // 日付の一致
        $expectedDates = $this->expectedDates($query);
        if ($expectedDates !== []) {
            $foundAny = false;
            foreach ($expectedDates as $date) {
                foreach ($this->dateVariants($date) as $variant) {
                    if (str_contains($allText, $variant)) {
                        $foundAny = true;
                        break 2;
                    }
                }
            }
            $verification['dates'] = ['expected' => $expectedDates, 'found' => $foundAny];
            if (!$foundAny) {
                $warnings[] = '対象日付（' . implode('・', $expectedDates) . '）の表記がページに見つかりませんでした。日付が一致しない可能性があります。';
            }
        }

        // 情報源間の数値矛盾（同一単位の数値が大きく離れている場合に警告）
        $contradictions = $this->detectContradictions($pages);
        $verification['contradictions'] = $contradictions;
        foreach ($contradictions as $c) {
            $warnings[] = $c;
        }

        $verification['warnings'] = $warnings;

        return $verification;
    }

    /**
     * 関連性の高い結果のページ本文を取得する。失敗は理由つきで記録し例外は投げない。
     *
     * @return array<int, array{url:string, title:string, text:string, fetched_at:string, error:string|null}>
     */
    public function fetchPages(array $results, int $maxPages = 3): array
    {
        if ($this->fetcher === null) {
            return [];
        }
        $pages = [];
        foreach (array_slice($results, 0, max(1, $maxPages)) as $result) {
            $url = (string)($result['url'] ?? '');
            try {
                $page = $this->fetcher->fetch($url);
                $pages[] = [
                    'url' => (string)$page['final_url'],
                    'title' => (string)$page['title'],
                    'text' => (string)$page['text'],
                    'fetched_at' => (string)$page['fetched_at'],
                    'error' => null,
                ];
            } catch (\Throwable $e) {
                $pages[] = [
                    'url' => $url,
                    'title' => (string)($result['title'] ?? ''),
                    'text' => '',
                    'fetched_at' => date('Y-m-d H:i:s'),
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $pages;
    }

    /** クエリ中の地域名（都道府県 + 〜市/町/村/区）を抽出する */
    private function extractRegions(string $query): array
    {
        $regions = [];
        foreach (self::PREFECTURES as $pref) {
            if (str_contains($query, $pref)) {
                $regions[] = $pref;
            }
        }
        // 矢掛町・世田谷区などの市町村区（県名を含む場合は県境で切り詰める）
        if (preg_match_all('/[\\x{4E00}-\\x{9FFF}]{1,5}[市町村区]/u', $query, $m)) {
            foreach ($m[0] as $city) {
                $cut = -1;
                foreach (['都', '道', '府', '県'] as $boundary) {
                    $pos = mb_strrpos(mb_substr($city, 0, -1), $boundary);
                    if ($pos !== false) {
                        $cut = max($cut, $pos);
                    }
                }
                if ($cut >= 0) {
                    $city = mb_substr($city, $cut + 1);
                }
                if (mb_strlen($city) >= 2) {
                    $regions[] = $city;
                }
            }
        }

        return array_values(array_unique($regions));
    }

    /** 比較用の表記ゆれ（東京都/東京、矢掛町/矢掛） */
    private function regionVariants(string $region): array
    {
        $variants = [$region];
        $stripped = preg_replace('/(都|道|府|県|市|町|村|区)$/u', '', $region);
        if ($stripped !== $region && $stripped !== '') {
            $variants[] = $stripped;
        }

        return $variants;
    }

    /** クエリ中の相対/絶対日付をY-m-dへ正規化する */
    private function expectedDates(string $query): array
    {
        $dates = [];
        if (str_contains($query, '明後日')) {
            $dates[] = date('Y-m-d', strtotime('+2 days'));
        } elseif (str_contains($query, '明日')) {
            $dates[] = date('Y-m-d', strtotime('+1 day'));
        }
        if (str_contains($query, '今日') || str_contains($query, '本日')) {
            $dates[] = date('Y-m-d');
        }
        if (str_contains($query, '昨日')) {
            $dates[] = date('Y-m-d', strtotime('-1 day'));
        }
        // 明示的な日付: 2026-01-02 / 1月2日
        if (preg_match('/(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})/', $query, $m)) {
            $dates[] = sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);
        }
        if (preg_match('/(\d{1,2})月(\d{1,2})日/', $query, $m)) {
            $dates[] = sprintf('%04d-%02d-%02d', (int)date('Y'), (int)$m[1], (int)$m[2]);
        }

        return array_values(array_unique($dates));
    }

    /** 日付の代表的な表記バリエーション */
    private function dateVariants(string $ymd): array
    {
        $ts = strtotime($ymd);
        if ($ts === false) {
            return [$ymd];
        }

        return [
            $ymd,
            date('Y/m/d', $ts),
            date('n月j日', $ts),
            date('m/d', $ts),
        ];
    }

    /**
     * 情報源間の数値矛盾を検出する軽量ヒューリスティック。
     * 同一単位の数値が情報源ごとに大きく異なる場合のみ警告する（同一ソース内のばらつきは無視）。
     * shortcut: 文脈を見ない素朴な比較なので誤検出があり得る。警告用途に限定し遮断には使わない。
     */
    private function detectContradictions(array $pages): array
    {
        $units = [
            ['pattern' => '/(-?\d+(?:\.\d+)?)\s*(?:℃|°C|度)/u', 'label' => '気温', 'threshold' => 5.0, 'unit' => '℃'],
            ['pattern' => '/(-?\d+(?:\.\d+)?)\s*(?:mm|ミリ)/u', 'label' => '降水量', 'threshold' => 10.0, 'unit' => 'mm'],
        ];
        $warnings = [];

        foreach ($units as $unit) {
            $perSource = [];
            foreach ($pages as $page) {
                if (($page['error'] ?? null) !== null || ($page['text'] ?? '') === '') {
                    continue;
                }
                if (preg_match_all($unit['pattern'], (string)$page['text'], $m)) {
                    $values = array_map('floatval', $m[1]);
                    if ($values !== []) {
                        // 代表値として中央値を使う
                        sort($values);
                        $perSource[$page['url']] = $values[intdiv(count($values), 2)];
                    }
                }
            }
            if (count($perSource) >= 2) {
                $values = array_values($perSource);
                if (max($values) - min($values) > $unit['threshold']) {
                    $warnings[] = sprintf(
                        '情報源間で%sの数値が異なります（%s）。どちらが正しいか確認が必要です。',
                        $unit['label'],
                        implode(' / ', array_map(fn ($v) => $v . $unit['unit'], $values))
                    );
                }
            }
        }

        return $warnings;
    }
}
