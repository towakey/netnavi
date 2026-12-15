<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class MemoryRepository
{
    public const CATEGORIES = ['profile', 'preference', 'project', 'experience', 'knowledge', 'routine'];
    public const STATUSES = ['candidate', 'active', 'archived', 'contradicted'];

    private ?bool $ftsAvailable = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(
        int $userId,
        string $category,
        string $title,
        string $content,
        string $sourceType = 'manual',
        ?int $sourceId = null,
        int $importance = 3,
        float $confidence = 1.0,
        string $status = 'active'
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO memories (
                user_id, category, title, content, source_type, source_id,
                importance, confidence, status, last_confirmed_at
             ) VALUES (
                :user_id, :category, :title, :content, :source_type, :source_id,
                :importance, :confidence, :status, CURRENT_TIMESTAMP
             )'
        );
        $stmt->execute([
            'user_id' => $userId,
            'category' => $category,
            'title' => trim($title),
            'content' => trim($content),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'importance' => max(1, min(5, $importance)),
            'confidence' => max(0.0, min(1.0, $confidence)),
            'status' => $status,
        ]);

        $id = (int)$this->pdo->lastInsertId();
        $this->addHistory($id, 'created', null, trim($content), $sourceType);
        $this->syncFts($id);

        return $id;
    }

    public function updateForUser(int $id, int $userId, array $data): bool
    {
        $existing = $this->findForUser($id, $userId);
        if ($existing === null) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE memories SET
                category = :category,
                title = :title,
                content = :content,
                importance = :importance,
                confidence = :confidence,
                status = :status,
                updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute([
            'id' => $id,
            'user_id' => $userId,
            'category' => $data['category'],
            'title' => trim((string)$data['title']),
            'content' => trim((string)$data['content']),
            'importance' => max(1, min(5, (int)$data['importance'])),
            'confidence' => max(0.0, min(1.0, (float)$data['confidence'])),
            'status' => $data['status'],
        ]);

        $this->addHistory(
            $id,
            'updated',
            (string)$existing['content'],
            trim((string)$data['content']),
            'manual edit'
        );
        $this->syncFts($id);

        return true;
    }

    public function integrate(int $id, int $userId, string $content, int $importance, float $confidence, string $status, string $reason): void
    {
        $existing = $this->findForUser($id, $userId);
        if ($existing === null) {
            throw new \RuntimeException('統合対象の記憶が見つかりません。');
        }

        $stmt = $this->pdo->prepare(
            'UPDATE memories SET
                content = :content,
                importance = :importance,
                confidence = :confidence,
                status = :status,
                last_confirmed_at = CURRENT_TIMESTAMP,
                updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute([
            'id' => $id,
            'user_id' => $userId,
            'content' => $content,
            'importance' => max(1, min(5, $importance)),
            'confidence' => max(0.0, min(1.0, $confidence)),
            'status' => $status,
        ]);

        $this->addHistory($id, 'integrated', (string)$existing['content'], $content, $reason);
        $this->syncFts($id);
    }

    public function touchConfirmed(int $id, int $userId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE memories SET last_confirmed_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
    }

    public function deleteForUser(int $id, int $userId): bool
    {
        if ($this->findForUser($id, $userId) === null) {
            return false;
        }

        $this->removeFts($id);
        $stmt = $this->pdo->prepare('DELETE FROM memories WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);

        return $stmt->rowCount() > 0;
    }

    public function findForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM memories WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $memory = $stmt->fetch();

        return $memory === false ? null : $memory;
    }

    public function findByTitle(int $userId, string $category, string $title): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM memories
             WHERE user_id = :user_id AND category = :category AND title = :title
               AND status IN ('candidate', 'active')
             ORDER BY id LIMIT 1"
        );
        $stmt->execute([
            'user_id' => $userId,
            'category' => $category,
            'title' => trim($title),
        ]);
        $memory = $stmt->fetch();

        return $memory === false ? null : $memory;
    }

    public function listByUser(int $userId, ?string $status = null, int $limit = 200): array
    {
        $sql = 'SELECT * FROM memories WHERE user_id = :user_id';
        if ($status !== null) {
            $sql .= ' AND status = :status';
        }
        $sql .= ' ORDER BY updated_at DESC, id DESC LIMIT :limit';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue('user_id', $userId, PDO::PARAM_INT);
        if ($status !== null) {
            $stmt->bindValue('status', $status);
        }
        $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function countsByStatus(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT status, COUNT(*) AS count FROM memories WHERE user_id = :user_id GROUP BY status'
        );
        $stmt->execute(['user_id' => $userId]);
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($stmt->fetchAll() as $row) {
            $counts[(string)$row['status']] = (int)$row['count'];
        }

        return $counts;
    }

    public function searchActive(int $userId, string $query, int $limit = 6): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM memories
             WHERE user_id = :user_id AND status = 'active'
               AND (expires_at IS NULL OR datetime(expires_at) > datetime('now'))
             ORDER BY importance DESC, updated_at DESC
             LIMIT 100"
        );
        $stmt->execute(['user_id' => $userId]);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            return [];
        }

        $tokens = $this->keywords($query);
        $ftsIds = $this->ftsSearchIds($tokens, 30);
        $ftsRanks = array_flip($ftsIds);
        $scored = [];

        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $importance = (int)$row['importance'];
            $title = (string)$row['title'];
            $content = (string)$row['content'];
            $score = (float)$importance;
            $matched = false;

            if (isset($ftsRanks[$id])) {
                $matched = true;
                $score += 5.0 + max(0.0, 2.0 - ($ftsRanks[$id] * 0.1));
            }

            foreach ($tokens as $token) {
                if (mb_stripos($title, $token) !== false || $this->containsNgram($title, $token)) {
                    $score += 4.0;
                    $matched = true;
                }
                if (mb_stripos($content, $token) !== false || $this->containsNgram($content, $token)) {
                    $score += 2.0;
                    $matched = true;
                }
            }

            if ($importance >= 4) {
                $score += 2.0;
            } elseif (!$matched) {
                continue;
            }

            $scored[] = ['memory' => $row, 'score' => $score];
        }

        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return strcmp((string)$b['memory']['updated_at'], (string)$a['memory']['updated_at']);
            }

            return $b['score'] <=> $a['score'];
        });

        return array_column(array_slice($scored, 0, max(1, $limit)), 'memory');
    }

    public function addHistory(int $memoryId, string $action, ?string $oldContent, ?string $newContent, ?string $reason): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO memory_history (memory_id, action, old_content, new_content, reason)
             VALUES (:memory_id, :action, :old_content, :new_content, :reason)'
        );
        $stmt->execute([
            'memory_id' => $memoryId,
            'action' => mb_substr($action, 0, 40),
            'old_content' => $oldContent,
            'new_content' => $newContent,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 300),
        ]);
    }

    private function containsNgram(string $haystack, string $token, int $size = 4): bool
    {
        $length = mb_strlen($token);
        if ($length < $size + 1) {
            return false;
        }

        $windows = min(20, $length - $size + 1);
        for ($i = 0; $i < $windows; $i++) {
            if (mb_stripos($haystack, mb_substr($token, $i, $size)) !== false) {
                return true;
            }
        }

        return false;
    }

    /** @return string[] */
    private function keywords(string $query): array
    {
        $parts = preg_split('/[\s\p{P}\p{S}]+/u', trim($query)) ?: [];
        $tokens = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if (mb_strlen($part) >= 2 && !in_array($part, $tokens, true)) {
                $tokens[] = $part;
            }
        }
        if ($tokens === [] && mb_strlen(trim($query)) >= 2) {
            $tokens[] = trim($query);
        }

        return array_slice($tokens, 0, 8);
    }

    /** @param string[] $tokens */
    private function ftsSearchIds(array $tokens, int $limit): array
    {
        if ($tokens === [] || !$this->ftsAvailable()) {
            return [];
        }

        $quoted = array_map(
            static fn (string $token): string => '"' . str_replace('"', '""', $token) . '"',
            $tokens
        );

        try {
            $stmt = $this->pdo->prepare(
                'SELECT rowid FROM memory_fts WHERE memory_fts MATCH :match ORDER BY bm25(memory_fts) LIMIT :limit'
            );
            $stmt->bindValue('match', implode(' OR ', $quoted));
            $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();

            return array_map('intval', array_column($stmt->fetchAll(), 'rowid'));
        } catch (\Throwable) {
            return [];
        }
    }

    private function syncFts(int $id): void
    {
        if (!$this->ftsAvailable()) {
            return;
        }

        $stmt = $this->pdo->prepare('SELECT * FROM memories WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $memory = $stmt->fetch();
        $this->removeFts($id);
        if ($memory === false || in_array($memory['status'], ['archived', 'contradicted'], true)) {
            return;
        }

        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO memory_fts (rowid, memory_id, title, content, category)
                 VALUES (:rowid, :memory_id, :title, :content, :category)'
            );
            $insert->execute([
                'rowid' => $id,
                'memory_id' => $id,
                'title' => (string)$memory['title'],
                'content' => (string)$memory['content'],
                'category' => (string)$memory['category'],
            ]);
        } catch (\Throwable) {
            // FTSは任意機能なので本体保存を失敗させない。
        }
    }

    private function removeFts(int $id): void
    {
        if (!$this->ftsAvailable()) {
            return;
        }

        try {
            $stmt = $this->pdo->prepare('DELETE FROM memory_fts WHERE rowid = :id');
            $stmt->execute(['id' => $id]);
        } catch (\Throwable) {
            // FTSは任意機能なので本体操作を失敗させない。
        }
    }

    private function ftsAvailable(): bool
    {
        if ($this->ftsAvailable === null) {
            $stmt = $this->pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'memory_fts'");
            $stmt->execute();
            $this->ftsAvailable = $stmt->fetchColumn() !== false;
        }

        return $this->ftsAvailable;
    }
}
