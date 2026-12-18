<header class="page-header">
    <div>
        <p class="eyebrow">AGENT ENGINE</p>
        <h1>Agent</h1>
        <p class="muted">依頼内容を分析し、必要なツールを選んで実行します。影響の大きい操作は承認後にのみ実行されます。</p>
    </div>
</header>

<section class="card">
    <h2>新しい依頼</h2>
    <form method="post" action="agent.php" class="memory-form-grid">
        <?= csrf_field() ?>
        <label class="full-span">依頼内容
            <textarea name="objective" rows="3" maxlength="2000" required placeholder="例: 明日の予定を調べて、夕方に空いていれば読書の時間を登録して"></textarea>
        </label>
        <div class="full-span">
            <button class="primary-button" type="submit" name="action" value="start">実行を開始</button>
        </div>
    </form>
</section>

<?php if ($selectedRun !== null): ?>
    <section class="card">
        <div class="schedule-list-header">
            <h2>実行 #<?= e($selectedRun['id']) ?>
                <span class="memory-badge status-<?= e($selectedRun['status']) ?>"><?= e($statusLabels[$selectedRun['status']] ?? $selectedRun['status']) ?></span>
            </h2>
            <?php if (in_array($selectedRun['status'], ['waiting_approval', 'running', 'pending'], true)): ?>
                <form method="post" action="agent.php?run=<?= e($selectedRun['id']) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="run_id" value="<?= e($selectedRun['id']) ?>">
                    <button class="secondary-button" type="submit" name="action" value="cancel">キャンセル</button>
                </form>
            <?php endif; ?>
        </div>
        <p><strong><?= e($selectedRun['objective']) ?></strong></p>
        <p class="muted">開始: <?= e($selectedRun['started_at'] ?? '-') ?> / 終了: <?= e($selectedRun['finished_at'] ?? '-') ?> / ステップ: <?= e($selectedRun['current_step']) ?>/<?= e($selectedRun['max_steps']) ?></p>

        <?php if ($selectedRun['status'] === 'waiting_approval' && $pendingStep !== null): ?>
            <div class="approval-card">
                <h3>ツール実行の承認待ち</h3>
                <p>Agentが以下の操作を実行しようとしています。内容を確認してください。</p>
                <dl class="definition-list">
                    <dt>ツール</dt>
                    <dd><code><?= e($pendingStep['tool_id']) ?></code></dd>
                    <dt>入力</dt>
                    <dd><pre class="approval-input"><?= e($pendingStep['input_json']) ?></pre></dd>
                </dl>
                <form method="post" action="agent.php?run=<?= e($selectedRun['id']) ?>" class="skill-actions">
                    <?= csrf_field() ?>
                    <input type="hidden" name="run_id" value="<?= e($selectedRun['id']) ?>">
                    <button class="primary-button" type="submit" name="action" value="approve">承認して実行</button>
                    <button class="secondary-button" type="submit" name="action" value="reject">拒否（実行しないで続行）</button>
                </form>
            </div>
        <?php endif; ?>

        <?php if ($selectedRun['status'] === 'completed'): ?>
            <div class="agent-result">
                <h3>結果</h3>
                <p><?= nl2br(e((string)$selectedRun['result'])) ?></p>
            </div>
        <?php elseif ($selectedRun['status'] === 'failed'): ?>
            <div class="agent-result error">
                <h3>エラー</h3>
                <p><?= e((string)$selectedRun['error_message']) ?></p>
            </div>
        <?php endif; ?>

        <?php if ($steps !== []): ?>
            <h3>実行ステップ</h3>
            <ul class="compact-list">
                <?php foreach ($steps as $step): ?>
                    <li>
                        <span>
                            #<?= e($step['step_number']) ?> <code><?= e($step['tool_id'] ?? $step['action_type']) ?></code>
                            <?php if (!empty($step['authz_reason'])): ?>
                                <span class="muted">（<?= e($reasonLabels[$step['authz_reason']] ?? $step['authz_reason']) ?>）</span>
                            <?php endif; ?>
                            <span class="memory-badge status-<?= e($step['status'] === 'success' ? 'completed' : ($step['status'] === 'failed' ? 'failed' : 'pending')) ?>"><?= e($stepStatusLabels[$step['status']] ?? $step['status']) ?></span>
                        </span>
                        <strong><?= e(str_limit((string)$step['input_json'], 140)) ?></strong>
                        <?php if ($step['output_json'] !== null): ?>
                            <span><?= e(str_limit((string)$step['output_json'], 200)) ?></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>

<section class="card">
    <h2>実行履歴</h2>
    <?php if ($runs === []): ?>
        <p class="muted">まだ実行履歴はありません。</p>
    <?php else: ?>
        <ul class="compact-list">
            <?php foreach ($runs as $run): ?>
                <li>
                    <span>
                        <a href="agent.php?run=<?= e($run['id']) ?>">#<?= e($run['id']) ?></a>
                        <?= e($run['created_at']) ?>
                        <span class="memory-badge status-<?= e($run['status'] === 'completed' ? 'completed' : ($run['status'] === 'failed' ? 'failed' : 'pending')) ?>"><?= e($statusLabels[$run['status']] ?? $run['status']) ?></span>
                    </span>
                    <strong><?= e(str_limit((string)$run['objective'], 100)) ?></strong>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Tool Manager</h2>
    <p class="muted">Agentが利用できるツールです。権限モードはツールごとに変更できます。「強制確認」のツールは危険な操作のため、常時許可に設定しても毎回確認が入ります。AIは権限を変更できません。</p>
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
                            <form method="post" action="agent.php" class="permission-form">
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
                            <form method="post" action="agent.php">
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
