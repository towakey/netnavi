<?php

declare(strict_types=1);

namespace App\Services;

use App\Marketplace\GitHubRepoConnector;
use App\Marketplace\MarketplaceConnectorInterface;

final class MarketplaceService
{
    /** @var array<string, MarketplaceConnectorInterface> */
    private readonly array $connectors;

    /**
     * @param string[] $githubRepos owner/repo 形式のリポジトリ一覧
     * @param array<string, callable>|null $httpGetOverrides テスト用のHTTP差し替え（connector key => callable）
     */
    public function __construct(
        array $githubRepos,
        string $cacheDir,
        ?array $httpGetOverrides = null
    ) {
        $connectors = [];
        foreach ($githubRepos as $repo) {
            $connector = new GitHubRepoConnector($repo, $cacheDir, $httpGetOverrides['github:' . $repo] ?? null);
            $connectors[$connector->key()] = $connector;
        }
        $this->connectors = $connectors;
    }

    /** @return array<string, string> connector key => label */
    public function connectorLabels(): array
    {
        $labels = [];
        foreach ($this->connectors as $key => $connector) {
            $labels[$key] = $connector->label();
        }

        return $labels;
    }

    /**
     * @return array{results: array, errors: string[]}
     */
    public function search(string $query, int $limit = 20): array
    {
        $results = [];
        $errors = [];
        foreach ($this->connectors as $key => $connector) {
            try {
                foreach ($connector->search($query, $limit) as $result) {
                    $result['connector'] = $key;
                    $results[] = $result;
                }
            } catch (\Throwable $e) {
                $errors[] = $connector->label() . ': ' . $e->getMessage();
            }
        }

        return ['results' => array_slice($results, 0, $limit), 'errors' => $errors];
    }

    /**
     * インストール前のプレビュー用にパッケージ情報を取得する。
     * @return array{markdown:string, files:string[], name:string, description:string, version:string, license:string, repo_url:string, connector:string, ref:string}
     */
    public function preview(string $connectorKey, string $ref): array
    {
        $connector = $this->connector($connectorKey);
        $package = $connector->fetch($ref);

        return [
            'markdown' => $package['markdown'],
            'files' => array_keys($package['files']),
            'name' => $package['name'],
            'description' => $package['description'],
            'version' => $package['version'],
            'license' => $package['license'],
            'repo_url' => $package['repo_url'],
            'connector' => $connectorKey,
            'ref' => $ref,
        ];
    }

    /** パッケージを取得してインストールする。返り値はskill id。 */
    public function install(string $connectorKey, string $ref, SkillService $skills, int $userId): int
    {
        $connector = $this->connector($connectorKey);
        $package = $connector->fetch($ref);
        $sourceUrl = $package['repo_url'] . '/tree/HEAD/' . explode('@', $ref, 2)[1];

        return $skills->installPackage(
            $package['markdown'],
            $package['files'],
            'github',
            $sourceUrl,
            $userId
        );
    }

    private function connector(string $key): MarketplaceConnectorInterface
    {
        if (!isset($this->connectors[$key])) {
            throw new \InvalidArgumentException('不明なMarketplaceコネクタです。');
        }

        return $this->connectors[$key];
    }
}
