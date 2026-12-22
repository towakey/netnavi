<header class="page-header">
    <div>
        <p class="eyebrow">IMPROVEMENT FEEDBACK</p>
        <h1>Feedback</h1>
        <p class="muted">LLMがうまくいかなかったと判断した動作と推定原因の記録です。改善修正の材料として確認できます。</p>
    </div>
</header>

<section class="card feedback-devin-card">
    <h2>Devin連携</h2>
    <p class="muted">この読み取り専用URLをDevinのsecret <code>NETNAVI_FEEDBACK_URL</code> として保存すると、以後は「Feedbackを見て」と指示するだけでDevinが未対応項目を直接確認できます。URLを知っている人はFeedback内容を読めるため、共有先はDevinだけにしてください。</p>
    <pre class="cron-command"><code><?= e($devinApiUrl) ?></code></pre>
    <form method="post" action="feedback.php" class="feedback-actions">
        <?= csrf_field() ?>
        <button class="secondary-button" type="submit" name="action" value="regenerate_api_token" data-confirm="Devin連携URLを再発行します。以前のURLは使えなくなります。">URLを再発行</button>
    </form>
</section>

<section class="memory-list">
    <?php if ($items === []): ?>
        <article class="card">
            <h2>記録はまだありません</h2>
            <p class="muted">ChatやAgentで明確な失敗があると、LLMがここへ記録します。</p>
        </article>
    <?php endif; ?>

    <?php foreach ($items as $item): ?>
        <?php $isResolved = $item['status'] === 'resolved'; ?>
        <details class="card memory-card feedback-card">
            <summary>
                <span class="feedback-summary-wrap">
                    <span class="memory-badge"><?= e($operationLabels[$item['operation']] ?? $item['operation']) ?></span>
                    <span class="memory-badge <?= $isResolved ? 'status-completed' : 'status-pending' ?>"><?= e($statusLabels[$item['status']] ?? $item['status']) ?></span>
                    <span class="memory-title"><?= e(str_limit((string)$item['observed_issue'], 120)) ?></span>
                </span>
                <time class="feedback-time"><?= e($item['created_at']) ?></time>
            </summary>
            <div class="memory-content feedback-detail">
                <h2>状態</h2>
                <p>
                    <?= e($statusLabels[$item['status']] ?? $item['status']) ?>
                    <?php if ($isResolved && $item['resolved_at'] !== null): ?>
                        <span class="muted">（<?= e($item['resolved_at']) ?>）</span>
                    <?php endif; ?>
                </p>
                <form method="post" action="feedback.php" class="feedback-actions">
                    <?= csrf_field() ?>
                    <input type="hidden" name="feedback_id" value="<?= e($item['id']) ?>">
                    <input type="hidden" name="status" value="<?= $isResolved ? 'open' : 'resolved' ?>">
                    <button class="secondary-button" type="submit" name="action" value="update_status"><?= $isResolved ? '未対応に戻す' : '対応済みにする' ?></button>
                </form>
                <h2>うまくいかなかった内容</h2>
                <p><?= nl2br(e($item['observed_issue'])) ?></p>
                <h2>推定される原因</h2>
                <p><?= nl2br(e($item['suspected_cause'])) ?></p>
            </div>
        </details>
    <?php endforeach; ?>
</section>
