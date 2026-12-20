<?php

declare(strict_types=1);

namespace App\Tools;

/**
 * Open-Meteo（無料・APIキー不要）で天気予報を取得する。
 * 地名解決はNominatim（OpenStreetMap）を使う。Open-Meteoのジオコーダは漢字地名に弱いため。
 */
final class WeatherTool implements ToolInterface
{
    private const USER_AGENT = 'NETNAVI-Agent/1.0 (+personal use; weather tool)';

    /** @var callable(string): array{status:int, body:string} */
    private $httpGet;

    /** @param callable(string): array{status:int, body:string}|null $httpGet テスト用シーム */
    public function __construct(
        ?callable $httpGet = null,
        private readonly ?string $cacheFile = null,
    ) {
        $this->httpGet = $httpGet ?? fn (string $url): array => self::curlGet($url);
    }

    public function key(): string
    {
        return 'weather_forecast';
    }

    public function name(): string
    {
        return '天気予報の取得';
    }

    public function description(): string
    {
        return '指定した場所の天気予報（今日から7日間・最高/最低気温・降水確率）と現在の天気を取得します。'
            . '天気・気温・降水に関する質問にはWeb検索ではなく必ずこのツールを使ってください。'
            . '場所は日本語の地名（例: 東京、新宿区、矢掛町）や外国の都市名で指定できます。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'location' => ['type' => 'string', 'description' => '地名・都市名（例: 東京都新宿区、大阪、矢掛町）', 'maxLength' => 100],
            ],
            'required' => ['location'],
        ];
    }

    public function permissionLevel(): string
    {
        return 'safe';
    }

    public function dangerous(): bool
    {
        return false;
    }

    public function execute(array $input, int $userId): array
    {
        $location = trim((string)($input['location'] ?? ''));
        if ($location === '') {
            throw new \InvalidArgumentException('locationは必須です。');
        }

        $geo = $this->geocode($location);
        if ($geo === null) {
            return [
                'found' => false,
                'location_query' => $location,
                'message' => '地点が見つかりませんでした。別の表記（市区町村名だけ、都道府県名を付ける等）で試してください。',
            ];
        }

        $forecast = $this->forecast((float)$geo['lat'], (float)$geo['lon']);

        $daily = [];
        $times = $forecast['daily']['time'] ?? [];
        foreach ($times as $i => $date) {
            $daily[] = [
                'date' => $date,
                'weather' => self::weatherLabel((int)($forecast['daily']['weathercode'][$i] ?? -1)),
                'temp_max' => $forecast['daily']['temperature_2m_max'][$i] ?? null,
                'temp_min' => $forecast['daily']['temperature_2m_min'][$i] ?? null,
                'precipitation_probability' => $forecast['daily']['precipitation_probability_max'][$i] ?? null,
            ];
        }

        $current = $forecast['current_weather'] ?? [];

        return [
            'found' => true,
            'location_query' => $location,
            'resolved_location' => $geo['display_name'],
            'latitude' => (float)$geo['lat'],
            'longitude' => (float)$geo['lon'],
            'timezone' => $forecast['timezone'] ?? null,
            'current' => $current !== [] ? [
                'temperature' => $current['temperature'] ?? null,
                'weather' => self::weatherLabel((int)($current['weathercode'] ?? -1)),
                'wind_speed' => $current['windspeed'] ?? null,
                'observed_at' => $current['time'] ?? null,
            ] : null,
            'daily' => $daily,
            'source' => 'Open-Meteo (forecast) / OpenStreetMap Nominatim (geocoding)',
        ];
    }

    /** @return array{lat:string, lon:string, display_name:string}|null */
    private function geocode(string $location): ?array
    {
        $cacheFile = $this->cacheFile
            ?? (defined('STORAGE_PATH') ? STORAGE_PATH : sys_get_temp_dir()) . '/cache/geocode-cache.json';
        $cache = is_file($cacheFile) ? (json_decode((string)file_get_contents($cacheFile), true) ?: []) : [];
        $cacheKey = mb_strtolower($location);
        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $url = 'https://nominatim.openstreetmap.org/search?format=json&limit=1&q=' . urlencode($location);
        $res = ($this->httpGet)($url);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('地名検索サービスへの接続に失敗しました（HTTP ' . $res['status'] . '）。');
        }
        $rows = json_decode($res['body'], true);
        if (!is_array($rows) || $rows === []) {
            return null;
        }
        $hit = [
            'lat' => (string)$rows[0]['lat'],
            'lon' => (string)$rows[0]['lon'],
            'display_name' => mb_strimwidth((string)$rows[0]['display_name'], 0, 120),
        ];

        $cache[$cacheKey] = $hit;
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        // Nominatimの利用ポリシーは結果のキャッシュを推奨している。個人用なので無期限で保持する。
        file_put_contents($cacheFile, json_encode($cache, JSON_UNESCAPED_UNICODE));

        return $hit;
    }

    /** @return array<string, mixed> */
    private function forecast(float $lat, float $lon): array
    {
        $url = 'https://api.open-meteo.com/v1/forecast?latitude=' . $lat . '&longitude=' . $lon
            . '&current_weather=true'
            . '&daily=weathercode,temperature_2m_max,temperature_2m_min,precipitation_probability_max'
            . '&timezone=auto&forecast_days=7';
        $res = ($this->httpGet)($url);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('天気予報サービスへの接続に失敗しました（HTTP ' . $res['status'] . '）。');
        }
        $data = json_decode($res['body'], true);
        if (!is_array($data) || !isset($data['daily'])) {
            throw new \RuntimeException('天気予報サービスから不正な応答が返りました。');
        }

        return $data;
    }

    private static function weatherLabel(int $code): string
    {
        return match (true) {
            $code === 0 => '快晴',
            $code === 1 => '晴れ',
            $code === 2 => '薄曇り',
            $code === 3 => '曇り',
            $code === 45 || $code === 48 => '霧',
            $code >= 51 && $code <= 57 => '霧雨',
            $code >= 61 && $code <= 67 => '雨',
            $code >= 71 && $code <= 77 => '雪',
            $code >= 80 && $code <= 82 => 'にわか雨',
            $code === 85 || $code === 86 => 'にわか雪',
            $code === 95 => '雷雨',
            $code === 96 || $code === 99 => '雷雨（雹）',
            default => '不明',
        };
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
            throw new \RuntimeException('外部サービスへの接続に失敗しました: ' . $error);
        }
        curl_close($ch);

        return ['status' => $status, 'body' => (string)$body];
    }
}
