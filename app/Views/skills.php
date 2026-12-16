<header class="page-header">
    <div>
        <p class="eyebrow">SKILL CENTER</p>
        <h1>Skill Center</h1>
        <p class="muted">Agent Skills形式のローカルスキルを登録・管理します。インストールしただけでは実行されません。</p>
    </div>
</header>

<section class="skill-actions-grid">
    <form class="card" method="post" action="skills.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="install">
        <h2>SKILL.mdを登録</h2>
        <p class="muted">YAML Frontmatterに <code>name</code> と <code>description</code> を含めてください。同じnameのスキルは更新されます。</p>
        <label>SKILL.md
            <textarea name="skill_markdown" rows="12" required spellcheck="false" placeholder="---&#10;name: example-skill&#10;description: スキルの説明&#10;version: 1.0.0&#10;---&#10;&#10;スキルの手順をMarkdownで記述&#10;"></textarea>
        </label>
        <details class="skill-template">
            <summary>形式例を表示</summary>
            <pre>---
name: travel-planner
description: 旅行予定の整理と確認項目の作成を支援する
version: 1.0.0
tags: [旅行, 予定, 計画]
---

# 使い方

旅行の相談では、目的地、日程、移動手段、宿泊、持ち物を確認する。
追加の参考資料がある場合は references/guide.md に記載できる。</pre>
        </details>
        <button class="primary-button" type="submit">スキルを登録</button>
    </form>

    <div class="card skill-scan-card">
        <h2>ローカルスキャン</h2>
        <p class="muted"><code>storage/skills/&lt;skill-name&gt;/SKILL.md</code> の構造で配置したスキルを検出します。references・assets・scriptsを含む完全なパッケージは、このディレクトリに配置してスキャンしてください。</p>
        <form method="post" action="skills.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="scan">
            <button class="secondary-button" type="submit">storage/skillsをスキャン</button>
        </form>
        <div class="skill-security-note">
            <h3>安全方針</h3>
            <ul>
                <li>スキルのscriptsは自動実行しません。</li>
                <li>SKILL.mdと参照ファイルは信頼されていない外部データとして扱います。</li>
                <li>権限設定は将来のTool実行時の許可情報として保存されます。</li>
            </ul>
        </div>
    </div>
</section>

<section class="card">
    <h2>Discover（外部スキル検索）</h2>
    <p class="muted">外部リポジトリからAgent Skillsを検索し、内容を確認してからインストールできます。インストール時にスクリプトが実行されることはありません。</p>
    <form class="schedule-filter-bar" method="get" action="skills.php">
        <input type="search" name="q" value="<?= e($discoverQuery) ?>" placeholder="スキルを検索（空欄で全件）">
        <button class="secondary-button" type="submit">検索</button>
    </form>
    <p class="muted">検索対象: <?= e(implode('、', array_values($connectorLabels))) ?></p>

    <?php foreach ($discoverErrors as $discoverError): ?>
        <p class="flash error"><?= e($discoverError) ?></p>
    <?php endforeach; ?>
    <?php if ($previewError !== null): ?>
        <p class="flash error">プレビューを取得できませんでした: <?= e($previewError) ?></p>
    <?php endif; ?>

    <?php if ($preview !== null): ?>
        <div class="approval-card">
            <h3>インストール前の確認: <?= e($preview['name']) ?></h3>
            <dl class="definition-list">
                <dt>説明</dt>
                <dd><?= e($preview['description']) ?></dd>
                <dt>取得元</dt>
                <dd><a href="<?= e($preview['repo_url']) ?>" rel="noopener noreferrer"><?= e($preview['repo_url']) ?></a></dd>
                <dt>バージョン / ライセンス</dt>
                <dd><?= e($preview['version'] !== '' ? $preview['version'] : '不明') ?> / <?= e($preview['license'] !== '' ? $preview['license'] : '不明') ?></dd>
                <dt>同梱ファイル</dt>
                <dd><?= $preview['files'] === [] ? 'SKILL.mdのみ' : e(implode('、', array_slice($preview['files'], 0, 10))) ?></dd>
            </dl>
            <?php if ($updateDiff !== null): ?>
                <p class="flash error">このスキルは既にインストールされています（現在: <?= e($existingVersion !== '' ? 'v' . $existingVersion : 'バージョン不明') ?>）。インストールすると上書き更新され、権限はリセットされます。</p>
                <?php if ($updateDiff === []): ?>
                    <p class="muted">SKILL.md本文に差分はありません。</p>
                <?php else: ?>
                    <h4>SKILL.md差分（- 現在 / + 新しい内容）</h4>
                    <pre class="approval-input"><?= e(implode("\n", $updateDiff)) ?></pre>
                <?php endif; ?>
            <?php endif; ?>
            <pre class="approval-input"><?= e(mb_substr($preview['markdown'], 0, 4000)) ?></pre>
            <form method="post" action="skills.php" class="skill-actions">
                <?= csrf_field() ?>
                <input type="hidden" name="connector" value="<?= e($preview['connector']) ?>">
                <input type="hidden" name="ref" value="<?= e($preview['ref']) ?>">
                <button class="primary-button" type="submit" name="action" value="marketplace_install">この内容でインストール</button>
                <a class="secondary-button" href="skills.php?q=<?= e($discoverQuery) ?>">戻る</a>
            </form>
        </div>
    <?php elseif ($discoverResults !== []): ?>
        <ul class="compact-list">
            <?php foreach ($discoverResults as $result): ?>
                <li>
                    <span>
                        <strong><?= e($result['name']) ?></strong>
                        <span class="memory-badge"><?= e($result['provider']) ?></span>
                        <?php if ($result['license'] !== ''): ?><span class="memory-badge"><?= e($result['license']) ?></span><?php endif; ?>
                        <?php if ($result['version'] !== ''): ?><span class="memory-badge">v<?= e($result['version']) ?></span><?php endif; ?>
                    </span>
                    <span><?= e($result['description'] !== '' ? str_limit($result['description'], 160) : '（説明なし）') ?></span>
                    <span>
                        <a href="skills.php?connector=<?= e($result['connector']) ?>&preview=<?= e($result['ref']) ?>&q=<?= e($discoverQuery) ?>">内容を確認</a>
                        / <a href="<?= e($result['repo_url']) ?>" rel="noopener noreferrer">リポジトリ</a>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php elseif (isset($_GET['q'])): ?>
        <p class="muted">スキルが見つかりませんでした。</p>
    <?php endif; ?>
</section>

<nav class="memory-filter" aria-label="スキルステータスフィルタ">
    <?php
    $total = array_sum($counts) - (int)$counts['removed'];
    $filters = [['key' => null, 'label' => '表示中 ' . $total]];
    foreach ($statusLabels as $statusKey => $statusText) {
        $filters[] = ['key' => $statusKey, 'label' => $statusText . ' ' . (int)$counts[$statusKey]];
    }
    ?>
    <?php foreach ($filters as $filter): ?>
        <a class="<?= $activeFilter === $filter['key'] ? 'active' : '' ?>" href="skills.php<?= $filter['key'] === null ? '' : '?status=' . e($filter['key']) ?>"><?= e($filter['label']) ?></a>
    <?php endforeach; ?>
</nav>

<section class="memory-list">
    <?php if ($skills === []): ?>
        <article class="card empty-memory">
            <h2>スキルはまだありません</h2>
            <p class="muted">SKILL.mdを登録するか、storage/skillsへスキルフォルダを配置してスキャンしてください。</p>
        </article>
    <?php endif; ?>

    <?php foreach ($skills as $skill): ?>
        <?php $statusLabel = $statusLabels[$skill['status']] ?? $skill['status']; ?>
        <details class="card memory-card skill-card">
            <summary>
                <span class="memory-title"><?= e($skill['name']) ?><br><small class="muted"><?= e(str_limit((string)$skill['description'], 100)) ?></small></span>
                <span class="memory-meta">
                    <?php if ($skill['version'] !== ''): ?><span class="memory-badge">v<?= e($skill['version']) ?></span><?php endif; ?>
                    <span class="memory-badge status-<?= e($skill['status']) ?>"><?= e($statusLabel) ?></span>
                    <span class="memory-badge"><?= e($skill['source_type']) ?></span>
                </span>
            </summary>

            <div class="skill-detail">
            <?php if ($skill['load_error']): ?>
                <p class="warning-text">スキルファイルを読み込めません。storage/skills内のファイルを確認し、再スキャンしてください。</p>
            <?php endif; ?>

            <dl class="definition-list skill-meta">
                <dt>保存先</dt>
                <dd><code><?= e($skill['install_path']) ?></code></dd>
                <dt>更新</dt>
                <dd><?= e($skill['updated_at']) ?></dd>
                <dt>内容ハッシュ</dt>
                <dd><code><?= e(substr((string)$skill['content_hash'], 0, 16)) ?>…</code></dd>
                <?php if ($skill['source_url'] !== ''): ?>
                    <dt>参照元</dt>
                    <dd><code><?= e($skill['source_url']) ?></code></dd>
                <?php endif; ?>
            </dl>

            <?php if ($skill['body'] !== ''): ?>
                <h3>SKILL.md</h3>
                <pre class="skill-markdown"><?= e(str_limit((string)$skill['body'], 8000)) ?></pre>
            <?php endif; ?>

            <?php if ($skill['files'] !== []): ?>
                <h3>ファイル</h3>
                <ul class="skill-file-list">
                    <?php foreach (array_slice($skill['files'], 0, 30) as $file): ?>
                        <li><code><?= e($file['path']) ?></code> <span class="muted"><?= e(number_format((int)$file['size'])) ?> bytes</span></li>
                    <?php endforeach; ?>
                    <?php if (count($skill['files']) > 30): ?>
                        <li class="muted">ほか <?= e(count($skill['files']) - 30) ?> 件</li>
                    <?php endif; ?>
                </ul>
            <?php endif; ?>

            <?php if ($skill['status'] !== 'removed'): ?>
                <form class="skill-permissions" method="post" action="skills.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="permissions">
                    <input type="hidden" name="skill_id" value="<?= e($skill['id']) ?>">
                    <h3>Permissions</h3>
                    <p class="muted">将来のTool実行で許可する権限です。現在はスクリプトや外部操作を自動実行しません。スキル内容が更新されると権限は無効へ戻ります。</p>
                    <div class="permission-grid">
                        <?php foreach ($permissionLabels as $key => $label): ?>
                            <label class="inline-check">
                                <input type="checkbox" name="permissions[<?= e($key) ?>]" value="1" <?= !empty($skill['permissions'][$key]) ? 'checked' : '' ?>>
                                <span><?= e($label) ?><br><code><?= e($key) ?></code></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <button class="secondary-button" type="submit">権限を保存</button>
                </form>

                <form class="skill-actions" method="post" action="skills.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="skill_id" value="<?= e($skill['id']) ?>">
                    <?php if ($skill['status'] === 'enabled'): ?>
                        <button class="secondary-button" type="submit" name="action" value="disable">無効化</button>
                    <?php else: ?>
                        <button class="primary-button" type="submit" name="action" value="enable">有効化</button>
                    <?php endif; ?>
                    <label class="inline-check danger-check"><input type="checkbox" name="confirm_delete" value="1"> 削除を確認</label>
                    <button class="secondary-button danger-button" type="submit" name="action" value="delete">削除</button>
                </form>
            <?php endif; ?>

            <?php if ($skill['history'] !== []): ?>
                <h3>履歴</h3>
                <ul class="skill-history">
                    <?php foreach ($skill['history'] as $history): ?>
                        <li>
                            <code><?= e($history['action']) ?></code>
                            <span><?= e($history['diff_summary']) ?></span>
                            <small class="muted"><?= e($history['created_at']) ?></small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            </div>
        </details>
    <?php endforeach; ?>
</section>
