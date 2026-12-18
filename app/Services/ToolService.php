<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ToolRepository;
use App\Tools\ToolInterface;

final class ToolService
{
    /** @var array<string, ToolInterface> */
    private readonly array $tools;

    /** @param ToolInterface[] $tools */
    public function __construct(
        private readonly ToolRepository $repository,
        array $tools
    ) {
        $keyed = [];
        foreach ($tools as $tool) {
            $keyed[$tool->key()] = $tool;
        }
        $this->tools = $keyed;
    }

    /** 内部ツール定義をDBへ同期する（冪等）。 */
    public function sync(): void
    {
        $this->repository->syncInternal($this->tools);
    }

    /** @return array<string, ToolInterface> 有効なツール */
    /** @return array<string, ToolInterface> 登録済み全ツール（無効含む） */
    public function allTools(): array
    {
        return $this->tools;
    }

    public function enabledTools(): array
    {
        $enabledMap = $this->repository->enabledMap();
        $enabled = [];
        foreach ($this->tools as $key => $tool) {
            if (($enabledMap[$key] ?? true) === true) {
                $enabled[$key] = $tool;
            }
        }

        return $enabled;
    }

    /** OpenAI互換のtoolsパラメータ形式 */
    public function openAiTools(): array
    {
        $tools = [];
        foreach ($this->enabledTools() as $tool) {
            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => $tool->key(),
                    'description' => $tool->description(),
                    'parameters' => $tool->inputSchema(),
                ],
            ];
        }

        return $tools;
    }

    public function has(string $key): bool
    {
        return isset($this->enabledTools()[$key]);
    }

    public function requiresApproval(string $key): bool
    {
        $tool = $this->enabledTools()[$key] ?? null;

        return $tool !== null && $tool->permissionLevel() !== 'safe';
    }

    /** @return array{key:string,name:string,level:string} 承認対象の説明用 */
    public function describe(string $key): array
    {
        $tool = $this->tools[$key] ?? null;

        return [
            'key' => $key,
            'name' => $tool?->name() ?? $key,
            'level' => $tool?->permissionLevel() ?? 'safe',
        ];
    }

    public function execute(string $key, array $input, int $userId): array
    {
        $tool = $this->enabledTools()[$key] ?? null;
        if ($tool === null) {
            throw new \InvalidArgumentException('ツールが存在しないか無効です: ' . $key);
        }

        $this->validateInput($tool, $input);

        return $tool->execute($input, $userId);
    }

    private function validateInput(ToolInterface $tool, array $input): void
    {
        $schema = $tool->inputSchema();
        $properties = (array)($schema['properties'] ?? []);
        foreach ((array)($schema['required'] ?? []) as $requiredKey) {
            if (!array_key_exists($requiredKey, $input) || $input[$requiredKey] === '' || $input[$requiredKey] === null) {
                throw new \InvalidArgumentException('ツール入力が不足しています: ' . $requiredKey);
            }
        }

        foreach ($input as $inputKey => $value) {
            if (!isset($properties[$inputKey])) {
                throw new \InvalidArgumentException('ツール入力に未知のキーがあります: ' . $inputKey);
            }
            $definition = (array)$properties[$inputKey];
            $type = (string)($definition['type'] ?? 'string');
            $valid = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1),
                'number' => is_numeric($value),
                'boolean' => is_bool($value),
                'array' => is_array($value),
                default => true,
            };
            if (!$valid) {
                throw new \InvalidArgumentException('ツール入力の型が不正です: ' . $inputKey);
            }
            if ($type === 'string' && isset($definition['maxLength']) && mb_strlen((string)$value) > (int)$definition['maxLength']) {
                throw new \InvalidArgumentException('ツール入力が長すぎます: ' . $inputKey);
            }
        }
    }

    public function definitions(): array
    {
        return $this->repository->all();
    }
}
