<header class="page-header">
    <div>
        <p class="eyebrow">MCP MANAGER</p>
        <h1>MCP</h1>
        <p class="muted">外部MCPサーバー（Streamable HTTP）を登録し、ツールをAgentから利用できるようにします。MCPツールは常に承認必須で実行されます。</p>
    </div>
</header>

<section class="card">
    <h2>サーバー登録</h2>
    <form method="post" action="mcp.php" class="memory-form-grid">
        <?= csrf_field() ?>
        <label>サーバー名
            <input type="text" name="name" required maxlength="80" placeholder="例: my-mcp-server">
        </label>
        <label>エンドポイントURL
            <input type="url" name="endpoint" required maxlength="500" placeholder="https://example.com/mcp">
        </label>
        <label>認証方式
            <select name="auth_type">
                <option value="none">なし</option>
                <option value="bearer">Bearerトークン</option>
            </select>
        </label>
        <label>トークン（bearerの場合）
            <input type="password" name="token" maxlength="500" autocomplete="off">
        </label>
        <div class="full-span">
            <button class="primary-button" type="submit" name="action" value="add">登録</button>
        </div>
    </form>
    <p class="muted">対応トランスポートはStreamable HTTPのみです。stdio/sseは現時点では利用できません。トークンは暗号化して保存され、画面へ再表示されません。</p>
</section>

<section class="memory-list">
    <?php if ($servers === []): ?>
        <article class="card empty-memory">
            <h2>サーバーはまだありません</h2>
            <p class="muted">MCPサーバーを登録すると、ツール一覧を取得してAgentから利用できます。</p>
        </article>
    <?php endif; ?>

    <?php foreach ($servers as $server): ?>
        <details class="card memory-card" <?= (int)$server['enabled'] === 1 ? 'open' : '' ?>>
            <summary>
                <span class="memory-title">
                    <?= e($server['name']) ?><br>
                    <small class="muted"><?= e($server['endpoint']) ?></small>
                </span>
                <span class="memory-meta">
                    <span class="memory-badge status-<?= e($server['status'] === 'connected' ? 'completed' : ($server['status'] === 'error' ? 'failed' : 'pending')) ?>"><?= e($statusLabels[$server['status']] ?? $server['status']) ?></span>
                    <span class="memory-badge"><?= (int)$server['enabled'] === 1 ? '有効' : '無効' ?></span>
                    <span><?= count($mcpTools[(int)$server['id']] ?? []) ?> ツール</span>
                </span>
            </summary>

            <div class="skill-detail">
                <dl class="definition-list skill-meta">
                    <dt>認証</dt>
                    <dd><?= e($server['auth_type']) ?></dd>
                    <dt>最終接続</dt>
                    <dd><?= e($server['last_connected_at'] ?? '-') ?></dd>
                    <?php if ($server['last_error'] !== null && $server['last_error'] !== ''): ?>
                        <dt>エラー</dt>
                        <dd><?= e($server['last_error']) ?></dd>
                    <?php endif; ?>
                </dl>

                <?php $serverTools = $mcpTools[(int)$server['id']] ?? []; ?>
                <?php if ($serverTools !== []): ?>
                    <h3>同期済みツール</h3>
                    <ul class="compact-list">
                        <?php foreach ($serverTools as $tool): ?>
                            <li>
                                <span><code><?= e($tool['tool_key']) ?></code><?= (int)$tool['enabled'] === 1 ? '' : '（無効）' ?></span>
                                <strong><?= e($tool['name']) ?></strong>
                                <span><?= e(str_limit((string)$tool['description'], 120)) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <form class="skill-actions" method="post" action="mcp.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="server_id" value="<?= e($server['id']) ?>">
                    <button class="primary-button" type="submit" name="action" value="test_sync">接続確認・ツール同期</button>
                    <input type="hidden" name="enabled" value="<?= (int)$server['enabled'] === 1 ? '0' : '1' ?>">
                    <button class="secondary-button" type="submit" name="action" value="toggle"><?= (int)$server['enabled'] === 1 ? '無効化' : '有効化' ?></button>
                    <label class="inline-check danger-check"><input type="checkbox" name="confirm_delete" value="1"> 削除を確認</label>
                    <button class="secondary-button" type="submit" name="action" value="delete">削除</button>
                </form>
            </div>
        </details>
    <?php endforeach; ?>
</section>
