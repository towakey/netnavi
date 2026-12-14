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

    public function __construct(array $config)
    {
        $this->apiKey = trim((string)($config['api_key'] ?? ''));
        $this->baseUrl = rtrim((string)($config['base_url'] ?? 'https://openrouter.ai/api/v1'), '/');
        $this->timeoutSeconds = max(5, (int)($config['timeout_seconds'] ?? 90));
        $this->connectTimeoutSeconds = max(2, (int)($config['connect_timeout_seconds'] ?? 10));
        $this->referer = trim((string)($config['referer'] ?? ''));
        $this->appName = trim((string)($config['app_name'] ?? 'NETNAVI'));
    }

    public function complete(array $messages, string $model, array $options = []): array
    {
        $payload = array_merge([
            'model' => $model,
            'messages' => $messages,
        ], $options);

        $response = $this->request('/chat/completions', $payload);
        $choice = $response['choices'][0] ?? [];
        $content = self::contentToString($choice['message']['content'] ?? '');

        return [
            'content' => $content,
            'usage' => is_array($response['usage'] ?? null) ? $response['usage'] : [],
            'model' => (string)($response['model'] ?? $model),
            'id' => isset($response['id']) ? (string)$response['id'] : null,
            'raw' => $response,
        ];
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
            throw new OpenRouterException('OpenRouterへの接続に失敗しました: ' . $curlError);
        }
        if ($status < 200 || $status >= 300) {
            throw new OpenRouterException('OpenRouter APIエラー (HTTP ' . $status . '): ' . $this->summarizeErrorBody($raw));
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

    private function request(string $path, array $payload): array
    {
        $this->assertConfigured();

        $ch = $this->curlFor($path, $payload);
        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false) {
            throw new OpenRouterException('OpenRouterへの接続に失敗しました: ' . $curlError);
        }

        $decoded = json_decode((string)$body, true);
        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) && isset($decoded['error'])
                ? self::errorMessage($decoded['error'])
                : mb_substr((string)$body, 0, 500);
            throw new OpenRouterException('OpenRouter APIエラー (HTTP ' . $status . '): ' . $message);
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
