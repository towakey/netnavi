<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\PermissionRepository;
use App\Repositories\ToolRepository;
use App\Tools\ToolInterface;

/**
 * ツール実行権限の判定を一元管理する。
 *
 * - モードは ask（毎回確認）/ session（セッション中のみ許可）/ always（常時許可）
 * - sessionの実許可はPHPセッション内にのみ保持し、ブラウザ終了・別会話へは引き継がない
 * - dangerous()なツールは常時許可でも毎回確認を強制する
 * - 定義変更（スキーマ・参照先）を検出した権限は自動的に失効扱いにする
 * - AI自身はこの判定を変更できない（モード変更はユーザー操作のコントローラのみが行う）
 */
final class PermissionManager
{
    public const MODE_ASK = 'ask';
    public const MODE_SESSION = 'session';
    public const MODE_ALWAYS = 'always';

    public const REASON_DEFAULT_ALLOW = 'default_allow';
    public const REASON_ALWAYS = 'always';
    public const REASON_SESSION = 'session';
    public const REASON_APPROVAL = 'approval';
    public const REASON_FORCED_APPROVAL = 'forced_approval';

    public function __construct(
        private readonly PermissionRepository $permissions,
        private readonly ToolRepository $toolRows,
    ) {
    }

    /**
     * 実行可否を判定する。
     *
     * @return array{decision:'auto'|'ask', reason:string, dangerous:bool, mode:string}
     */
    public function decide(int $userId, ToolInterface $tool, string $scopeType, string $scopeId): array
    {
        $dangerous = $tool->dangerous();
        $key = $tool->key();
        $mode = $this->effectiveMode($userId, $tool);
        $granted = false;

        if (!$dangerous && $mode === self::MODE_SESSION) {
            $granted = $this->hasSessionGrant($userId, $key, $scopeType, $scopeId);
        }

        if (!$dangerous) {
            if ($mode === self::MODE_ALWAYS) {
                return [
                    'decision' => 'auto',
                    'reason' => $this->hasUserRow($userId, $key) ? self::REASON_ALWAYS : self::REASON_DEFAULT_ALLOW,
                    'dangerous' => false,
                    'mode' => $mode,
                ];
            }
            if ($mode === self::MODE_SESSION && $granted) {
                return ['decision' => 'auto', 'reason' => self::REASON_SESSION, 'dangerous' => false, 'mode' => $mode];
            }
        }

        return [
            'decision' => 'ask',
            'reason' => $dangerous ? self::REASON_FORCED_APPROVAL : self::REASON_APPROVAL,
            'dangerous' => $dangerous,
            'mode' => $mode,
        ];
    }

    /** 承認成功時に呼ぶ。sessionモードなら同一スコープ内の再実行を自動許可する */
    public function recordApprovalGrant(int $userId, ToolInterface $tool, string $scopeType, string $scopeId): void
    {
        if ($tool->dangerous()) {
            return;
        }
        if ($this->effectiveMode($userId, $tool) !== self::MODE_SESSION) {
            return;
        }
        $this->grantSession($userId, $tool->key(), $scopeType, $scopeId);
    }

    /**
     * ユーザー操作による権限モード変更。コントローラ（認証・CSRF済み）からのみ呼ばれること。
     */
    public function setMode(int $userId, string $toolKey, string $mode): void
    {
        if (!in_array($mode, [self::MODE_ASK, self::MODE_SESSION, self::MODE_ALWAYS], true)) {
            throw new \InvalidArgumentException('不正な権限モードです');
        }
        $row = $this->toolRows->findByKey($toolKey);
        if ($row === null) {
            throw new \InvalidArgumentException('ツールが見つかりません');
        }
        $existing = $this->permissions->findMode($userId, $toolKey);
        $oldMode = $existing !== null ? (string)$existing['mode'] : null;

        // 安全側の既定値と同じ設定なら行を持たない（履歴だけ残す）
        $defaultMode = $this->defaultMode((string)$row['permission_level']);
        if ($mode === $defaultMode) {
            $this->permissions->deleteMode($userId, $toolKey);
        } else {
            $this->permissions->upsertMode($userId, $toolKey, $mode, $this->hashForRow($row));
        }

        if ($oldMode !== $mode) {
            $this->permissions->addHistory($userId, $toolKey, $oldMode, $mode);
        }
        // セッション許可はモード変更で全て破棄する（昇格直後の残留を防ぐ）
        $this->clearSessionGrantsForTool($userId, $toolKey);
    }

    /** 定義変更・サーバー変更時に全ユーザーの権限を失効させる */
    public function revokeForTools(array $toolKeys): void
    {
        $this->permissions->deleteForTools($toolKeys);
    }

    /** @return array<string, array{mode:string, dangerous:bool, permission_level:string}> UI表示用 */
    public function overviewForUser(int $userId, array $toolsByKey): array
    {
        $userRows = $this->permissions->allForUser($userId);
        $out = [];
        foreach ($toolsByKey as $key => $tool) {
            /** @var ToolInterface $tool */
            $row = $this->toolRows->findByKey($key);
            $permRow = $userRows[$key] ?? null;
            $valid = $permRow !== null
                && $row !== null
                && (string)($permRow['definition_hash'] ?? '') === $this->hashForRow($row);
            $mode = $valid
                ? (string)$permRow['mode']
                : ($row !== null ? $this->defaultMode((string)$row['permission_level']) : self::MODE_ASK);
            $out[$key] = [
                'mode' => $mode,
                'explicit' => $valid,
                'dangerous' => $tool->dangerous(),
                'permission_level' => $row !== null ? (string)$row['permission_level'] : 'approval',
            ];
        }

        return $out;
    }

    /** ツール定義行から指紋を計算する（スキーマ・参照先の変更を検出） */
    public function hashForRow(array $row): string
    {
        return hash('sha256', implode('|', [
            (string)($row['tool_key'] ?? ''),
            (string)($row['input_schema_json'] ?? ''),
            (string)($row['implementation_type'] ?? ''),
            (string)($row['implementation_ref'] ?? ''),
        ]));
    }

    private function effectiveMode(int $userId, ToolInterface $tool): string
    {
        $row = $this->toolRows->findByKey($tool->key());
        $permRow = $this->permissions->findMode($userId, $tool->key());
        if ($permRow !== null && $row !== null) {
            // 定義変更後の古い権限は無効（安全側のaskへ倒す）
            if ((string)($permRow['definition_hash'] ?? '') !== $this->hashForRow($row)) {
                return self::MODE_ASK;
            }

            return (string)$permRow['mode'];
        }

        return $row !== null ? $this->defaultMode((string)$row['permission_level']) : self::MODE_ASK;
    }

    /** permission_levelを既定モードへ写像。safeは従来通り自動実行（常時許可相当） */
    private function defaultMode(string $permissionLevel): string
    {
        return $permissionLevel === 'safe' ? self::MODE_ALWAYS : self::MODE_ASK;
    }

    private function hasUserRow(int $userId, string $toolKey): bool
    {
        return $this->permissions->findMode($userId, $toolKey) !== null;
    }

    private function grantKey(int $userId, string $toolKey, string $scopeType, string $scopeId): string
    {
        return $userId . '|' . $toolKey . '|' . $scopeType . '|' . $scopeId;
    }

    private function hasSessionGrant(int $userId, string $toolKey, string $scopeType, string $scopeId): bool
    {
        $grants = $_SESSION['tool_session_grants'] ?? [];

        return isset($grants[$this->grantKey($userId, $toolKey, $scopeType, $scopeId)]);
    }

    private function grantSession(int $userId, string $toolKey, string $scopeType, string $scopeId): void
    {
        if (!isset($_SESSION['tool_session_grants']) || !is_array($_SESSION['tool_session_grants'])) {
            $_SESSION['tool_session_grants'] = [];
        }
        $_SESSION['tool_session_grants'][$this->grantKey($userId, $toolKey, $scopeType, $scopeId)] = time();
    }

    private function clearSessionGrantsForTool(int $userId, string $toolKey): void
    {
        $grants = $_SESSION['tool_session_grants'] ?? [];
        if (!is_array($grants)) {
            return;
        }
        $prefix = $userId . '|' . $toolKey . '|';
        foreach (array_keys($grants) as $key) {
            if (str_starts_with((string)$key, $prefix)) {
                unset($_SESSION['tool_session_grants'][$key]);
            }
        }
    }

    /** テスト用: セッション許可の状態を直接確認する */
    public function hasSessionGrantForTest(int $userId, string $toolKey, string $scopeType, string $scopeId): bool
    {
        return $this->hasSessionGrant($userId, $toolKey, $scopeType, $scopeId);
    }
}
