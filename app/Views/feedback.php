<header class="page-header">
    <div>
        <p class="eyebrow">IMPROVEMENT FEEDBACK</p>
        <h1>Feedback</h1>
        <p class="muted">LLMがうまくいかなかったと判断した動作と推定原因の記録です。改善修正の材料として確認できます。</p>
    </div>
</header>

<section class="memory-list">
    <?php if ($items === []): ?>
        <article class="card">
            <h2>記録はまだありません</h2>
            <p class="muted">ChatやAgentで明確な失敗があると、LLMがここへ記録します。</p>
        </article>
    <?php endif; ?>

    <?php foreach ($items as $item): ?>
        <details class="card memory-card feedback-card">
            <summary>
                <span class="feedback-summary-wrap">
                    <span class="memory-badge"><?= e($operationLabels[$item['operation']] ?? $item['operation']) ?></span>
                    <span class="memory-title"><?= e(str_limit((string)$item['observed_issue'], 120)) ?></span>
                </span>
                <time class="feedback-time"><?= e($item['created_at']) ?></time>
            </summary>
            <div class="memory-content feedback-detail">
                <h2>うまくいかなかった内容</h2>
                <p><?= nl2br(e($item['observed_issue'])) ?></p>
                <h2>推定される原因</h2>
                <p><?= nl2br(e($item['suspected_cause'])) ?></p>
            </div>
        </details>
    <?php endforeach; ?>
</section>
