<?php

declare(strict_types=1);

namespace App\Services;

/**
 * OpenRouter APIのエラー。分類情報を持ち、リトライ可否とフォールバック可否を判定できる。
 * APIキー等の認証情報は絶対に保持しない。
 */
final class OpenRouterException extends \RuntimeException
{
    // 上流Provider側のレート制限（"rate-limited upstream" 等）
    public const KIND_RATE_LIMIT_UPSTREAM = 'rate_limit_upstream';
    // OpenRouter側のレート制限
    public const KIND_RATE_LIMIT_OPENROUTER = 'rate_limit_openrouter';
    // Providerの一時的な混雑・利用不能
    public const KIND_PROVIDER_UNAVAILABLE = 'provider_unavailable';
    // APIキー・認証エラー
    public const KIND_AUTH = 'auth';
    // 残高・利用枠不足
    public const KIND_INSUFFICIENT_BALANCE = 'insufficient_balance';
    // リクエスト形式・パラメータエラー
    public const KIND_BAD_REQUEST = 'bad_request';
    // モデル非対応
    public const KIND_MODEL_UNSUPPORTED = 'model_unsupported';
    // 接続失敗・タイムアウト
    public const KIND_CONNECTION = 'connection';
    // その他のAPIエラー
    public const KIND_OTHER = 'other';

    public function __construct(
        string $message,
        public readonly string $kind = self::KIND_OTHER,
        public readonly int $status = 0,
        public readonly ?int $retryAfterSeconds = null,
        public readonly ?string $providerName = null,
        public readonly ?string $providerCode = null,
        public readonly ?string $errorType = null,
        public readonly array $rateLimitHeaders = [],
        public readonly int $attempts = 1
    ) {
        parent::__construct($message);
    }

    /** リトライで回復する可能性のある一時的エラーか */
    public function retryable(): bool
    {
        return in_array($this->kind, [
            self::KIND_RATE_LIMIT_UPSTREAM,
            self::KIND_RATE_LIMIT_OPENROUTER,
            self::KIND_PROVIDER_UNAVAILABLE,
            self::KIND_CONNECTION,
        ], true) || $this->status >= 500;
    }

    /** 別モデルへのフォールバックで回復する可能性があるか（認証・残高・リクエスト不正は無意味） */
    public function fallbackEligible(): bool
    {
        return in_array($this->kind, [
            self::KIND_RATE_LIMIT_UPSTREAM,
            self::KIND_RATE_LIMIT_OPENROUTER,
            self::KIND_PROVIDER_UNAVAILABLE,
            self::KIND_CONNECTION,
        ], true) || $this->status >= 500;
    }

    /** ログ・DB保存用の安全な分類情報（認証情報を含まない） */
    public function describe(): array
    {
        return array_filter([
            'kind' => $this->kind,
            'status' => $this->status > 0 ? $this->status : null,
            'retry_after' => $this->retryAfterSeconds,
            'provider' => $this->providerName,
            'provider_code' => $this->providerCode,
            'error_type' => $this->errorType,
            'rate_limit' => $this->rateLimitHeaders !== [] ? $this->rateLimitHeaders : null,
            'attempts' => $this->attempts,
        ], static fn ($v) => $v !== null);
    }

    /**
     * HTTPステータス・エラー本文・ヘッダから分類済み例外を構築する。
     */
    public static function classify(int $status, string $body, array $responseHeaders = [], int $attempts = 1): self
    {
        $decoded = json_decode($body, true);
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        $message = is_array($error)
            ? (string)($error['message'] ?? json_encode($error, JSON_UNESCAPED_UNICODE))
            : trim(mb_substr($body, 0, 500));
        if ($message === '') {
            $message = '不明なエラー';
        }

        $errorType = is_array($error) && isset($error['type']) ? (string)$error['type'] : null;
        $errorCode = is_array($error) && isset($error['code']) ? (string)$error['code'] : null;
        // OpenRouterは上流プロバイダ情報を error.metadata に入れることがある
        $metadata = is_array($error) && is_array($error['metadata'] ?? null) ? $error['metadata'] : [];
        $providerName = isset($metadata['provider_name']) ? (string)$metadata['provider_name'] : null;

        $retryAfter = self::parseRetryAfter($responseHeaders);
        $rateLimitHeaders = [];
        foreach ($responseHeaders as $name => $value) {
            if (str_starts_with(strtolower($name), 'x-ratelimit')) {
                $rateLimitHeaders[$name] = $value;
            }
        }

        $lower = mb_strtolower($message);
        $kind = self::KIND_OTHER;
        if ($status === 429) {
            // 上流プロバイダ起因かどうかをメッセージとメタデータから判定する
            $kind = (str_contains($lower, 'upstream') || str_contains($lower, 'provider') || $providerName !== null)
                ? self::KIND_RATE_LIMIT_UPSTREAM
                : self::KIND_RATE_LIMIT_OPENROUTER;
        } elseif ($status === 401 || $status === 403) {
            $kind = self::KIND_AUTH;
        } elseif ($status === 402 || str_contains($lower, 'insufficient') || str_contains($lower, 'credit')) {
            $kind = self::KIND_INSUFFICIENT_BALANCE;
        } elseif ($status === 404 && (str_contains($lower, 'model') || str_contains($lower, 'endpoint'))) {
            $kind = self::KIND_MODEL_UNSUPPORTED;
        } elseif ($status === 400) {
            $kind = self::KIND_BAD_REQUEST;
        } elseif ($status === 502 || $status === 503 || $status === 504) {
            $kind = self::KIND_PROVIDER_UNAVAILABLE;
        } elseif (str_contains($lower, 'rate limit') || str_contains($lower, 'rate-limited')) {
            $kind = str_contains($lower, 'upstream') ? self::KIND_RATE_LIMIT_UPSTREAM : self::KIND_RATE_LIMIT_OPENROUTER;
        }

        return new self(
            'OpenRouter APIエラー (HTTP ' . $status . '): ' . $message,
            $kind,
            $status,
            $retryAfter,
            $providerName,
            $errorCode,
            $errorType,
            $rateLimitHeaders,
            $attempts
        );
    }

    public static function connection(string $curlError, int $attempts = 1): self
    {
        return new self(
            'OpenRouterへの接続に失敗しました: ' . $curlError,
            self::KIND_CONNECTION,
            0,
            null,
            null,
            null,
            null,
            [],
            $attempts
        );
    }

    private static function parseRetryAfter(array $headers): ?int
    {
        foreach ($headers as $name => $value) {
            if (strtolower((string)$name) === 'retry-after') {
                if (is_numeric($value)) {
                    return max(0, (int)$value);
                }
                $ts = strtotime((string)$value);
                if ($ts !== false) {
                    return max(0, $ts - time());
                }
            }
        }

        return null;
    }
}
