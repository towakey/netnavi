<?php

declare(strict_types=1);

namespace App\Tools;

use App\MCP\McpClient;

final class McpProxyTool implements ToolInterface
{
    /** @var callable|null */
    private readonly mixed $clientFactory;

    public function __construct(
        private readonly string $toolKey,
        private readonly string $remoteName,
        private readonly string $displayName,
        private readonly string $toolDescription,
        private readonly array $schema,
        private readonly string $endpoint,
        private readonly ?string $token,
        ?callable $clientFactory = null
    ) {
        $this->clientFactory = $clientFactory;
    }

    public function key(): string
    {
        return $this->toolKey;
    }

    public function name(): string
    {
        return $this->displayName;
    }

    public function description(): string
    {
        return $this->toolDescription;
    }

    public function inputSchema(): array
    {
        return $this->schema;
    }

    public function permissionLevel(): string
    {
        return 'approval';
    }

    public function execute(array $input, int $userId): array
    {
        $client = $this->clientFactory !== null
            ? ($this->clientFactory)()
            : new McpClient($this->endpoint, $this->token);
        $result = $client->callTool($this->remoteName, $input);

        // MCPのcontent配列（text等）をJSON化しやすい形へ正規化する
        $output = [];
        foreach ((array)($result['content'] ?? []) as $part) {
            if (is_array($part) && ($part['type'] ?? '') === 'text') {
                $output[] = (string)($part['text'] ?? '');
            }
        }
        if ($output !== []) {
            return ['text' => implode("\n", array_slice($output, 0, 5))];
        }

        return ['result' => $result];
    }
}
