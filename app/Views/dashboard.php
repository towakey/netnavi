<header class="page-header">
    <div>
        <p class="eyebrow">SYSTEM ONLINE</p>
        <h1>Dashboard</h1>
        <p class="muted">NETNAVIの状態を確認できます。</p>
    </div>
    <a class="primary-button" href="chat.php?new=1">新しい会話</a>
</header>

<section class="stat-grid">
    <article class="stat-card">
        <span>Conversations</span>
        <strong><?= e($conversationCount) ?></strong>
        <small>保存された会話</small>
    </article>
    <article class="stat-card">
        <span>Messages</span>
        <strong><?= e($messageCount) ?></strong>
        <small>会話メッセージ</small>
    </article>
    <article class="stat-card">
        <span>API Tokens</span>
        <strong><?= e(number_format((float)$usageTotals['tokens'])) ?></strong>
        <small><?= e((int)$usageTotals['requests']) ?> requests</small>
    </article>
    <article class="stat-card">
        <span>Estimated Cost</span>
        <strong>$<?= e(number_format((float)$usageTotals['cost'], 6)) ?></strong>
        <small>記録ベースの推定値</small>
    </article>
</section>

<section class="dashboard-grid">
    <article class="card">
        <h2>Agent Core</h2>
        <dl class="definition-list">
            <dt>人格名</dt>
            <dd><?= e($personality['name'] ?? '未設定') ?></dd>
            <dt>口調</dt>
            <dd><?= e(str_limit((string)($personality['tone'] ?? ''), 90)) ?></dd>
            <dt>FTS5</dt>
            <dd><?= $ftsEnabled ? '利用可能' : '利用不可（Phase 2で代替検索）' ?></dd>
        </dl>
    </article>
    <article class="card">
        <h2>Model Routing</h2>
        <dl class="definition-list">
            <dt>通常会話</dt>
            <dd><?= e($chatModel['display_name'] ?? '未設定') ?></dd>
            <dt>Model ID</dt>
            <dd><code><?= e($chatModel['model_id'] ?? '-') ?></code></dd>
            <dt>無料モデル</dt>
            <dd><?= !empty($chatModel['is_free']) ? 'はい' : 'いいえ / 未設定' ?></dd>
        </dl>
        <a class="secondary-button" href="settings.php">モデル設定を変更</a>
    </article>
    <article class="card">
        <h2>Schedule</h2>
        <p><strong><?= e($upcomingScheduleCount) ?></strong> 件の今後の予定</p>
        <?php if ($upcomingSchedules === []): ?>
            <p class="muted">まだ予定はありません。</p>
        <?php else: ?>
            <ul class="compact-list">
                <?php foreach ($upcomingSchedules as $schedule): ?>
                    <li>
                        <span><?= e(substr((string)$schedule['start_at'], 0, 10)) ?> <?= e(App\Services\ScheduleService::timeLabel($schedule)) ?></span>
                        <strong><?= e($schedule['title']) ?></strong>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <a class="secondary-button" href="schedule.php">予定を管理</a>
    </article>
    <article class="card">
        <h2>Task Scheduler</h2>
        <?php
        $pendingTaskCount = 0;
        $failedTaskCount = 0;
        foreach ($tasks as $task) {
            if ($task['status'] === 'pending') {
                $pendingTaskCount++;
            }
            if ($task['status'] === 'failed') {
                $failedTaskCount++;
            }
        }
        ?>
        <dl class="definition-list">
            <dt>待機中</dt>
            <dd><?= e($pendingTaskCount) ?> 件</dd>
            <dt>失敗</dt>
            <dd><?= e($failedTaskCount) ?> 件</dd>
        </dl>
        <p class="muted">Cron設定後に予定確認タスクが自動実行されます。</p>
        <a class="secondary-button" href="tasks.php">タスクを確認</a>
    </article>
</section>

<section class="card phase-card">
    <h2>実装範囲</h2>
    <p>現在は基盤、認証、OpenRouterチャット、会話履歴、人格設定、モデル設定、API使用量記録、長期記憶、ローカルSkill Center、予定管理、Web通知、定期タスク基盤を利用できます。Agent Loop、Marketplace、MCPは後続フェーズで有効化します。</p>
</section>
