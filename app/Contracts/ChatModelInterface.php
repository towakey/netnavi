<?php

declare(strict_types=1);

namespace App\Contracts;

interface ChatModelInterface
{
    /**
     * @param array<int, array{role:string, content:string}> $messages
     * @return array{content:string, usage:array, model:string, id:?string, raw:array}
     */
    public function complete(array $messages, string $model, array $options = []): array;

    /**
     * @param array<int, array{role:string, content:string}> $messages
     * @return array{content:string, usage:array, model:string, id:?string, raw:array}
     */
    public function stream(array $messages, string $model, callable $onDelta, array $options = []): array;
}
