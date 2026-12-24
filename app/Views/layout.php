<?php
$title = $title ?? 'NETNAVI';
$user = $user ?? null;
$flash = get_flash();
$currentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$assetVersion = (string)max(
    (int)@filemtime(dirname(__DIR__, 2) . '/public/assets/css/app.css'),
    (int)@filemtime(dirname(__DIR__, 2) . '/public/assets/js/app.js')
);
// ワンクリック更新ではapp側のassetsが古いままなので、デプロイ済みコミットもキャッシュキーに含める
$deployedCommit = trim((string)@file_get_contents(dirname(__DIR__, 2) . '/storage/deployed-commit.txt'));
if (preg_match('/\A[0-9a-f]{7,40}\z/', $deployedCommit) === 1) {
    $assetVersion .= '-' . substr($deployedCommit, 0, 12);
}
$unreadNotifications = [];
$unreadNotificationCount = 0;
$themeColors = (new App\Services\ThemeService())->forUser($user)['colors'];
if ($user !== null) {
    $notificationRepository = new App\Repositories\NotificationRepository($app->db());
    $unreadNotifications = $notificationRepository->unreadForUser((int)$user['id'], 5);
    $unreadNotificationCount = $notificationRepository->countUnread((int)$user['id']);
}
$navIcon = static function (string $name): string {
    $attrs = 'xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"';
    $icons = [
        'dashboard' => '<rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/>',
        'chat' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
        'memory' => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14c0 1.7 4 3 9 3s9-1.3 9-3V5"/><path d="M3 12c0 1.7 4 3 9 3s9-1.3 9-3"/>',
        'schedule' => '<path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>',
        'agent' => '<path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/>',
        'tools' => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
        'feedback' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M12 8v4"/><path d="M12 16h.01"/>',
        'tasks' => '<path d="m3 17 2 2 4-4"/><path d="m3 7 2 2 4-4"/><path d="M13 6h8"/><path d="M13 12h8"/><path d="M13 18h8"/>',
        'skills' => '<path d="M12 7v14"/><path d="M3 18a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h5a4 4 0 0 1 4 4 4 4 0 0 1 4-4h5a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1h-6a3 3 0 0 0-3 3 3 3 0 0 0-3-3z"/>',
        'mcp' => '<path d="M9 7V2"/><path d="M15 7V2"/><path d="M6 7h12v5a6 6 0 0 1-12 0Z"/><path d="M12 18v4"/>',
        'settings' => '<line x1="4" x2="4" y1="21" y2="14"/><line x1="4" x2="4" y1="10" y2="3"/><line x1="12" x2="12" y1="21" y2="12"/><line x1="12" x2="12" y1="8" y2="3"/><line x1="20" x2="20" y1="21" y2="16"/><line x1="20" x2="20" y1="12" y2="3"/><line x1="2" x2="6" y1="14" y2="14"/><line x1="10" x2="14" y1="8" y2="8"/><line x1="18" x2="22" y1="16" y2="16"/>',
        'bell' => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
        'collapse' => '<path d="m11 17-5-5 5-5"/><path d="m18 17-5-5 5-5"/>',
    ];

    return isset($icons[$name]) ? '<svg ' . $attrs . '>' . $icons[$name] . '</svg>' : '';
};
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e($title) ?> | NETNAVI</title>
    <link rel="icon" type="image/svg+xml" href="assets/images/favicon.svg">
    <link rel="manifest" href="manifest.webmanifest">
    <meta name="theme-color" content="<?= e($themeColors['bg']) ?>">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="NETNAVI">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="assets/icons/icon-192.png">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= e((string)$assetVersion) ?>">
    <link id="theme-css" rel="stylesheet" href="theme.css.php">
<?php if (in_array($currentPage, ['chat.php', 'agent.php'], true)): ?>
    <script src="assets/vendor/marked.min.js?v=<?= e((string)$assetVersion) ?>" defer></script>
    <script src="assets/vendor/purify.min.js?v=<?= e((string)$assetVersion) ?>" defer></script>
<?php endif; ?>
    <script src="assets/js/app.js?v=<?= e((string)$assetVersion) ?>" defer></script>
</head>
<body>
<div class="app-shell">
    <aside class="side-panel">
        <div class="side-header">
            <a class="brand" href="index.php">
                <span class="brand-mark">N</span>
                <span class="brand-text">
                    <strong>NETNAVI</strong>
                    <small>Personal Agent Terminal</small>
                </span>
            </a>
            <?php if ($user !== null): ?>
                <button class="nav-collapse-toggle" type="button" aria-expanded="true" aria-label="メニューを畳む" title="メニューを畳む">
                    <span class="nav-icon"><?= $navIcon('collapse') ?></span>
                </button>
            <?php endif; ?>
        </div>
        <?php if ($user !== null): ?>
            <nav class="main-nav" aria-label="メインナビゲーション">
                <a class="<?= $currentPage === 'index.php' ? 'active' : '' ?>" href="index.php" title="Dashboard"><span class="nav-icon"><?= $navIcon('dashboard') ?></span><span class="nav-label">Dashboard</span></a>
                <a class="<?= $currentPage === 'chat.php' ? 'active' : '' ?>" href="chat.php" title="Chat"><span class="nav-icon"><?= $navIcon('chat') ?></span><span class="nav-label">Chat</span></a>
                <a class="<?= $currentPage === 'memory.php' ? 'active' : '' ?>" href="memory.php" title="Memory"><span class="nav-icon"><?= $navIcon('memory') ?></span><span class="nav-label">Memory</span></a>
                <a class="<?= $currentPage === 'schedule.php' ? 'active' : '' ?>" href="schedule.php" title="Schedule"><span class="nav-icon"><?= $navIcon('schedule') ?></span><span class="nav-label">Schedule</span></a>
                <a class="<?= $currentPage === 'agent.php' ? 'active' : '' ?>" href="agent.php" title="Agent"><span class="nav-icon"><?= $navIcon('agent') ?></span><span class="nav-label">Agent</span></a>
                <a class="<?= $currentPage === 'tools.php' ? 'active' : '' ?>" href="tools.php" title="Tools"><span class="nav-icon"><?= $navIcon('tools') ?></span><span class="nav-label">Tools</span></a>
                <a class="<?= $currentPage === 'feedback.php' ? 'active' : '' ?>" href="feedback.php" title="Feedback"><span class="nav-icon"><?= $navIcon('feedback') ?></span><span class="nav-label">Feedback</span></a>
                <a class="<?= $currentPage === 'tasks.php' ? 'active' : '' ?>" href="tasks.php" title="Tasks"><span class="nav-icon"><?= $navIcon('tasks') ?></span><span class="nav-label">Tasks</span></a>
                <a class="<?= $currentPage === 'skills.php' ? 'active' : '' ?>" href="skills.php" title="Skill Center"><span class="nav-icon"><?= $navIcon('skills') ?></span><span class="nav-label">Skill Center</span></a>
                <a class="<?= $currentPage === 'mcp.php' ? 'active' : '' ?>" href="mcp.php" title="MCP"><span class="nav-icon"><?= $navIcon('mcp') ?></span><span class="nav-label">MCP</span></a>
                <a class="<?= $currentPage === 'settings.php' ? 'active' : '' ?>" href="settings.php" title="Settings"><span class="nav-icon"><?= $navIcon('settings') ?></span><span class="nav-label">Settings</span></a>
            </nav>
            <details class="nav-notifications">
                <summary title="通知">
                    <span class="notification-summary"><span class="nav-icon"><?= $navIcon('bell') ?></span><span class="nav-label">通知</span></span>
                    <?php if ($unreadNotificationCount > 0): ?><span class="notification-count"><?= e($unreadNotificationCount) ?></span><?php endif; ?>
                </summary>
                <div class="notification-list">
                    <?php if ($unreadNotifications === []): ?>
                        <p class="muted">未読の通知はありません。</p>
                    <?php endif; ?>
                    <?php foreach ($unreadNotifications as $notification): ?>
                        <article class="notification-item">
                            <strong><?= e($notification['title']) ?></strong>
                            <time><?= e($notification['sent_at']) ?></time>
                            <p><?= nl2br(e(str_limit((string)$notification['body'], 180))) ?></p>
                        </article>
                    <?php endforeach; ?>
                    <?php if ($unreadNotificationCount > 0): ?>
                        <form method="post" action="notifications.php">
                            <?= csrf_field() ?>
                            <button class="secondary-button" type="submit" name="action" value="mark_all_read">すべて既読</button>
                        </form>
                    <?php endif; ?>
                </div>
            </details>
            <div class="operator-card">
                <span class="status-dot"></span>
                <div>
                    <small>Operator</small>
                    <strong><?= e($user['display_name']) ?></strong>
                </div>
            </div>
            <a class="logout-link" href="logout.php" title="ログアウト"><span class="nav-icon"><?= $navIcon('logout') ?></span><span class="nav-label">ログアウト</span></a>
        <?php endif; ?>
    </aside>

    <main class="main-panel">
        <div class="scanline" aria-hidden="true"></div>
        <?php if ($flash !== null): ?>
            <div class="flash <?= e($flash['type'] ?? 'success') ?>" data-autohide><?= e($flash['message'] ?? '') ?></div>
        <?php endif; ?>
        <?= $content ?>
    </main>
</div>
</body>
</html>
