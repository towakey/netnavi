<header class="page-header">
    <div>
        <p class="eyebrow">TOOL MANAGER</p>
        <h1>Tools</h1>
        <p class="muted">ChatとAgentが利用できるツールの有効化と実行権限を管理します。MCPサーバー本体の登録・接続確認は <a href="mcp.php">MCP</a> で行います。</p>
    </div>
</header>

<section class="card">
    <h2>Tool Manager</h2>
    <p class="muted">権限モードはツールごとに変更できます。「強制確認」のツールは危険な操作のため、常時許可に設定しても毎回確認が入ります。AIは権限を変更できません。</p>
    <div class="task-table-wrapper">
        <table class="task-table">
            <thead>
                <tr>
                    <th>ツール</th>
                    <th>提供元</th>
                    <th>権限モード</th>
                    <th>最終実行</th>
                    <th>状態</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tools as $tool): ?>
                    <?php $overview = $permissionOverview[$tool['tool_key']] ?? null; ?>
                    <tr>
                        <td>
                            <code><?= e($tool['tool_key']) ?></code><br><?= e($tool['name']) ?>
                            <br><span class="muted"><?= e(str_limit((string)$tool['description'], 90)) ?></span>
                        </td>
                        <td><?= $tool['implementation_type'] === 'mcp' ? 'MCP' : '組み込み' ?></td>
                        <td>
                            <?php if ($overview !== null && $overview['dangerous']): ?>
                                <span class="memory-badge status-failed">強制確認</span><br>
                            <?php endif; ?>
                            <form method="post" action="tools.php" class="permission-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="tool_key" value="<?= e($tool['tool_key']) ?>">
                                <select name="mode">
                                    <?php foreach ($modeLabels as $modeValue => $modeLabel): ?>
                                        <option value="<?= e($modeValue) ?>" <?= $overview !== null && $overview['mode'] === $modeValue ? 'selected' : '' ?>><?= e($modeLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="secondary-button" type="submit" name="action" value="set_permission">変更</button>
                            </form>
                        </td>
                        <td><?= isset($lastToolUse[$tool['tool_key']]) ? e($lastToolUse[$tool['tool_key']]) : '<span class="muted">—</span>' ?></td>
                        <td><?= (int)$tool['enabled'] === 1 ? '有効' : '無効' ?></td>
                        <td>
                            <form method="post" action="tools.php">
                                <?= csrf_field() ?>
                                <input type="hidden" name="tool_row_id" value="<?= e($tool['id']) ?>">
                                <input type="hidden" name="enabled" value="<?= (int)$tool['enabled'] === 1 ? '0' : '1' ?>">
                                <button class="secondary-button" type="submit" name="action" value="toggle_tool"><?= (int)$tool['enabled'] === 1 ? '無効化' : '有効化' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($permissionHistory !== []): ?>
        <h3>権限変更履歴</h3>
        <ul class="run-step-list">
            <?php foreach ($permissionHistory as $entry): ?>
                <li>
                    <span class="muted"><?= e($entry['created_at']) ?></span>
                    <code><?= e($entry['tool_key']) ?></code>:
                    <?= $entry['old_mode'] !== null ? e($modeLabels[$entry['old_mode']] ?? $entry['old_mode']) . ' → ' : '' ?><?= e($modeLabels[$entry['new_mode']] ?? $entry['new_mode']) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
