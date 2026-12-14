<?php

declare(strict_types=1);

namespace App\Core;

final class Logger
{
    public function __construct(private readonly string $path)
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    private function write(string $level, string $message, array $context): void
    {
        $line = sprintf(
            "[%s] %s: %s%s\n",
            date('c'),
            $level,
            $this->mask($message),
            $context === [] ? '' : ' ' . $this->mask((string)json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
        );
        file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX);
    }

    private function mask(string $value): string
    {
        $value = (string)preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer ***', $value);
        return (string)preg_replace('/sk-or-[A-Za-z0-9._\-]+/i', 'sk-or-***', $value);
    }
}
