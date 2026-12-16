<header class="page-header">
    <div>
        <p class="eyebrow">SCHEDULE</p>
        <h1>Schedule</h1>
        <p class="muted">予定を登録・確認できます。Cron実行時に今日と明日の予定が通知されます。</p>
    </div>
</header>

<section class="card memory-create-card">
    <h2>予定を登録</h2>
    <form method="post" action="schedule.php" class="memory-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <div class="schedule-form-grid">
            <label>タイトル
                <input type="text" name="title" maxlength="120" required placeholder="例: 歯医者">
            </label>
            <label>場所
                <input type="text" name="location" maxlength="120" placeholder="任意">
            </label>
            <label>開始
                <input type="datetime-local" name="start_at" required>
            </label>
            <label>終了
                <input type="datetime-local" name="end_at">
            </label>
        </div>
        <label class="inline-check">
            <input type="checkbox" name="all_day" value="1"> 終日の予定
        </label>
        <label>説明
            <textarea name="description" rows="2" maxlength="2000" placeholder="任意"></textarea>
        </label>
        <button class="primary-button" type="submit">予定を登録</button>
    </form>
</section>

<section class="card schedule-calendar-card">
    <div class="schedule-calendar-header">
        <h2><?= e($calendar['label']) ?></h2>
        <div class="schedule-calendar-nav">
            <a class="secondary-button" href="schedule.php?month=<?= e($calendar['previous']) ?>">前月</a>
            <a class="secondary-button" href="schedule.php">今月</a>
            <a class="secondary-button" href="schedule.php?month=<?= e($calendar['next']) ?>">翌月</a>
        </div>
    </div>
    <div class="calendar-scroll">
        <div class="schedule-calendar" role="grid" aria-label="月間カレンダー">
            <?php foreach (['月', '火', '水', '木', '金', '土', '日'] as $weekday): ?>
                <div class="calendar-weekday"><?= e($weekday) ?></div>
            <?php endforeach; ?>
            <?php foreach ($calendar['weeks'] as $week): ?>
                <?php foreach ($week as $day): ?>
                    <div class="calendar-day<?= $day['in_month'] ? '' : ' outside' ?><?= $day['is_today'] ? ' today' : '' ?>">
                        <span class="calendar-date"><?= e($day['day']) ?></span>
                        <?php foreach (array_slice($day['events'], 0, 3) as $event): ?>
                            <span class="calendar-event"><?= e(App\Services\ScheduleService::timeLabel($event)) ?> <?= e($event['title']) ?></span>
                        <?php endforeach; ?>
                        <?php if (count($day['events']) > 3): ?>
                            <span class="calendar-more">ほか<?= e(count($day['events']) - 3) ?>件</span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="schedule-list-header">
    <form class="schedule-filter-bar" method="get" action="schedule.php">
        <label class="sr-only" for="scope">範囲</label>
        <select id="scope" name="scope">
            <option value="upcoming" <?= $scope === 'upcoming' ? 'selected' : '' ?>>今後</option>
            <option value="past" <?= $scope === 'past' ? 'selected' : '' ?>>過去</option>
            <option value="all" <?= $scope === 'all' ? 'selected' : '' ?>>すべて</option>
        </select>
        <label class="sr-only" for="status">状態</label>
        <select id="status" name="status">
            <option value="">すべての状態</option>
            <?php foreach ($statusLabels as $value => $label): ?>
                <option value="<?= e($value) ?>" <?= $activeStatus === $value ? 'selected' : '' ?>><?= e($label) ?>（<?= e($counts[$value] ?? 0) ?>）</option>
            <?php endforeach; ?>
        </select>
        <label class="sr-only" for="schedule-query">検索</label>
        <input id="schedule-query" type="search" name="q" value="<?= e($query) ?>" maxlength="80" placeholder="予定を検索">
        <button class="secondary-button" type="submit">絞り込み</button>
    </form>
</section>

<section class="memory-list">
    <?php if ($schedules === []): ?>
        <article class="card empty-memory">
            <h2>予定はありません</h2>
            <p class="muted">予定を登録すると、カレンダーと定期通知に反映されます。</p>
        </article>
    <?php endif; ?>

    <?php foreach ($schedules as $schedule): ?>
        <details class="card memory-card schedule-card">
            <summary>
                <span class="memory-title">
                    <?= e($schedule['title']) ?><br>
                    <small class="muted"><?= e(substr((string)$schedule['start_at'], 0, 10)) ?> <?= e(App\Services\ScheduleService::timeLabel($schedule)) ?></small>
                </span>
                <span class="memory-meta">
                    <span class="memory-badge status-<?= e($schedule['status']) ?>"><?= e($statusLabels[$schedule['status']] ?? $schedule['status']) ?></span>
                    <?php if ($schedule['location'] !== ''): ?><span><?= e($schedule['location']) ?></span><?php endif; ?>
                </span>
            </summary>

            <div class="skill-detail">
                <?php if ($schedule['description'] !== ''): ?>
                    <div class="memory-content schedule-description"><?= nl2br(e($schedule['description'])) ?></div>
                <?php endif; ?>
                <dl class="definition-list skill-meta">
                    <dt>開始</dt>
                    <dd><?= e($schedule['start_at']) ?></dd>
                    <dt>終了</dt>
                    <dd><?= e($schedule['end_at'] ?? '-') ?></dd>
                    <dt>更新</dt>
                    <dd><?= e($schedule['updated_at']) ?></dd>
                </dl>

                <form method="post" action="schedule.php" class="memory-form memory-edit-form schedule-edit-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="schedule_id" value="<?= e($schedule['id']) ?>">
                    <div class="schedule-form-grid">
                        <label>タイトル
                            <input type="text" name="title" maxlength="120" value="<?= e($schedule['title']) ?>" required>
                        </label>
                        <label>場所
                            <input type="text" name="location" maxlength="120" value="<?= e($schedule['location']) ?>">
                        </label>
                        <label>開始
                            <input type="datetime-local" name="start_at" value="<?= e(App\Services\ScheduleService::inputValue($schedule['start_at'])) ?>" required>
                        </label>
                        <label>終了
                            <input type="datetime-local" name="end_at" value="<?= e(App\Services\ScheduleService::inputValue($schedule['end_at'])) ?>">
                        </label>
                    </div>
                    <div class="schedule-edit-row">
                        <label>ステータス
                            <select name="status" required>
                                <?php foreach ($statusLabels as $value => $label): ?>
                                    <option value="<?= e($value) ?>" <?= $schedule['status'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="inline-check">
                            <input type="checkbox" name="all_day" value="1" <?= !empty($schedule['all_day']) ? 'checked' : '' ?>> 終日の予定
                        </label>
                    </div>
                    <label>説明
                        <textarea name="description" rows="3" maxlength="2000"><?= e($schedule['description']) ?></textarea>
                    </label>
                    <div class="memory-actions">
                        <button class="primary-button" type="submit" name="action" value="update">保存</button>
                        <label class="inline-check danger-check">
                            <input type="checkbox" name="confirm_delete" value="1"> 削除を確認
                        </label>
                        <button class="secondary-button danger-button" type="submit" name="action" value="delete">削除</button>
                    </div>
                </form>
            </div>
        </details>
    <?php endforeach; ?>
</section>
