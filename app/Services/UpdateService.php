<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use RuntimeException;
use ZipArchive;

/**
 * GitHubリポジトリの最新コミットを確認し、ワンクリックで本番コードを更新する。
 * デプロイスクリプト（rsync上書き・削除なし）と同じ同期 semantics を踏襲する。
 */
final class UpdateService
{
    private const COMMIT_FILE = 'storage/deployed-commit.txt';
    private const CHECK_CACHE = 'storage/cache/update-check.json';
    private const CHECK_CACHE_TTL = 600;

    public function __construct(
        private readonly App $app,
        private readonly string $repo = 'towakey/netnavi',
        private readonly string $branch = 'main',
    ) {
    }

    public static function fromApp(App $app): self
    {
        return new self(
            $app,
            (string)($app->config('UPDATE_REPO') ?: 'towakey/netnavi'),
            (string)($app->config('UPDATE_BRANCH') ?: 'main'),
        );
    }

    /** デプロイ済みコミットハッシュ。未記録ならnull */
    public function currentCommit(): ?string
    {
        $path = $this->app->root(self::COMMIT_FILE);
        if (!is_file($path)) {
            return null;
        }
        $hash = trim((string)file_get_contents($path));
        return preg_match('/\A[0-9a-f]{7,40}\z/', $hash) === 1 ? $hash : null;
    }

    /**
     * GitHubの最新コミットを返す。レート制限配慮のため短時間キャッシュする。
     * @return array{sha: string, message: string, date: string, url: string}
     */
    public function latestCommit(bool $forceRefresh = false): array
    {
        $cachePath = $this->app->root(self::CHECK_CACHE);
        if (!$forceRefresh && is_file($cachePath) && time() - filemtime($cachePath) < self::CHECK_CACHE_TTL) {
            $cached = json_decode((string)file_get_contents($cachePath), true);
            if (is_array($cached) && isset($cached['sha'])) {
                return $cached;
            }
        }

        $url = 'https://api.github.com/repos/' . $this->repo . '/commits/' . $this->branch;
        $response = $this->httpGet($url);
        $data = json_decode($response, true);
        if (!is_array($data) || !isset($data['sha'])) {
            $message = is_array($data) && isset($data['message']) ? (string)$data['message'] : 'レスポンス不正';
            throw new RuntimeException('GitHub APIエラー: ' . $message);
        }

        $result = [
            'sha' => (string)$data['sha'],
            'message' => (string)($data['commit']['message'] ?? ''),
            'date' => (string)($data['commit']['committer']['date'] ?? ''),
            'url' => (string)($data['html_url'] ?? ''),
        ];
        @file_put_contents($cachePath, json_encode($result));
        return $result;
    }

    /** 更新が利用可能かどうかの判定用スナップショット */
    public function status(bool $forceRefresh = false): array
    {
        $current = $this->currentCommit();
        try {
            $latest = $this->latestCommit($forceRefresh);
        } catch (RuntimeException $e) {
            return ['current' => $current, 'latest' => null, 'update_available' => false, 'error' => $e->getMessage()];
        }
        return [
            'current' => $current,
            'latest' => $latest,
            'update_available' => $current === null || !hash_equals($latest['sha'], $current),
            'error' => null,
        ];
    }

    /**
     * 指定コミットのzipをダウンロードして適用する。
     * @return array{copied: int, migrated: array}
     */
    public function apply(string $sha): array
    {
        if (preg_match('/\A[0-9a-f]{7,40}\z/', $sha) !== 1) {
            throw new RuntimeException('不正なコミットハッシュです');
        }
        $publicPath = trim((string)$this->app->config('NETNAVI_PUBLIC_PATH'));
        if ($publicPath === '') {
            throw new RuntimeException('NETNAVI_PUBLIC_PATH が config/env.php に設定されていません');
        }
        if (!extension_loaded('zip')) {
            throw new RuntimeException('ZipArchive拡張が利用できません');
        }

        set_time_limit(180);
        $workDir = $this->app->root('storage/cache/update-' . $sha);
        $zipPath = $workDir . '.zip';
        $this->cleanDirectory($workDir);
        @mkdir($workDir, 0755, true);

        try {
            // 1. ダウンロード
            $zipData = $this->httpGet('https://codeload.github.com/' . $this->repo . '/zip/' . $sha, true);
            if (strlen($zipData) < 1000) {
                throw new RuntimeException('zipのダウンロードに失敗しました（サイズ異常）');
            }
            if (file_put_contents($zipPath, $zipData) === false) {
                throw new RuntimeException('zipの保存に失敗しました');
            }

            // 2. 展開（パストラバーサル検証つき）
            $this->extractZip($zipPath, $workDir);

            // 3. 展開された単一トップディレクトリを特定
            $entries = array_values(array_diff(scandir($workDir) ?: [], ['.', '..']));
            if (count($entries) !== 1 || !is_dir($workDir . '/' . $entries[0])) {
                throw new RuntimeException('zipの構造が想定外です');
            }
            $source = $workDir . '/' . $entries[0];
            if (!is_dir($source . '/app') || !is_dir($source . '/public')) {
                throw new RuntimeException('zipにapp/publicが含まれていません');
            }

            // 4. コピー: リポジトリ全体→app側、publicのみ→公開側（rsyncと同じく上書きのみ・削除なし）
            $copied = 0;
            $copied += $this->copyTree($source, $this->app->root(), ['public', '.git']);
            $copied += $this->copyTree($source . '/public', rtrim($publicPath, '/'), ['bootstrap-path.php']);

            // 5. マイグレーション適用
            $migrated = $this->app->migrate();

            // 6. コミットハッシュ記録・チェックキャッシュ破棄
            file_put_contents($this->app->root(self::COMMIT_FILE), $sha . "\n");
            @unlink($this->app->root(self::CHECK_CACHE));

            return ['copied' => $copied, 'migrated' => $migrated];
        } finally {
            $this->cleanDirectory($workDir);
            @rmdir($workDir);
            @unlink($zipPath);
        }
    }

    /** cURLでGET。GitHubはUser-Agent必須 */
    private function httpGet(string $url, bool $binary = false): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => $binary ? 60 : 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'NETNAVI-Updater',
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false || $body === '') {
            throw new RuntimeException('HTTPリクエスト失敗: ' . $error);
        }
        if ($status !== 200) {
            throw new RuntimeException('HTTP ' . $status . ': ' . $url);
        }
        return (string)$body;
    }

    /** ZipArchiveで展開。全エントリ名を検証してパストラバーサルを拒否する */
    private function extractZip(string $zipPath, string $destDir): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('zipを開けませんでした');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (str_contains($name, '..') || str_starts_with($name, '/') || preg_match('/\A[a-zA-Z]:/', $name) === 1) {
                $zip->close();
                throw new RuntimeException('zipに不正なパスが含まれています: ' . $name);
            }
        }
        if (!$zip->extractTo($destDir)) {
            $zip->close();
            throw new RuntimeException('zipの展開に失敗しました');
        }
        $zip->close();
    }

    /**
     * ディレクトリを再帰コピー（上書きのみ・削除なし）。
     * @param string[] $excludeTop コピー元トップレベルで除外する名前
     */
    private function copyTree(string $source, string $dest, array $excludeTop = [], string $relative = ''): int
    {
        $copied = 0;
        $dir = $relative === '' ? $source : $source . '/' . $relative;
        $items = scandir($dir);
        if ($items === false) {
            return 0;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $rel = $relative === '' ? $item : $relative . '/' . $item;
            if ($relative === '' && in_array($item, $excludeTop, true)) {
                continue;
            }
            $srcPath = $source . '/' . $rel;
            $destPath = rtrim($dest, '/') . '/' . $rel;
            if (is_dir($srcPath)) {
                if (!is_dir($destPath) && !@mkdir($destPath, 0755, true)) {
                    throw new RuntimeException('ディレクトリを作成できません: ' . $rel);
                }
                $copied += $this->copyTree($source, $dest, [], $rel);
            } else {
                if (!@copy($srcPath, $destPath)) {
                    throw new RuntimeException('ファイルをコピーできません: ' . $rel);
                }
                @chmod($destPath, 0644);
                $copied++;
            }
        }
        return $copied;
    }

    private function cleanDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
    }
}
