<?php

declare(strict_types=1);

namespace App\Services;

use App\MCP\McpClient;
use App\Repositories\McpServerRepository;
use App\Repositories\SystemSettingRepository;
use App\Repositories\ToolRepository;
use App\Tools\McpProxyTool;

final class McpService
{
    /** @var callable|null テスト用のクライアントファクトリ function(array $server, ?string $token): McpClient */
    private readonly mixed $clientFactory;

    public function __construct(
        private readonly McpServerRepository $servers,
        private readonly ToolRepository $tools,
        private readonly SystemSettingRepository $settings,
        private readonly SecretManager $secrets,
        ?callable $clientFactory = null,
        private readonly ?PermissionManager $permissions = null
    ) {
        $this->clientFactory = $clientFactory;
    }

    public function register(string $name, string $endpoint, string $authType, string $token): int
    {
        $name = trim($name);
        $endpoint = trim($endpoint);
        if ($name === '' || mb_strlen($name) > 80) {
            throw new \InvalidArgumentException('サーバー名は1〜80文字にしてください。');
        }
        if (!preg_match('#^https?://#i', $endpoint) || strlen($endpoint) > 500) {
            throw new \InvalidArgumentException('エンドポイントはhttp(s) URLで指定してください。');
        }
        if (!in_array($authType, ['none', 'bearer'], true)) {
            throw new \InvalidArgumentException('認証方式が不正です。');
        }
        if ($authType === 'bearer' && trim($token) === '') {
            throw new \InvalidArgumentException('bearer認証ではトークンを入力してください。');
        }
        foreach ($this->servers->all() as $server) {
            if (strcasecmp((string)$server['name'], $name) === 0) {
                throw new \InvalidArgumentException('同じ名前のサーバーが既に存在します。');
            }
        }

        $secretRef = '';
        $id = $this->servers->create($name, $endpoint, $authType, 'pending');
        if ($authType === 'bearer') {
            $secretRef = 'mcp_token_' . $id;
            $encrypted = $this->secrets->encrypt($token);
            $this->settings->set($secretRef, $encrypted);
            $this->servers->updateSecretRef($id, $secretRef);
        } else {
            $this->servers->updateSecretRef($id, '');
        }

        return $id;
    }

    /** 接続確認してツール一覧をtool_definitionsへ同期する。 */
    public function testAndSync(int $serverId): array
    {
        $server = $this->servers->find($serverId);
        if ($server === null) {
            throw new \InvalidArgumentException('サーバーが見つかりません。');
        }

        try {
            $client = $this->clientFor($server);
            $client->initialize();
            $tools = $client->listTools();
        } catch (\Throwable $e) {
            $this->servers->recordStatus($serverId, 'error', $e->getMessage());
            throw new \RuntimeException('MCPサーバーへ接続できませんでした: ' . $e->getMessage(), 0, $e);
        }

        $this->servers->recordStatus($serverId, 'connected', null);
        $synced = $this->syncTools($server, $tools);

        return ['tools' => count($tools), 'synced' => $synced];
    }

    /** @return array<int, array{key:string, name:string}> */
    private function syncTools(array $server, array $tools): array
    {
        $serverId = (int)$server['id'];
        $seenKeys = [];
        $synced = [];

        foreach ($tools as $tool) {
            $remoteName = trim((string)($tool['name'] ?? ''));
            if ($remoteName === '' || strlen($remoteName) > 120) {
                continue;
            }
            $key = self::toolKey($serverId, $remoteName);
            $seenKeys[] = $key;
            $schema = is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : ['type' => 'object', 'properties' => new \stdClass(), 'required' => []];
            if (is_array($tool['annotations'] ?? null) && $tool['annotations'] !== []) {
                // 権限判定のメタデータ。プロキシ構築時に取り出し、LLMへは渡さない。
                $schema['x-mcp-annotations'] = $tool['annotations'];
            }
            $schemaJson = json_encode($schema, JSON_UNESCAPED_UNICODE);
            $description = mb_substr(trim((string)($tool['description'] ?? 'MCPツール')), 0, 500);

            $existing = $this->tools->findByKey($key);
            $params = [
                'name' => mb_substr($remoteName, 0, 120),
                'description' => $description !== '' ? $description : 'MCPツール',
                'schema' => $schemaJson === false ? '{}' : $schemaJson,
                'ref' => $serverId . ':' . $remoteName,
                'key' => $key,
            ];
            if ($existing === null) {
                $this->tools->insertMcp($params);
            } else {
                // 定義（入力スキーマ・アノテーション）が変わった場合、過去の許可は信頼できないため失効させる
                if ((string)($existing['input_schema_json'] ?? '') !== $params['schema'] && $this->permissions !== null) {
                    $this->permissions->revokeForTools([$key]);
                }
                $this->tools->updateMcp($params);
            }
            $synced[] = ['key' => $key, 'name' => $remoteName];
        }

        $this->tools->deleteStaleMcp($serverId, $seenKeys);

        return $synced;
    }

    public static function toolKey(int $serverId, string $remoteName): string
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9_-]/', '_', $remoteName);

        return substr('mcp_' . $serverId . '_' . $sanitized, 0, 64);
    }

    public function deleteServer(int $serverId): void
    {
        $server = $this->servers->find($serverId);
        if ($server === null) {
            throw new \InvalidArgumentException('サーバーが見つかりません。');
        }
        // サーバー削除時はツール権限も失効させる（再登録時に引き継がない）
        if ($this->permissions !== null) {
            $keys = [];
            foreach ($this->tools->all() as $row) {
                if ($row['implementation_type'] === 'mcp' && str_starts_with((string)$row['implementation_ref'], $serverId . ':')) {
                    $keys[] = (string)$row['tool_key'];
                }
            }
            $this->permissions->revokeForTools($keys);
        }
        $this->tools->deleteMcpForServer($serverId);
        if ((string)$server['auth_secret_ref'] !== '' && (string)$server['auth_secret_ref'] !== 'pending') {
            $this->settings->delete((string)$server['auth_secret_ref']);
        }
        $this->servers->delete($serverId);
    }

    public function setEnabled(int $serverId, bool $enabled): void
    {
        if ($this->servers->find($serverId) === null) {
            throw new \InvalidArgumentException('サーバーが見つかりません。');
        }
        $this->servers->setEnabled($serverId, $enabled);
    }

    /** 有効サーバーのMCPツールプロキシを構築する。 */
    public function proxies(): array
    {
        $serversById = [];
        foreach ($this->servers->all() as $server) {
            if ((int)$server['enabled'] === 1) {
                $serversById[(int)$server['id']] = $server;
            }
        }

        $proxies = [];
        foreach ($this->tools->all() as $row) {
            if ($row['implementation_type'] !== 'mcp') {
                continue;
            }
            [$serverId, $remoteName] = array_pad(explode(':', (string)$row['implementation_ref'], 2), 2, '');
            $server = $serversById[(int)$serverId] ?? null;
            if ($server === null || $remoteName === '') {
                continue;
            }
            $schema = json_decode((string)$row['input_schema_json'], true);
            if (!is_array($schema)) {
                $schema = ['type' => 'object', 'properties' => new \stdClass(), 'required' => []];
            }
            $annotations = is_array($schema['x-mcp-annotations'] ?? null) ? $schema['x-mcp-annotations'] : [];
            unset($schema['x-mcp-annotations']);
            $proxies[] = new McpProxyTool(
                (string)$row['tool_key'],
                $remoteName,
                (string)$row['name'],
                (string)$row['description'],
                $schema,
                (string)$server['endpoint'],
                $this->tokenFor($server),
                $this->clientFactory !== null ? fn (): McpClient => $this->clientFor($server) : null,
                $annotations
            );
        }

        return $proxies;
    }

    public function clientFor(array $server): McpClient
    {
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)($server, $this->tokenFor($server));
        }

        return new McpClient((string)$server['endpoint'], $this->tokenFor($server));
    }

    private function tokenFor(array $server): ?string
    {
        $ref = (string)($server['auth_secret_ref'] ?? '');
        if ($ref === '' || $ref === 'pending') {
            return null;
        }
        $encrypted = $this->settings->get($ref, '');

        return $encrypted !== '' ? $this->secrets->decrypt($encrypted) : null;
    }
}
