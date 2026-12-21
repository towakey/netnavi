<header class="page-header">
    <div>
        <p class="eyebrow">TASK SCHEDULER</p>
        <h1>Tasks</h1>
        <p class="muted">定期実行タスクの状態を確認・停止・再開できます。実際の実行はCronで行われます。 <a href="settings.php#settings-cron">Cron登録案内</a></p>
    </div>
</header>

<section class="memory-list">
    <?php if ($tasks === []): ?>
        <article class="card empty-memory">
            <h2>タスクはまだありません</h2>
            <p class="muted">この画面を開くと、予定確認の定期タスクが自動登録されます。</p>
        </article>
    <?php endif; ?>

    <?php foreach ($tasks as $task): ?>
        <details class="card memory-card task-card" <?= in_array($task['status'], ['pending', 'failed'], true) ? 'open' : '' ?>>
            <summary>
                <span class="memory-title">
                    <?= e($task['task_name']) ?><br>
                    <small class="muted">次回: <?= e($task['next_run_at'] ?? '-') ?> / 最終: <?= e($task['last_run_at'] ?? '-') ?></small>
                </span>
                <span class="memory-meta">
                    <span class="memory-badge status-<?= e($task['status']) ?>"><?= e($statusLabels[$task['status']] ?? $task['status']) ?></span>
                    <span class="memory-badge"><?= e($task['recurrence_rule'] ?? 'once') ?></span>
                    <span>試行 <?= e($task['attempts']) ?>/<?= e($task['max_attempts']) ?></span>
                </span>
            </summary>

            <div class="skill-detail">
                <dl class="definition-list skill-meta">
                    <dt>種別</dt>
                    <dd><code><?= e($task['task_type']) ?></code></dd>
                    <dt>優先度</dt>
                    <dd><?= e($task['priority']) ?></dd>
                    <dt>ロック</dt>
                    <dd><?= e($task['locked_at'] ?? '-') ?><?= $task['locked_by'] ? ' / ' . e($task['locked_by']) : '' ?></dd>
                </dl>
                <form class="skill-actions" method="post" action="tasks.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="task_id" value="<?= e($task['id']) ?>">
                    <?php if ($task['status'] === 'pending'): ?>
                        <button class="primary-button" type="submit" name="action" value="run_now">今すぐ実行待ちにする</button>
                        <button class="secondary-button" type="submit" name="action" value="cancel">停止</button>
                    <?php endif; ?>
                    <?php if ($task['status'] === 'failed'): ?>
                        <button class="primary-button" type="submit" name="action" value="run_now">再試行</button>
                    <?php endif; ?>
                    <?php if (in_array($task['status'], ['cancelled', 'completed'], true)): ?>
                        <button class="secondary-button" type="submit" name="action" value="reactivate">再開</button>
                    <?php endif; ?>
                    <?php if ($task['status'] === 'running'): ?>
                        <span class="muted">実行中です。次回Cronまで待っても変わらない場合はログを確認してください。</span>
                    <?php endif; ?>
                </form>
            </div>
        </details>
    <?php endforeach; ?>
</section>

<section class="card task-history-card">
    <h2>実行履歴</h2>
    <?php if ($executions === []): ?>
        <p class="muted">まだ実行履歴はありません。</p>
    <?php else: ?>
        <div class="task-table-wrapper">
            <table class="task-table">
                <thead>
                    <tr>
                        <th>タスク</th>
                        <th>状態</th>
                        <th>開始</th>
                        <th>終了</th>
                        <th>結果 / エラー</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($executions as $execution): ?>
                        <tr>
                            <td><?= e($execution['task_name']) ?></td>
                            <td><code><?= e($execution['status']) ?></code></td>
                            <td><?= e($execution['started_at']) ?></td>
                            <td><?= e($execution['finished_at'] ?? '-') ?></td>
                            <td><?= e(str_limit((string)($execution['error_message'] ?: $execution['result'] ?: '-'), 120)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
