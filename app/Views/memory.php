<header class="page-header">
    <div>
        <p class="eyebrow">LONG-TERM MEMORY</p>
        <h1>Memory</h1>
        <p class="muted">会話から抽出された記憶と手動メモを管理します。有効な記憶だけがチャットへ反映されます。自動抽出の使用モデル（memory）: <code><?= e($memoryModel['model_id'] ?? 'model未設定') ?></code></p>
    </div>
</header>

<section class="card memory-create-card">
    <h2>記憶を手動追加</h2>
    <form method="post" action="memory.php" class="memory-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <div class="memory-form-grid">
            <label>カテゴリ
                <select name="category" required>
                    <?php foreach ($categoryLabels as $value => $label): ?>
                        <option value="<?= e($value) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>重要度
                <input type="number" name="importance" min="1" max="5" value="4" required>
            </label>
            <label>タイトル
                <input type="text" name="title" maxlength="120" required placeholder="例: 好きな配色">
            </label>
        </div>
        <label>内容
            <textarea name="content" rows="3" maxlength="4000" required placeholder="将来の会話で使いたい情報を記録"></textarea>
        </label>
        <input type="hidden" name="confidence" value="1">
        <button class="primary-button" type="submit">記憶を追加</button>
    </form>
</section>

<nav class="memory-filter" aria-label="記憶ステータスフィルタ">
    <a class="<?= $activeFilter === null ? 'active' : '' ?>" href="memory.php">すべて <?= e(array_sum($counts)) ?></a>
    <?php foreach ($statusLabels as $value => $label): ?>
        <a class="<?= $activeFilter === $value ? 'active' : '' ?>" href="memory.php?status=<?= e($value) ?>">
            <?= e($label) ?> <?= e($counts[$value] ?? 0) ?>
        </a>
    <?php endforeach; ?>
</nav>

<section class="memory-list">
    <?php if ($memories === []): ?>
        <article class="card empty-memory">
            <h2>記憶はまだありません</h2>
            <p class="muted">チャットで好みやプロジェクトについて話すと候補が作成されます。手動でも追加できます。</p>
        </article>
    <?php endif; ?>

    <?php foreach ($memories as $memory): ?>
        <details class="card memory-card" <?= $memory['status'] === 'candidate' ? 'open' : '' ?>>
            <summary>
                <span class="memory-title"><?= e($memory['title']) ?></span>
                <span class="memory-meta">
                    <span class="memory-badge"><?= e($categoryLabels[$memory['category']] ?? $memory['category']) ?></span>
                    <span class="memory-badge status-<?= e($memory['status']) ?>"><?= e($statusLabels[$memory['status']] ?? $memory['status']) ?></span>
                    <span>重要度 <?= e($memory['importance']) ?></span>
                    <span>確度 <?= e(number_format((float)$memory['confidence'], 2)) ?></span>
                </span>
            </summary>

            <div class="memory-content"><?= nl2br(e($memory['content'])) ?></div>
            <p class="muted memory-source">
                来源: <?= e($memory['source_type']) ?><?= $memory['source_id'] ? ' #' . e($memory['source_id']) : '' ?>
                / 更新: <?= e($memory['updated_at']) ?>
                / 確認: <?= e($memory['last_confirmed_at'] ?? '-') ?>
            </p>

            <form method="post" action="memory.php" class="memory-form memory-edit-form">
                <?= csrf_field() ?>
                <input type="hidden" name="memory_id" value="<?= e($memory['id']) ?>">
                <div class="memory-form-grid">
                    <label>カテゴリ
                        <select name="category" required>
                            <?php foreach ($categoryLabels as $value => $label): ?>
                                <option value="<?= e($value) ?>" <?= $memory['category'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>ステータス
                        <select name="status" required>
                            <?php foreach ($statusLabels as $value => $label): ?>
                                <option value="<?= e($value) ?>" <?= $memory['status'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>重要度
                        <input type="number" name="importance" min="1" max="5" value="<?= e($memory['importance']) ?>" required>
                    </label>
                    <label>確度
                        <input type="number" name="confidence" min="0" max="1" step="0.05" value="<?= e($memory['confidence']) ?>" required>
                    </label>
                </div>
                <label>タイトル
                    <input type="text" name="title" maxlength="120" value="<?= e($memory['title']) ?>" required>
                </label>
                <label>内容
                    <textarea name="content" rows="4" maxlength="4000" required><?= e($memory['content']) ?></textarea>
                </label>
                <div class="memory-actions">
                    <button class="primary-button" type="submit" name="action" value="update">保存</button>
                    <label class="inline-check danger-check">
                        <input type="checkbox" name="confirm_delete" value="1"> 削除を確認
                    </label>
                    <button class="secondary-button danger-button" type="submit" name="action" value="delete">削除</button>
                </div>
            </form>
        </details>
    <?php endforeach; ?>
</section>
