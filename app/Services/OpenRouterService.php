<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\ChatModelInterface;

final class OpenRouterService implements ChatModelInterface
{
    private readonly string $apiKey;
    private readonly string $baseUrl;
    private readonly int $timeoutSeconds;
    private readonly int $connectTimeoutSeconds;
    private readonly string $referer;
    private readonly string $appName;
    private readonly int $maxAttempts;
    private readonly int $maxSleepSeconds;
    private readonly float $baseDelaySeconds;
    private readonly ?string $cacheDir;
    private readonly mixed $transport;
    private readonly mixed $sleepHook;

    public function __construct(array $config)
    {
        $this->apiKey = trim((string)($config['api_key'] ?? ''));
        $this->baseUrl = rtrim((string)($config['base_url'] ?? 'https://openrouter.ai/api/v1'), '/');
        $this->timeoutSeconds = max(5, (int)($config['timeout_seconds'] ?? 90));
        $this->connectTimeoutSeconds = max(2, (int)($config['connect_timeout_seconds'] ?? 10));
        $this->referer = trim((string)($config['referer'] ?? ''));
        $this->appName = trim((string)($config['app_name'] ?? 'NETNAVI'));
        $this->maxAttempts = max(1, min(5, (int)($config['max_attempts'] ?? 3)));
        $this->maxSleepSeconds = max(1, min(60, (int)($config['max_sleep_seconds'] ?? 15)));
        $this->baseDelaySeconds = max(0.5, (float)($config['base_delay_seconds'] ?? 2.0));
        $cacheDir = trim((string)($config['cache_dir'] ?? ''));
        $this->cacheDir = $cacheDir !== '' && is_dir($cacheDir) ? $cacheDir : null;
        // テスト用トランスポート。callable(payload, path): ['status'=>int,'body'=>string,'headers'=>array]
        $this->transport = is_callable($config['transport'] ?? null) ? $config['transport'] : null;
        $this->sleepHook = is_callable($config['sleep_hook'] ?? null) ? $config['sleep_hook'] : null;
    }

    /**
     * チャット補完。一時的エラーはリトライし、設定されていればフォールバックモデルへ切り替える。
     * $optionsの制御キー（_始まり）はAPIへ送らず動作制御に使う:
     *   _fallback_models: フォールバックモデルIDの配列
     *   _max_switches: モデル切り替えの最大回数（既定1）
     */
    public function complete(array $messages, string $model, array $options = []): array
    {
        [$control, $apiOptions] = $this->splitControlOptions($options);
        // on_eventフックはAPIへ送れない制御値だが、リトライ処理で参照するためapiOptions側へ移す
        if (isset($control['on_event'])) {
            $apiOptions['on_event'] = $control['on_event'];
        }

        // モデルチェーンを構築する。重複は除き、切り替え回数で打ち止めにする（無限切替は構造的に起きない）
        $maxSwitches = max(0, (int)($control['max_switches'] ?? 1));
        $chain = [$model];
        foreach ((array)($control['fallback_models'] ?? []) as $fallback) {
            $fallback = trim((string)$fallback);
            if ($fallback !== '' && !in_array($fallback, $chain, true)) {
                $chain[] = $fallback;
            }
        }
        $chain = array_slice($chain, 0, 1 + $maxSwitches);

        $totalRetries = 0;
        $lastError = null;
        foreach ($chain as $index => $candidate) {
            try {
                $result = $this->completeWithRetry($messages, $candidate, $apiOptions, $totalRetries);
                if ($index > 0) {
                    $result['fallback_used'] = true;
                    $result['requested_model'] = $model;
                }
                $result['retries'] = $totalRetries;

                return $result;
            } catch (OpenRouterException $e) {
                $lastError = $e;
                // 認証・残高・リクエスト不正など、モデルを変えても解決しないエラーは即座に失敗とする
                if (!$e->fallbackEligible()) {
                    throw $e;
                }
                $next = $chain[$index + 1] ?? null;
                if ($next !== null) {
                    $this->notify($apiOptions, [
                        'type' => 'model_switch',
                        'from' => $candidate,
                        'to' => $next,
                        'kind' => $e->kind,
                    ]);
                }
            }
        }

        throw $lastError ?? new OpenRouterException('OpenRouterリクエストに失敗しました。');
    }

    /** 単一モデルへのリトライ付きリクエスト。retryCountは参照で累計する。 */
    private function completeWithRetry(array $messages, string $model, array $apiOptions, int &$retryCount): array
    {
        $this->assertConfigured();
        $this->assertNotInCooldown($model);

        $payload = array_merge([
            'model' => $model,
            'messages' => $messages,
        ], $apiOptions);
        unset($payload['on_event']);

        $lastError = null;
        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            if ($attempt > 1) {
                $retryCount++;
            }
            try {
                $response = $this->withLock(fn (): array => $this->request('/chat/completions', $payload));
                $choice = $response['choices'][0] ?? [];
                $content = self::contentToString($choice['message']['content'] ?? '');

                return [
                    'content' => $content,
                    'usage' => is_array($response['usage'] ?? null) ? $response['usage'] : [],
                    'model' => (string)($response['model'] ?? $model),
                    'id' => isset($response['id']) ? (string)$response['id'] : null,
                    'raw' => $response,
                ];
            } catch (OpenRouterException $e) {
                $lastError = $e;
                if (!$e->retryable() || $attempt >= $this->maxAttempts) {
                    // レート制限はクールダウンを記録し、短時間の再突入を防ぐ
                    if (in_array($e->kind, [OpenRouterException::KIND_RATE_LIMIT_UPSTREAM, OpenRouterException::KIND_RATE_LIMIT_OPENROUTER], true)) {
                        $this->setCooldown($model, $e->retryAfterSeconds ?? 60);
                    }
                    throw $e;
                }
                $this->notify($apiOptions, [
                    'type' => 'retry',
                    'model' => $model,
                    'attempt' => $attempt + 1,
                    'kind' => $e->kind,
                    'wait_seconds' => $this->plannedWait($e, $attempt),
                ]);
                $this->sleepBeforeRetry($e, $attempt);
            }
        }

        throw $lastError ?? new OpenRouterException('OpenRouterリクエストに失敗しました。');
    }

    /** _始まりの制御キーを分離する（APIへは送らない） */
    private function splitControlOptions(array $options): array
    {
        $control = [];
        $api = [];
        foreach ($options as $key => $value) {
            if (str_starts_with((string)$key, '_')) {
                $control[substr((string)$key, 1)] = $value;
            } else {
                $api[$key] = $value;
            }
        }

        return [$control, $api];
    }

    /** _on_event制御オプションへ進行イベントを通知する */
    private function notify(array $apiOptions, array $event): void
    {
        $hook = $apiOptions['on_event'] ?? null;
        if (is_callable($hook)) {
            try {
                $hook($event);
            } catch (\Throwable) {
            }
        }
    }

    private function plannedWait(OpenRouterException $e, int $attempt): float
    {
        if ($e->retryAfterSeconds !== null && $e->retryAfterSeconds > 0) {
            return (float)min($e->retryAfterSeconds, $this->maxSleepSeconds);
        }

        return min($this->baseDelaySeconds * (2 ** ($attempt - 1)), (float)$this->maxSleepSeconds);
    }

    private function sleepBeforeRetry(OpenRouterException $e, int $attempt): void
    {
        // Retry-Afterを優先し、無ければ指数バックオフ。共用サーバーの実行時間制限を考慮して上限を設ける
        if ($e->retryAfterSeconds !== null && $e->retryAfterSeconds > 0) {
            $wait = min($e->retryAfterSeconds, $this->maxSleepSeconds);
        } else {
            $wait = min($this->baseDelaySeconds * (2 ** ($attempt - 1)) + random_int(0, 1000) / 1000, $this->maxSleepSeconds);
        }
        if ($this->sleepHook !== null) {
            ($this->sleepHook)($wait);

            return;
        }
        usleep((int)($wait * 1_000_000));
    }

    /** 同時リクエストを直列化する（無料モデルの並行呼び出し抑制）。最大10秒待つ。 */
    private function withLock(callable $fn): mixed
    {
        if ($this->cacheDir === null) {
            return $fn();
        }
        $fp = fopen($this->cacheDir . '/openrouter.lock', 'c');
        if ($fp === false) {
            return $fn();
        }
        $deadline = microtime(true) + 10.0;
        while (!flock($fp, LOCK_EX | LOCK_NB)) {
            if (microtime(true) > $deadline) {
                fclose($fp);
                throw OpenRouterException::connection('他のリクエストが実行中で待機時間を超えました。');
            }
            usleep(100_000);
        }
        try {
            return $fn();
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function assertNotInCooldown(string $model): void
    {
        $until = $this->cooldowns()[$model] ?? 0;
        if ($until > time()) {
            throw new OpenRouterException(
                'モデル ' . $model . ' はレート制限のクールダウン中です（' . ($until - time()) . '秒後に解除）。',
                OpenRouterException::KIND_RATE_LIMIT_OPENROUTER,
                429,
                $until - time()
            );
        }
    }

    private function setCooldown(string $model, int $seconds): void
    {
        if ($this->cacheDir === null) {
            return;
        }
        $cooldowns = $this->cooldowns();
        $cooldowns[$model] = time() + min(max(10, $seconds), 300);
        foreach ($cooldowns as $key => $until) {
            if ($until < time()) {
                unset($cooldowns[$key]);
            }
        }
        file_put_contents($this->cacheDir . '/rate_cooldowns.json', json_encode($cooldowns), LOCK_EX);
    }

    private function cooldowns(): array
    {
        if ($this->cacheDir === null) {
            return [];
        }
        $path = $this->cacheDir . '/rate_cooldowns.json';
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string)file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    public function stream(array $messages, string $model, callable $onDelta, array $options = []): array
    {
        $this->assertConfigured();

        $payload = array_merge([
            'model' => $model,
            'messages' => $messages,
            'stream' => true,
        ], $options);

        $buffer = '';
        $raw = '';
        $content = '';
        $usage = [];
        $responseModel = $model;
        $generationId = null;
        $streamError = null;

        $processLine = static function (string $line) use (&$content, &$usage, &$responseModel, &$generationId, &$streamError, $onDelta): void {
            $line = trim($line);
            if ($line === '' || !str_starts_with($line, 'data:')) {
                return;
            }

            $data = trim(substr($line, 5));
            if ($data === '' || $data === '[DONE]') {
                return;
            }

            $event = json_decode($data, true);
            if (!is_array($event)) {
                return;
            }

            if (isset($event['error'])) {
                $streamError = self::errorMessage($event['error']);
                return;
            }

            if (isset($event['model'])) {
                $responseModel = (string)$event['model'];
            }
            if (isset($event['id'])) {
                $generationId = (string)$event['id'];
            }
            if (isset($event['usage']) && is_array($event['usage'])) {
                $usage = $event['usage'];
            }

            $delta = $event['choices'][0]['delta']['content'] ?? '';
            $delta = self::contentToString($delta);
            if ($delta !== '') {
                $content .= $delta;
                $onDelta($delta);
            }
        };

        $ch = $this->curlFor('/chat/completions', $payload);
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($curl, string $chunk) use (&$buffer, &$raw, $processLine): int {
            $length = strlen($chunk);
            if (strlen($raw) < 4000) {
                $raw .= mb_substr($chunk, 0, 4000 - strlen($raw));
            }
            $buffer .= str_replace("\r\n", "\n", $chunk);

            while (($position = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $position);
                $buffer = substr($buffer, $position + 1);
                $processLine($line);
            }

            return $length;
        });

        $ok = curl_exec($ch);
        $curlError = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (trim($buffer) !== '') {
            foreach (explode("\n", $buffer) as $line) {
                $processLine($line);
            }
        }

        if ($ok === false) {
            throw OpenRouterException::connection($curlError);
        }
        if ($status < 200 || $status >= 300) {
            throw OpenRouterException::classify($status, $raw);
        }
        if ($streamError !== null) {
            throw new OpenRouterException('OpenRouterストリームエラー: ' . $streamError);
        }

        return [
            'content' => $content,
            'usage' => $usage,
            'model' => $responseModel,
            'id' => $generationId,
            'raw' => [],
        ];
    }

    public function listModels(): array
    {
        $headers = ['Accept: application/json'];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        if ($this->referer !== '') {
            $headers[] = 'HTTP-Referer: ' . $this->referer;
        }
        if ($this->appName !== '') {
            $headers[] = 'X-Title: ' . $this->appName;
        }

        $ch = curl_init($this->baseUrl . '/models');
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => min(20, $this->timeoutSeconds),
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false) {
            throw new OpenRouterException('OpenRouterモデル一覧への接続に失敗しました: ' . $curlError);
        }
        $decoded = json_decode((string)$body, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            throw new OpenRouterException('OpenRouterモデル一覧を取得できませんでした (HTTP ' . $status . ')。');
        }

        $models = [];
        foreach ((array)($decoded['data'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string)($row['id'] ?? ''));
            if ($id === '' || mb_strlen($id) > 200) {
                continue;
            }

            $pricing = is_array($row['pricing'] ?? null) ? $row['pricing'] : [];
            $rawInputCost = is_numeric($pricing['prompt'] ?? null) ? (float)$pricing['prompt'] : 0.0;
            $rawOutputCost = is_numeric($pricing['completion'] ?? null) ? (float)$pricing['completion'] : 0.0;
            $inputCost = round(max(0.0, $rawInputCost) * 1_000_000, 6);
            $outputCost = round(max(0.0, $rawOutputCost) * 1_000_000, 6);
            $hasDynamicCost = $rawInputCost < 0.0 || $rawOutputCost < 0.0;
            $name = trim((string)($row['name'] ?? ''));
            $supportedParams = is_array($row['supported_parameters'] ?? null) ? $row['supported_parameters'] : null;
            // supported_parametersが無いモデルは対応状況不明(null)として扱い、根拠なく決めつけない。
            $supportsTools = $supportedParams === null ? null : in_array('tools', $supportedParams, true);

            $models[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : $id,
                'description' => mb_substr(trim((string)($row['description'] ?? '')), 0, 240),
                'context_length' => is_numeric($row['context_length'] ?? null) ? (int)$row['context_length'] : null,
                'input_cost_per_1m' => $inputCost,
                'output_cost_per_1m' => $outputCost,
                'is_free' => !$hasDynamicCost && $inputCost == 0.0 && $outputCost == 0.0,
                'supports_tools' => $supportsTools,
            ];
        }

        usort($models, static fn (array $a, array $b): int => strnatcasecmp((string)$a['name'], (string)$b['name']));

        return $models;
    }

    private function request(string $path, array $payload): array
    {
        $this->assertConfigured();

        if ($this->transport !== null) {
            $result = ($this->transport)($payload, $path);
            $status = (int)($result['status'] ?? 0);
            $body = (string)($result['body'] ?? '');
            if ($status === 0) {
                throw OpenRouterException::connection($body !== '' ? $body : 'transport error');
            }
            $decoded = json_decode($body, true);
            if ($status < 200 || $status >= 300) {
                throw OpenRouterException::classify($status, $body, (array)($result['headers'] ?? []));
            }
            if (!is_array($decoded)) {
                throw new OpenRouterException('OpenRouter APIの応答をJSONとして解釈できませんでした。');
            }

            return $decoded;
        }

        $ch = $this->curlFor($path, $payload);
        $responseHeaders = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($curl, string $line) use (&$responseHeaders): int {
            $length = strlen($line);
            $parts = explode(':', trim($line), 2);
            if (count($parts) === 2) {
                $responseHeaders[trim($parts[0])] = trim($parts[1]);
            }

            return $length;
        });
        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false) {
            throw OpenRouterException::connection($curlError);
        }

        $decoded = json_decode((string)$body, true);
        if ($status < 200 || $status >= 300) {
            throw OpenRouterException::classify($status, (string)$body, $responseHeaders);
        }
        if (!is_array($decoded)) {
            throw new OpenRouterException('OpenRouter APIの応答をJSONとして解釈できませんでした。');
        }

        return $decoded;
    }

    /** @return resource|\CurlHandle */
    private function curlFor(string $path, array $payload)
    {
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if ($this->referer !== '') {
            $headers[] = 'HTTP-Referer: ' . $this->referer;
        }
        if ($this->appName !== '') {
            $headers[] = 'X-Title: ' . $this->appName;
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new OpenRouterException('OpenRouterリクエストをJSONへ変換できませんでした。');
        }

        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        return $ch;
    }

    private function assertConfigured(): void
    {
        if ($this->apiKey === '') {
            throw new OpenRouterException('OPENROUTER_API_KEY が設定されていません。config/env.php を確認してください。');
        }
    }

    private static function contentToString(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (!is_array($content)) {
            return '';
        }

        $text = '';
        foreach ($content as $part) {
            if (is_array($part) && isset($part['text'])) {
                $text .= (string)$part['text'];
            } elseif (is_string($part)) {
                $text .= $part;
            }
        }

        return $text;
    }

    private static function errorMessage(mixed $error): string
    {
        if (is_array($error)) {
            return (string)($error['message'] ?? json_encode($error, JSON_UNESCAPED_UNICODE));
        }

        return (string)$error;
    }

    private function summarizeErrorBody(string $body): string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded) && isset($decoded['error'])) {
            return self::errorMessage($decoded['error']);
        }

        return trim(mb_substr($body, 0, 500)) ?: '不明なエラー';
    }
}
