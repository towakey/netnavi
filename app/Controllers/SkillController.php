<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Csrf;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\SkillRepository;
use App\Services\MarketplaceService;
use App\Services\SkillService;

final class SkillController
{
    private const STATUS_LABELS = [
        'installed' => '未有効',
        'enabled' => '有効',
        'disabled' => '無効',
        'removed' => '削除済み',
    ];

    public function __construct(private readonly App $app)
    {
    }

    public function handle(): void
    {
        $auth = ServiceFactory::auth($this->app);
        $auth->requireLogin();
        $user = $auth->user();
        $userId = (int)$user['id'];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
                set_flash('CSRFトークンが無効です。画面を再読み込みしてください。', 'error');
                redirect('skills.php');
            }

            try {
                match ((string)($_POST['action'] ?? '')) {
                    'install' => $this->installSkill($userId),
                    'scan' => $this->scanSkills($userId),
                    'enable' => $this->changeStatus('enabled', $userId),
                    'disable' => $this->changeStatus('disabled', $userId),
                    'permissions' => $this->updatePermissions($userId),
                    'delete' => $this->deleteSkill($userId),
                    'marketplace_install' => $this->marketplaceInstall($userId),
                    default => throw new \InvalidArgumentException('不明なスキル操作です。'),
                };
            } catch (\InvalidArgumentException $e) {
                set_flash($e->getMessage(), 'error');
            }
            redirect('skills.php');
        }

        $repository = new SkillRepository($this->app->db());
        $service = ServiceFactory::skillService($this->app);
        $status = isset($_GET['status']) ? (string)$_GET['status'] : null;
        if ($status !== null && !in_array($status, SkillRepository::STATUSES, true)) {
            $status = null;
        }

        $marketplace = ServiceFactory::marketplaceService($this->app);
        $discoverQuery = trim((string)($_GET['q'] ?? ''));
        $discoverResults = [];
        $discoverErrors = [];
        $preview = null;
        $previewError = null;
        $updateDiff = null;
        $existingVersion = null;
        if (isset($_GET['preview'], $_GET['connector'])) {
            try {
                $preview = $marketplace->preview((string)$_GET['connector'], (string)$_GET['preview']);
                $existing = $repository->findByName((string)$preview['name']);
                if ($existing !== null && $existing['status'] !== 'removed') {
                    $installedPath = $this->app->root((string)$existing['install_path'] . '/SKILL.md');
                    $before = is_file($installedPath) ? (string)file_get_contents($installedPath) : '';
                    $updateDiff = simple_line_diff($before, (string)$preview['markdown']);
                    $existingVersion = (string)($existing['version'] ?? '');
                }
            } catch (\Throwable $e) {
                $previewError = $e->getMessage();
            }
        } elseif ($discoverQuery !== '' || isset($_GET['q'])) {
            $search = $marketplace->search($discoverQuery);
            $discoverResults = $search['results'];
            $discoverErrors = $search['errors'];
        }

        $skills = array_filter($repository->all(true), static function (array $skill) use ($status): bool {
            if ($status !== null) {
                return $skill['status'] === $status;
            }

            return $skill['status'] !== 'removed';
        });
        $items = array_map(fn (array $skill): array => $this->presentSkill($skill, $repository, $service), array_values($skills));

        View::render($this->app, 'skills', [
            'title' => 'Skill Center',
            'user' => $user,
            'skills' => $items,
            'counts' => $repository->countsByStatus(),
            'activeFilter' => $status,
            'statusLabels' => self::STATUS_LABELS,
            'permissionLabels' => SkillService::PERMISSION_LABELS,
            'discoverQuery' => $discoverQuery,
            'discoverResults' => $discoverResults,
            'discoverErrors' => $discoverErrors,
            'preview' => $preview,
            'previewError' => $previewError,
            'connectorLabels' => $marketplace->connectorLabels(),
            'updateDiff' => $updateDiff,
            'existingVersion' => $existingVersion,
        ]);
    }

    private function installSkill(int $userId): void
    {
        $markdown = ltrim((string)($_POST['skill_markdown'] ?? ''));
        if (trim($markdown) === '') {
            throw new \InvalidArgumentException('SKILL.mdの内容を入力してください。');
        }

        ServiceFactory::skillService($this->app)->installMarkdown($markdown, $userId);
        set_flash('スキルを登録しました。必要に応じて有効化してください。');
    }

    private function scanSkills(int $userId): void
    {
        $result = ServiceFactory::skillService($this->app)->scanAndRegister($userId);
        $message = "スキャン完了: 新規{$result['registered']}件、更新{$result['updated']}件、変更なし{$result['unchanged']}件";
        if ($result['errors'] !== []) {
            $message .= ' / エラー: ' . implode('、', array_slice($result['errors'], 0, 2));
            if (count($result['errors']) > 2) {
                $message .= ' ほか' . (count($result['errors']) - 2) . '件';
            }
            set_flash($message, 'error');
            return;
        }

        set_flash($message);
    }

    private function changeStatus(string $status, int $userId): void
    {
        ServiceFactory::skillService($this->app)->setStatus($this->skillId(), $status, $userId);
        set_flash($status === 'enabled' ? 'スキルを有効化しました。' : 'スキルを無効化しました。');
    }

    private function updatePermissions(int $userId): void
    {
        $posted = $_POST['permissions'] ?? [];
        if (!is_array($posted)) {
            throw new \InvalidArgumentException('権限設定の形式が不正です。');
        }
        $allowedKeys = array_values(array_filter(array_map('strval', array_keys($posted)), static fn (string $key): bool => array_key_exists($key, SkillService::PERMISSION_LABELS)));
        ServiceFactory::skillService($this->app)->updatePermissions($this->skillId(), $allowedKeys, $userId);
        set_flash('スキル権限を保存しました。');
    }

    private function deleteSkill(int $userId): void
    {
        if (!isset($_POST['confirm_delete'])) {
            throw new \InvalidArgumentException('削除するには確認チェックを入れてください。');
        }
        ServiceFactory::skillService($this->app)->remove($this->skillId(), $userId);
        set_flash('スキルを削除しました。');
    }

    private function marketplaceInstall(int $userId): void
    {
        $connector = (string)($_POST['connector'] ?? '');
        $ref = (string)($_POST['ref'] ?? '');
        if ($connector === '' || $ref === '') {
            throw new \InvalidArgumentException('インストール対象が不正です。');
        }

        $marketplace = ServiceFactory::marketplaceService($this->app);
        try {
            $marketplace->install($connector, $ref, ServiceFactory::skillService($this->app), $userId);
        } catch (\RuntimeException $e) {
            throw new \InvalidArgumentException('スキルをインストールできませんでした: ' . $e->getMessage());
        }
        set_flash('スキルをインストールしました。権限を確認して有効化してください。');
    }

    private function skillId(): int
    {
        $id = (int)($_POST['skill_id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('スキル指定が不正です。');
        }

        return $id;
    }

    private function presentSkill(array $skill, SkillRepository $repository, SkillService $service): array
    {
        $manifest = json_decode((string)$skill['manifest_json'], true);
        if (!is_array($manifest)) {
            $manifest = [];
        }
        $loaded = $skill['status'] === 'removed' ? null : $service->detailsFor($skill);
        $skill['manifest'] = $manifest;
        $skill['body'] = $loaded['body'] ?? '';
        $skill['files'] = $loaded['files'] ?? ($manifest['files'] ?? []);
        $skill['load_error'] = $loaded === null && $skill['status'] !== 'removed';
        $skill['permissions'] = $repository->permissionsFor((int)$skill['id']);
        $skill['history'] = $repository->historyFor((int)$skill['id'], 5);

        return $skill;
    }
}
