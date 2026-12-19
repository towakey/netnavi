<header class="page-header">
    <div>
        <p class="eyebrow">CONFIGURATION</p>
        <h1>Settings</h1>
        <p class="muted">人格、モデル、ログイン情報を管理します。</p>
    </div>
</header>

<section class="settings-grid">
    <form class="card settings-card" method="post" action="settings.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="personality">
        <h2>人格設定</h2>
        <?php if ($personality === null): ?>
            <p class="warning-text">有効な人格設定がありません。</p>
        <?php else: ?>
            <label>名前
                <input type="text" name="name" value="<?= e($personality['name']) ?>" required maxlength="80">
            </label>
            <label>基本人格
                <textarea name="base_personality" rows="3" required><?= e($personality['base_personality']) ?></textarea>
            </label>
            <label>口調
                <textarea name="tone" rows="2" required><?= e($personality['tone']) ?></textarea>
            </label>
            <label>応答スタイル
                <textarea name="response_style" rows="3" required><?= e($personality['response_style']) ?></textarea>
            </label>
            <label>行動方針
                <textarea name="behavior_policy" rows="3" required><?= e($personality['behavior_policy']) ?></textarea>
            </label>
            <label>ユーザーとの関係性
                <textarea name="relationship" rows="2" required><?= e($personality['relationship']) ?></textarea>
            </label>
            <label>行動上の制約
                <textarea name="behavior_constraints" rows="3" required><?= e($personality['behavior_constraints']) ?></textarea>
            </label>
            <label>追加指示
                <textarea name="custom_instructions" rows="3"><?= e($personality['custom_instructions']) ?></textarea>
            </label>
            <button class="primary-button" type="submit">人格設定を保存</button>
        <?php endif; ?>
    </form>

    <div class="settings-stack">
        <form class="card" method="post" action="settings.php" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="openrouter">
            <h2>OpenRouter APIキー</h2>
            <p>
                <?php if ($openRouterStatus['configured']): ?>
                    <span class="key-status ok">設定済み（<?= $openRouterStatus['source'] === 'database' ? 'アプリ保存' : 'env.php' ?>）</span>
                <?php else: ?>
                    <span class="key-status missing">未設定</span>
                <?php endif; ?>
            </p>
            <?php if (!$openRouterStatus['database_valid']): ?>
                <p class="warning-text">保存済みキーを復号できません。新しいキーを保存し直してください。</p>
            <?php endif; ?>
            <p class="muted">キーは暗号化してSQLiteへ保存し、画面へ再表示しません。アプリへ保存したキーは env.php より優先されます。</p>
            <label>新しいAPIキー
                <input type="password" name="openrouter_api_key" minlength="20" maxlength="300" autocomplete="off" placeholder="sk-or-...">
            </label>
            <?php if ($openRouterStatus['database_present']): ?>
                <label class="inline-check"><input type="checkbox" name="clear_key" value="1"> アプリに保存したキーを削除する</label>
            <?php endif; ?>
            <button class="primary-button" type="submit">APIキーを保存</button>
        </form>

        <form class="card" method="post" action="settings.php" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="search">
            <h2>Web検索設定</h2>
            <p class="muted">検索プロバイダーを選択できます。Brave Search APIを使う場合はAPIキーが必要です。HTML検索はキー不要ですが、検索エンジンの構造変更やブロックで利用できないことがあります。</p>
            <label>検索プロバイダー
                <select name="search_provider">
                    <?php foreach ($searchProviderStatus as $providerInfo): ?>
                        <option value="<?= e($providerInfo['id']) ?>" <?= $currentSearchProvider === $providerInfo['id'] ? 'selected' : '' ?>>
                            <?= e($providerInfo['label']) ?><?= $providerInfo['available'] ? '' : '（利用不可）' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php foreach ($searchProviderStatus as $providerInfo): ?>
                <?php if (!$providerInfo['available']): ?>
                    <p class="muted"><?= e($providerInfo['label']) ?>: <?= e($providerInfo['reason']) ?></p>
                <?php endif; ?>
            <?php endforeach; ?>
            <label>Brave Search APIキー（変更する場合のみ入力・暗号化して保存）
                <input type="password" name="brave_api_key" minlength="10" maxlength="300" autocomplete="off" placeholder="BSA...">
            </label>
            <div class="settings-actions">
                <button class="secondary-button" type="submit">検索設定を保存</button>
                <button class="secondary-button" type="submit" name="clear_brave_key" value="1" formnovalidate>Braveキーを削除</button>
            </div>
        </form>

        <form class="card" method="post" action="settings.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="models">
            <h2>モデル設定</h2>
            <p class="muted">用途別にOpenRouterのモデルを選択します。料金単価は1MトークンあたりのUSD目安です。選択時に表示名・単価・無料フラグを自動入力できます。変動価格モデルは単価0でも無料扱いにならないため、運用前にOpenRouter側の料金を確認してください。</p>
            <p class="muted">
                OpenRouterモデル一覧: <?= $availableModels === [] ? '未取得' : e(count($availableModels)) . '件' ?>
                <a href="settings.php?refresh_models=1">最新の一覧を再取得</a>
            </p>
            <?php if ($modelListError): ?>
                <p class="warning-text">OpenRouterモデル一覧を取得できませんでした。<?= $modelListStale ? 'キャッシュ済みの一覧を表示しています。' : 'Model IDは手入力できます。' ?></p>
            <?php endif; ?>
            <?php if ($availableModels !== []): ?>
                <template id="model-options-template">
                    <?php foreach ($availableModels as $availableModel): ?>
                        <option value="<?= e($availableModel['id']) ?>"
                                data-display-name="<?= e($availableModel['name']) ?>"
                                data-input-cost="<?= e($availableModel['input_cost_per_1m']) ?>"
                                data-output-cost="<?= e($availableModel['output_cost_per_1m']) ?>"
                                data-is-free="<?= !empty($availableModel['is_free']) ? '1' : '0' ?>"
                                <?= ($availableModel['supports_tools'] ?? null) !== null ? 'data-supports-tools="' . ($availableModel['supports_tools'] ? '1' : '0') . '"' : '' ?>>
                            <?= e(str_limit($availableModel['name'] . ' — ' . $availableModel['id'], 100)) ?>
                        </option>
                    <?php endforeach; ?>
                </template>
            <?php endif; ?>
            <?php if ($availableModels !== []): ?>
                <div class="model-filter-bar">
                    <input type="text" id="model-filter" placeholder="モデルを検索（名前・ID）" autocomplete="off">
                    <select id="model-sort" aria-label="モデルの並び替え">
                        <option value="default">並び: デフォルト</option>
                        <option value="cost-asc">コスト安い順</option>
                        <option value="cost-desc">コスト高い順</option>
                    </select>
                    <span class="muted" id="model-filter-count"></span>
                </div>
            <?php endif; ?>
            <div class="model-table-wrap">
                <table class="model-table">
                    <thead>
                    <tr>
                        <th>用途</th>
                        <th>表示名</th>
                        <th>Model ID</th>
                        <th>単価 In/Out</th>
                        <th>状態</th>
                        <th>フォールバック</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($models as $model): ?>
                        <tr>
                            <td><code><?= e($model['purpose']) ?></code></td>
                            <td><input type="text" name="models[<?= e($model['id']) ?>][display_name]" value="<?= e($model['display_name']) ?>" required></td>
                            <td>
                                <?php if ($availableModels === []): ?>
                                    <input type="text" name="models[<?= e($model['id']) ?>][model_id]" value="<?= e($model['model_id']) ?>" required>
                                <?php else: ?>
                                    <?php
                                    $currentAvailableModel = null;
                                    foreach ($availableModels as $availableModel) {
                                        if ($availableModel['id'] === $model['model_id']) {
                                            $currentAvailableModel = $availableModel;
                                            break;
                                        }
                                    }
                                    ?>
                                    <select class="model-select" name="models[<?= e($model['id']) ?>][model_id]" required>
                                        <?php if ($currentAvailableModel !== null): ?>
                                            <option value="<?= e($currentAvailableModel['id']) ?>"
                                                    data-display-name="<?= e($currentAvailableModel['name']) ?>"
                                                    data-input-cost="<?= e($currentAvailableModel['input_cost_per_1m']) ?>"
                                                    data-output-cost="<?= e($currentAvailableModel['output_cost_per_1m']) ?>"
                                                    data-is-free="<?= !empty($currentAvailableModel['is_free']) ? '1' : '0' ?>"
                                                    <?= ($currentAvailableModel['supports_tools'] ?? null) !== null ? 'data-supports-tools="' . ($currentAvailableModel['supports_tools'] ? '1' : '0') . '"' : '' ?>
                                                    selected>
                                                <?= e(str_limit($currentAvailableModel['name'] . ' — ' . $currentAvailableModel['id'], 100)) ?>
                                            </option>
                                        <?php else: ?>
                                            <option value="<?= e($model['model_id']) ?>" data-custom="1" selected><?= e($model['model_id']) ?>（現在値）</option>
                                        <?php endif; ?>
                                    </select>
                                    <span class="tool-support-badge" data-tool-badge></span>
                                <?php endif; ?>
                            </td>
                            <td class="cost-inputs">
                                <input type="number" step="0.000001" min="0" name="models[<?= e($model['id']) ?>][input_cost_per_1m]" value="<?= e($model['input_cost_per_1m']) ?>" aria-label="input cost">
                                <input type="number" step="0.000001" min="0" name="models[<?= e($model['id']) ?>][output_cost_per_1m]" value="<?= e($model['output_cost_per_1m']) ?>" aria-label="output cost">
                            </td>
                            <td class="check-column">
                                <label><input type="checkbox" name="models[<?= e($model['id']) ?>][is_free]" <?= !empty($model['is_free']) ? 'checked' : '' ?>> 無料</label>
                                <label><input type="checkbox" name="models[<?= e($model['id']) ?>][enabled]" <?= !empty($model['enabled']) ? 'checked' : '' ?>> 有効</label>
                            </td>
                            <td>
                                <input type="text" class="fallback-input" name="models[<?= e($model['id']) ?>][fallback_model_id]" value="<?= e((string)($model['fallback_model_id'] ?? '')) ?>" placeholder="例: openrouter/free">
                                <label><input type="checkbox" name="models[<?= e($model['id']) ?>][fallback_enabled]" <?= !empty($model['fallback_enabled']) ? 'checked' : '' ?>> 有効</label>
                                <div class="muted fallback-hint">429等で失敗時に切替（カンマ区切りで複数可）</div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <button class="primary-button" type="submit">モデル設定を保存</button>
        </form>

        <form class="card" method="post" action="settings.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="password">
            <h2>パスワード変更</h2>
            <div class="password-grid">
                <label>現在のパスワード
                    <input type="password" name="current_password" required autocomplete="current-password">
                </label>
                <label>新しいパスワード（<?= e($passwordMinLength) ?>文字以上）
                    <input type="password" name="new_password" required minlength="<?= e($passwordMinLength) ?>" autocomplete="new-password">
                </label>
                <label>新しいパスワード確認
                    <input type="password" name="confirm_password" required minlength="<?= e($passwordMinLength) ?>" autocomplete="new-password">
                </label>
            </div>
            <button class="secondary-button" type="submit">パスワードを変更</button>
        </form>
    </div>
</section>
