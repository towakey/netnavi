<?php

declare(strict_types=1);

namespace App\MCP;

/**
 * MCP（Model Context Protocol）Streamable HTTP トランスポートの最小クライアント。
 * JSON-RPC 2.0 over HTTP POST。SSE形式の応答にも対応する。
 */
final class McpClient
{
    private const PROTOCOL_VERSION = '2024-11-05';

    /** @var callable(string, array, string): array{status:int, body:string, headers:array<string,string>} */
    private readonly mixed $transport;
    private ?string $sessionId = null;
    private int $nextId = 1;

    /**
     * @param callable|null $transport テスト差し替え用。function(url, headers, body): ['status'=>int,'body'=>string,'headers'=>array]
     */
    public function __construct(
        private readonly string $endpoint,
        private readonly ?string $bearerToken = null,
        ?callable $transport = null
    ) {
        if (!preg_match('#^https?://#i', $endpoint)) {
            throw new \InvalidArgumentException('MCPエンドポイントはhttp(s) URLで指定してください。');
        }
        if (strlen($endpoint) > 500) {
            throw new \InvalidArgumentException('MCPエンドポイントが長すぎます。');
        }
        $this->transport = $transport ?? self::curlTransport(...);
    }

    public function initialize(): array
    {
        $result = $this->rpc('initialize', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'netnavi', 'version' => '1.0'],
        ]);

        // initialized通知は応答不要。失敗しても致命的ではないため無視する。
        try {
            $this->notify('notifications/initialized');
        } catch (\Throwable) {
        }

        return is_array($result) ? $result : [];
    }

    public function listTools(): array
    {
        $result = $this->rpc('tools/list', new \stdClass());
        $tools = is_array($result) && is_array($result['tools'] ?? null) ? $result['tools'] : [];

        return array_values(array_filter($tools, 'is_array'));
    }

    public function callTool(string $name, array $arguments): array
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object)$arguments]);

        return is_array($result) ? $result : ['result' => $result];
    }

    private function notify(string $method): void
    {
        $payload = json_encode(['jsonrpc' => '2.0', 'method' => $method], JSON_UNESCAPED_UNICODE);
        $this->send($payload === false ? '{}' : $payload, null);
    }

    private function rpc(string $method, mixed $params): mixed
    {
        $id = $this->nextId++;
        $payload = json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ], JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            throw new \RuntimeException('MCPリクエストをJSON化できませんでした。');
        }

        $body = $this->send($payload, $id);
        $response = $this->decodeResponse($body, $id);
        if (isset($response['error'])) {
            $error = is_array($response['error']) ? (string)($response['error']['message'] ?? 'unknown') : (string)$response['error'];
            throw new \RuntimeException('MCPエラー: ' . $error);
        }

        return $response['result'] ?? null;
    }

    private function send(string $payload, ?int $expectId): string
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ];
        if ($this->bearerToken !== null && $this->bearerToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->bearerToken;
        }
        if ($this->sessionId !== null) {
            $headers['Mcp-Session-Id'] = $this->sessionId;
        }

        $response = ($this->transport)($this->endpoint, $headers, $payload);
        $responseHeaders = array_change_key_case($response['headers'] ?? [], CASE_LOWER);
        if (isset($responseHeaders['mcp-session-id'])) {
            $this->sessionId = (string)$responseHeaders['mcp-session-id'];
        }

        if ($response['status'] === 202 || $response['status'] === 204) {
            return '';
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new \RuntimeException('MCPサーバーへの接続に失敗しました (HTTP ' . $response['status'] . ')。');
        }

        return $response['body'];
    }

    private function decodeResponse(string $body, int $id): array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            throw new \RuntimeException('MCPサーバーから応答がありませんでした。');
        }

        if (str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        // SSE形式: data:行を連結してJSON-RPC応答を探す
        $data = '';
        foreach (preg_split('/\r?\n/', $trimmed) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) {
                $data .= trim(substr($line, 5));
            }
        }
        if ($data !== '') {
            foreach (preg_split('/(?<=})\s*(?={)/', $data) ?: [$data] as $chunk) {
                $decoded = json_decode($chunk, true);
                if (is_array($decoded) && (int)($decoded['id'] ?? -1) === $id) {
                    return $decoded;
                }
            }
            $decoded = json_decode($data, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        throw new \RuntimeException('MCP応答をJSON-RPCとして解釈できませんでした。');
    }

    /** @return array{status:int, body:string, headers:array<string,string>} */
    private static function curlTransport(string $url, array $headers, string $body): array
    {
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $parts = explode(':', trim($line), 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $length;
            },
        ]);
        $responseBody = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($responseBody === false) {
            throw new \RuntimeException('MCPサーバーへの接続に失敗しました: ' . $error);
        }

        return ['status' => $status, 'body' => (string)$responseBody, 'headers' => $responseHeaders];
    }
}
