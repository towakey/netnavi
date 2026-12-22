<header class="page-header compact">
    <div>
        <p class="eyebrow">LINK ESTABLISHED</p>
        <h1>Chat</h1>
        <p class="muted">
            <?= e($personality['name'] ?? 'NETNAVI') ?> / 使用モデル（chat）: <code><?= e($chatModel['model_id'] ?? 'model未設定') ?></code>
        </p>
        <details class="chat-tools-detail">
            <summary>利用可能なツール（<?= count($enabledTools) ?>件）</summary>
            <ul class="compact-list">
                <?php foreach ($enabledTools as $tool): ?>
                    <li>
                        <span><strong><?= e($tool['name']) ?></strong><?= $tool['approval'] ? '<span class="memory-badge">承認必須</span>' : '' ?></span>
                        <span><?= e(str_limit($tool['description'], 100)) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    </div>
    <a class="secondary-button" href="chat.php?new=1">新規チャット</a>
</header>

<section class="chat-layout">
    <aside class="conversation-list card">
        <h2>Conversations</h2>
        <?php if ($conversations === []): ?>
            <p class="muted">まだ会話がありません。</p>
        <?php endif; ?>
        <?php foreach ($conversations as $conversation): ?>
            <a class="conversation-item <?= $activeConversation !== null && (int)$activeConversation['id'] === (int)$conversation['id'] ? 'active' : '' ?>"
               href="chat.php?conversation=<?= e($conversation['id']) ?>">
                <span><?= e($conversation['title']) ?></span>
                <small><?= e($conversation['last_message_at'] ?? $conversation['updated_at']) ?></small>
            </a>
        <?php endforeach; ?>
    </aside>

    <section class="chat-terminal card">
        <div class="terminal-header">
            <div>
                <strong><?= e($activeConversation['title'] ?? 'New Session') ?></strong>
                <small> secure local channel</small>
            </div>
            <span class="terminal-status"><i></i> READY</span>
        </div>

        <div id="message-list" class="message-list" aria-live="polite">
            <?php if ($messages === []): ?>
                <div class="empty-chat">
                    <div class="core-ring small"><span></span></div>
                    <p>NETNAVIへの最初のメッセージを送信してください。</p>
                </div>
            <?php endif; ?>
            <?php foreach ($messages as $message): ?>
                <article class="message <?= e($message['role']) ?>">
                    <div class="message-meta">
                        <span><?= $message['role'] === 'user' ? e($user['display_name']) : e($personality['name'] ?? 'NETNAVI') ?></span>
                        <time><?= e($message['created_at']) ?></time>
                    </div>
                    <div class="message-body"><?php
                        // assistantはクライアント側でMarkdown再描画するため生の改行を残す。
                        // （nl2brするとtextContent取得時に改行が失われる）
                        echo $message['role'] === 'assistant' ? e($message['content']) : nl2br(e($message['content']));
                    ?></div>
                </article>
            <?php endforeach; ?>
        </div>

        <?php if ($pendingApproval !== null): ?>
            <div id="approval-card" class="approval-card chat-approval" data-run-id="<?= e($pendingApproval['run_id']) ?>">
                <h3>ツール実行の承認待ち</h3>
                <p>NETNAVIが以下の操作を実行しようとしています。内容を確認してください。</p>
                <dl class="definition-list">
                    <dt>ツール</dt>
                    <dd><code><?= e($pendingApproval['tool']) ?></code></dd>
                    <dt>入力</dt>
                    <dd><pre class="approval-input"><?= e(json_encode($pendingApproval['input'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></pre></dd>
                    <?php if ($pendingApproval['expires_at'] !== null): ?>
                        <dt>承認期限</dt>
                        <dd><?= e($pendingApproval['expires_at']) ?></dd>
                    <?php endif; ?>
                </dl>
                <div class="skill-actions">
                    <button class="primary-button" type="button" data-decision="approve">承認して実行</button>
                    <button class="secondary-button" type="button" data-decision="reject">拒否（実行しないで続行）</button>
                    <button class="secondary-button" type="button" data-decision="cancel">キャンセル</button>
                </div>
            </div>
        <?php endif; ?>

        <form id="chat-form" class="chat-form">
            <input type="hidden" id="conversation-id" value="<?= e($activeConversation['id'] ?? '') ?>">
            <label class="sr-only" for="chat-input">メッセージ</label>
            <textarea id="chat-input" rows="3" maxlength="8000" placeholder="NETNAVIへメッセージを入力…（Ctrl+Enterで送信）" required></textarea>
            <button id="chat-submit" class="primary-button" type="submit">送信</button>
        </form>
        <p id="chat-error" class="chat-error" role="alert"></p>
    </section>
</section>

<template id="message-template">
    <article class="message">
        <div class="message-meta"><span></span><time></time></div>
        <div class="message-body"></div>
    </article>
</template>
