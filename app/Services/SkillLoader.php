<?php

declare(strict_types=1);

namespace App\Services;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class SkillLoader
{
    private const MAX_SKILL_BYTES = 131072;
    private const MAX_LISTED_FILES = 100;
    private const MAX_REFERENCE_BYTES = 262144;
    private const TEXT_EXTENSIONS = ['md', 'markdown', 'txt', 'json', 'csv', 'yaml', 'yml'];

    /** @return string[] */
    public function scanDirectories(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }

        $directories = [];
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            $path = $root . '/' . $entry;
            if (!is_link($path) && is_dir($path) && is_file($path . '/SKILL.md')) {
                $directories[] = $path;
            }
        }
        sort($directories);

        return $directories;
    }

    public function load(string $directory): array
    {
        $realDirectory = realpath($directory);
        if ($realDirectory === false || !is_dir($realDirectory)) {
            throw new \InvalidArgumentException('スキルディレクトリが見つかりません。');
        }

        $skillFile = $realDirectory . '/SKILL.md';
        if (!is_file($skillFile) || filesize($skillFile) > self::MAX_SKILL_BYTES) {
            throw new \InvalidArgumentException('SKILL.mdが見つからないか、サイズ上限を超えています。');
        }

        $parsed = $this->parseMarkdown((string)file_get_contents($skillFile));
        $parsed['install_path'] = $realDirectory;
        $parsed['files'] = $this->listFiles($realDirectory);
        $parsed['content_hash'] = $this->packageHash($realDirectory, $skillFile, $parsed['files']);

        return $parsed;
    }

    public function parseMarkdown(string $markdown): array
    {
        if (!mb_check_encoding($markdown, 'UTF-8')) {
            throw new \InvalidArgumentException('SKILL.mdはUTF-8で保存してください。');
        }
        if (strlen($markdown) > self::MAX_SKILL_BYTES) {
            throw new \InvalidArgumentException('SKILL.mdは128KB以内にしてください。');
        }

        if (str_starts_with($markdown, "\xEF\xBB\xBF")) {
            $markdown = substr($markdown, 3);
        }
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $lines = explode("\n", $markdown);
        if (trim((string)($lines[0] ?? '')) !== '---') {
            throw new \InvalidArgumentException('SKILL.mdはYAML Frontmatterの --- から始めてください。');
        }

        $endIndex = null;
        $max = min(count($lines), 120);
        for ($i = 1; $i < $max; $i++) {
            if (trim($lines[$i]) === '---') {
                $endIndex = $i;
                break;
            }
        }
        if ($endIndex === null) {
            throw new \InvalidArgumentException('YAML Frontmatterの終端 --- がありません。');
        }

        $manifest = $this->parseFrontmatter(array_slice($lines, 1, $endIndex - 1));
        $name = $this->stringValue($manifest['name'] ?? null);
        $description = $this->stringValue($manifest['description'] ?? null);
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/', $name)) {
            throw new \InvalidArgumentException('skill nameは小文字英数字・ハイフン・アンダースコアの1〜80文字にしてください。');
        }
        if ($description === '' || mb_strlen($description) > 500) {
            throw new \InvalidArgumentException('skill descriptionは1〜500文字にしてください。');
        }

        $body = trim(implode("\n", array_slice($lines, $endIndex + 1)));
        if ($body === '') {
            throw new \InvalidArgumentException('SKILL.md本文が空です。');
        }

        return [
            'name' => $name,
            'description' => $description,
            'version' => $this->stringValue($manifest['version'] ?? ''),
            'manifest' => $manifest,
            'body' => $body,
        ];
    }

    /** @param array<int, array{path:string,size:int}> $files @return string[] */
    public function referencedPaths(string $body, array $files): array
    {
        preg_match_all('#(?:references|assets)/[A-Za-z0-9][A-Za-z0-9._/-]*#', $body, $matches);
        $known = array_column($files, 'path');
        $paths = [];
        foreach ($matches[0] ?? [] as $path) {
            $path = rtrim($path, '.,;:)');
            if (in_array($path, $known, true) && !in_array($path, $paths, true)) {
                $paths[] = $path;
            }
        }

        return array_slice($paths, 0, 2);
    }

    public function readTextFile(string $directory, string $relativePath, int $maxCharacters = 3000): ?string
    {
        $relativePath = str_replace('\\', '/', $relativePath);
        $parts = explode('/', $relativePath);
        if ($relativePath === '' || str_starts_with($relativePath, '/') || in_array('..', $parts, true) || in_array('', $parts, true)) {
            return null;
        }

        $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        if (!in_array($extension, self::TEXT_EXTENSIONS, true)) {
            return null;
        }

        $base = realpath($directory);
        $target = $base === false ? false : realpath($base . '/' . $relativePath);
        if ($base === false || $target === false || !is_file($target) || !str_starts_with($target, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }
        if (filesize($target) > self::MAX_REFERENCE_BYTES) {
            return null;
        }

        $content = (string)file_get_contents($target);
        if (!mb_check_encoding($content, 'UTF-8')) {
            return null;
        }
        if (mb_strlen($content) > $maxCharacters) {
            $content = mb_substr($content, 0, $maxCharacters) . "\n…";
        }

        return $content;
    }

    /** @param array<int, array{path:string,size:int}> $files */
    private function packageHash(string $directory, string $skillFile, array $files): string
    {
        $hash = hash_init('sha256');
        hash_update_file($hash, $skillFile);
        foreach ($files as $file) {
            if ($file['path'] === 'SKILL.md' || $file['size'] > self::MAX_REFERENCE_BYTES) {
                continue;
            }
            $path = realpath($directory . '/' . $file['path']);
            if ($path !== false && str_starts_with($path, $directory . DIRECTORY_SEPARATOR)) {
                hash_update($hash, $file['path'] . '\0');
                hash_update_file($hash, $path);
            }
        }

        return hash_final($hash);
    }

    /** @return array<int, array{path:string,size:int}> */
    private function listFiles(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->isLink()) {
                continue;
            }
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));
            if ($path === false || str_starts_with($path, '.') || str_contains($path, '/.')) {
                continue;
            }
            $files[] = ['path' => $path, 'size' => (int)$file->getSize()];
            if (count($files) >= self::MAX_LISTED_FILES) {
                break;
            }
        }

        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        return $files;
    }

    /** @param string[] $lines */
    private function parseFrontmatter(array $lines): array
    {
        $manifest = [];
        $currentKey = null;
        foreach ($lines as $line) {
            if (trim($line) === '' || str_starts_with(trim($line), '#')) {
                continue;
            }
            if ($currentKey !== null && preg_match('/^\s*-\s+(.+)$/', $line, $matches)) {
                if (!is_array($manifest[$currentKey])) {
                    $manifest[$currentKey] = [];
                }
                $manifest[$currentKey][] = $this->scalar($matches[1]);
                continue;
            }
            if (!preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', $line, $matches)) {
                continue;
            }

            $key = strtolower($matches[1]);
            $value = trim($matches[2]);
            $currentKey = $key;
            $manifest[$key] = $value === '' ? [] : $this->scalar($value);
        }

        return $manifest;
    }

    private function scalar(string $value): mixed
    {
        $value = trim($value);
        if (str_starts_with($value, '[') && str_ends_with($value, ']')) {
            $items = array_filter(array_map('trim', explode(',', substr($value, 1, -1))), static fn (string $item): bool => $item !== '');
            return array_map(fn (string $item): mixed => $this->scalar($item), array_values($items));
        }
        if ((str_starts_with($value, '"') && str_ends_with($value, '"')) || (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            return substr($value, 1, -1);
        }

        return $value;
    }

    private function stringValue(mixed $value): string
    {
        return is_string($value) || is_numeric($value) ? trim((string)$value) : '';
    }
}
