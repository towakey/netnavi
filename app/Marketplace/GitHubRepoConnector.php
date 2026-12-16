<?php

declare(strict_types=1);

namespace App\Marketplace;

final class GitHubRepoConnector implements MarketplaceConnectorInterface
{
    private const CACHE_TTL = 86400;
    private const MAX_FILE_BYTES = 262144;
    private const MAX_FILES = 50;
    private const MAX_TOTAL_BYTES = 2097152;

    /** @var callable(string): array{status:int, body:string} */
    private readonly mixed $httpGet;
    private readonly string $owner;
    private readonly string $repo;

    /**
     * @param string $repoSlug owner/repo 形式のGitHubリポジトリ
     * @param callable|null $httpGet テスト差し替え用のHTTP GET。引数url、戻り値 ['status'=>int,'body'=>string,'headers'=>array]
     */
    public function __construct(
        string $repoSlug,
        private readonly string $cacheDir,
        ?callable $httpGet = null
    ) {
        $parts = explode('/', trim($repoSlug, '/'));
        if (count($parts) !== 2 || !preg_match('/^[A-Za-z0-9_.-]+$/', $parts[0]) || !preg_match('/^[A-Za-z0-9_.-]+$/', $parts[1])) {
            throw new \InvalidArgumentException('リポジトリはowner/repo形式で指定してください。');
        }
        $this->owner = $parts[0];
        $this->repo = $parts[1];
        $this->httpGet = $httpGet ?? self::curlGet(...);
    }

    public function key(): string
    {
        return 'github:' . $this->owner . '/' . $this->repo;
    }

    public function label(): string
    {
        return 'GitHub: ' . $this->owner . '/' . $this->repo;
    }

    public function search(string $query, int $limit = 20): array
    {
        $catalog = $this->catalog();
        $query = mb_strtolower(trim($query));
        $matches = [];
        foreach ($catalog as $entry) {
            $haystack = mb_strtolower($entry['name'] . ' ' . $entry['path']);
            if ($query === '' || str_contains($haystack, $query)) {
                $matches[] = $entry;
            }
        }
        $matches = array_slice($matches, 0, min($limit, 10));

        $results = [];
        $license = $this->repoLicense();
        foreach ($matches as $entry) {
            $description = '';
            $version = '';
            $markdown = $this->fetchSkillMarkdownCached($entry['path']);
            if ($markdown !== null && preg_match('/^description:\s*(.+)$/m', (string)$markdown, $m)) {
                $description = trim((string)$m[1], " \t\"'");
            }
            if ($markdown !== null && preg_match('/^version:\s*(.+)$/m', (string)$markdown, $m)) {
                $version = trim((string)$m[1], " \t\"'");
            }
            $results[] = [
                'ref' => $this->owner . '/' . $this->repo . '@' . $entry['path'],
                'name' => $entry['name'],
                'description' => mb_substr($description, 0, 300),
                'provider' => 'github',
                'repo_url' => 'https://github.com/' . $this->owner . '/' . $this->repo,
                'license' => $license,
                'version' => $version,
            ];
        }

        return $results;
    }

    public function fetch(string $ref): array
    {
        [$path] = $this->resolveRef($ref);
        $tree = $this->tree();
        $branch = $tree['branch'];
        $prefix = rtrim($path, '/') . '/';

        $markdown = $this->rawFile($branch, $prefix . 'SKILL.md');
        if ($markdown === null) {
            throw new \RuntimeException('SKILL.mdを取得できませんでした。');
        }

        $files = [];
        $totalBytes = strlen($markdown);
        $count = 0;
        foreach ($tree['files'] as $file) {
            if (!str_starts_with($file['path'], $prefix) || $file['path'] === $prefix . 'SKILL.md') {
                continue;
            }
            $relative = substr($file['path'], strlen($prefix));
            if (!$this->isSafeRelativePath($relative)) {
                continue;
            }
            if (($file['size'] ?? 0) > self::MAX_FILE_BYTES || $count >= self::MAX_FILES || $totalBytes > self::MAX_TOTAL_BYTES) {
                continue;
            }
            $content = $this->rawFile($branch, $file['path'], true);
            if ($content === null) {
                continue;
            }
            $files[$relative] = $content;
            $totalBytes += strlen($content);
            $count++;
        }

        $description = '';
        $version = '';
        if (preg_match('/^description:\s*(.+)$/m', $markdown, $m)) {
            $description = trim((string)$m[1], " \t\"'");
        }
        if (preg_match('/^version:\s*(.+)$/m', $markdown, $m)) {
            $version = trim((string)$m[1], " \t\"'");
        }

        return [
            'markdown' => $markdown,
            'files' => $files,
            'name' => basename($path),
            'description' => $description,
            'version' => $version,
            'license' => $this->repoLicense(),
            'repo_url' => 'https://github.com/' . $this->owner . '/' . $this->repo,
        ];
    }

    /** @return array<int, array{name:string, path:string}> SKILL.mdを含むディレクトリ一覧 */
    private function catalog(): array
    {
        $entries = [];
        foreach ($this->tree()['files'] as $file) {
            if (str_ends_with($file['path'], '/SKILL.md') || $file['path'] === 'SKILL.md') {
                $dir = dirname($file['path']);
                $entries[$dir] = ['name' => basename($dir), 'path' => $dir];
            }
        }
        ksort($entries);

        return array_values($entries);
    }

    /** @return array{branch:string, files:array<int, array{path:string, size:int}>} */
    private function tree(): array
    {
        $cacheFile = $this->cachePath('tree.json');
        $cached = $this->readCache($cacheFile);
        if ($cached !== null) {
            return $cached;
        }

        $repoInfo = $this->apiGet('https://api.github.com/repos/' . $this->owner . '/' . $this->repo);
        $branch = (string)($repoInfo['default_branch'] ?? 'main');
        $tree = $this->apiGet('https://api.github.com/repos/' . $this->owner . '/' . $this->repo . '/git/trees/' . rawurlencode($branch) . '?recursive=1');

        $files = [];
        foreach ((array)($tree['tree'] ?? []) as $entry) {
            if (($entry['type'] ?? '') !== 'blob' || ($entry['mode'] ?? '') === '120000') {
                continue;
            }
            $path = (string)($entry['path'] ?? '');
            if ($path === '' || strlen($path) > 300) {
                continue;
            }
            $files[] = ['path' => $path, 'size' => (int)($entry['size'] ?? 0)];
        }
        if (($tree['truncated'] ?? false) === true) {
            throw new \RuntimeException('リポジトリのツリーが大きすぎます（GitHub APIが切り詰めました）。');
        }

        $data = ['branch' => $branch, 'files' => $files];
        $this->writeCache($cacheFile, $data);

        return $data;
    }

    private function repoLicense(): string
    {
        $cacheFile = $this->cachePath('repo.json');
        $cached = $this->readCache($cacheFile);
        if ($cached === null) {
            $cached = $this->apiGet('https://api.github.com/repos/' . $this->owner . '/' . $this->repo);
            $this->writeCache($cacheFile, $cached);
        }

        return (string)($cached['license']['spdx_id'] ?? '');
    }

    private function fetchSkillMarkdownCached(string $path): ?string
    {
        $cacheFile = $this->cachePath('skill_' . sha1($path) . '.md');
        if (is_file($cacheFile) && time() - filemtime($cacheFile) < self::CACHE_TTL) {
            return (string)file_get_contents($cacheFile);
        }

        try {
            $branch = $this->tree()['branch'];
        } catch (\Throwable) {
            return null;
        }
        $content = $this->rawFile($branch, rtrim($path, '/') . '/SKILL.md');
        if ($content !== null) {
            if (!is_dir(dirname($cacheFile))) {
                mkdir(dirname($cacheFile), 0775, true);
            }
            file_put_contents($cacheFile, $content, LOCK_EX);
        }

        return $content;
    }

    private function rawFile(string $branch, string $path, bool $binary = false): ?string
    {
        $url = 'https://raw.githubusercontent.com/' . $this->owner . '/' . $this->repo . '/' . $branch . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
        $response = ($this->httpGet)($url);
        if ($response['status'] !== 200) {
            return null;
        }

        return $response['body'];
    }

    /** @return array{0:string} */
    private function resolveRef(string $ref): array
    {
        $prefix = $this->owner . '/' . $this->repo . '@';
        if (!str_starts_with($ref, $prefix)) {
            throw new \InvalidArgumentException('このコネクタの参照ではありません。');
        }
        $path = substr($ref, strlen($prefix));
        if (!$this->isSafeRelativePath($path) || strlen($path) > 200) {
            throw new \InvalidArgumentException('スキルパスが不正です。');
        }

        return [$path];
    }

    private function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function apiGet(string $url): array
    {
        $response = ($this->httpGet)($url);
        $decoded = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($decoded)) {
            $message = is_array($decoded) ? (string)($decoded['message'] ?? '') : '';
            throw new \RuntimeException('GitHub APIエラー (HTTP ' . $response['status'] . ')' . ($message !== '' ? ': ' . $message : ''));
        }

        return $decoded;
    }

    private function cachePath(string $name): string
    {
        return rtrim($this->cacheDir, '/') . '/' . $this->owner . '_' . $this->repo . '_' . $name;
    }

    private function readCache(string $file): ?array
    {
        if (!is_file($file) || time() - filemtime($file) >= self::CACHE_TTL) {
            return null;
        }
        $decoded = json_decode((string)file_get_contents($file), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function writeCache(string $file, array $data): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /** @return array{status:int, body:string} */
    private static function curlGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_USERAGENT => 'NETNAVI/1.0 (+personal agent)',
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ['status' => $status, 'body' => $body === false ? '' : (string)$body];
    }
}
