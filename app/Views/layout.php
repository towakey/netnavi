<?php
$title = $title ?? 'NETNAVI';
$user = $user ?? null;
$flash = get_flash();
$currentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$assetVersion = max(
    (int)@filemtime(dirname(__DIR__, 2) . '/public/assets/css/app.css'),
    (int)@filemtime(dirname(__DIR__, 2) . '/public/assets/js/app.js')
);
$unreadNotifications = [];
$unreadNotificationCount = 0;
if ($user !== null) {
    $notificationRepository = new App\Repositories\NotificationRepository($app->db());
    $unreadNotifications = $notificationRepository->unreadForUser((int)$user['id'], 5);
    $unreadNotificationCount = $notificationRepository->countUnread((int)$user['id']);
}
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
    <meta name="theme-color" content="#07111f">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="NETNAVI">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="assets/icons/icon-192.png">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= e((string)$assetVersion) ?>">
<?php if ($currentPage === 'chat.php'): ?>
    <script src="assets/vendor/marked.min.js?v=<?= e((string)$assetVersion) ?>" defer></script>
    <script src="assets/vendor/purify.min.js?v=<?= e((string)$assetVersion) ?>" defer></script>
<?php endif; ?>
    <script src="assets/js/app.js?v=<?= e((string)$assetVersion) ?>" defer></script>
</head>
<body>
<div class="app-shell">
    <aside class="side-panel">
        <a class="brand" href="index.php">
            <span class="brand-mark">N</span>
            <span>
                <strong>NETNAVI</strong>
                <small>Personal Agent Terminal</small>
            </span>
        </a>
        <?php if ($user !== null): ?>
            <nav class="main-nav" aria-label="メインナビゲーション">
                <a class="<?= $currentPage === 'index.php' ? 'active' : '' ?>" href="index.php">Dashboard</a>
                <a class="<?= $currentPage === 'chat.php' ? 'active' : '' ?>" href="chat.php">Chat</a>
                <a class="<?= $currentPage === 'memory.php' ? 'active' : '' ?>" href="memory.php">Memory</a>
                <a class="<?= $currentPage === 'schedule.php' ? 'active' : '' ?>" href="schedule.php">Schedule</a>
                <a class="<?= $currentPage === 'agent.php' ? 'active' : '' ?>" href="agent.php">Agent</a>
                <a class="<?= $currentPage === 'tools.php' ? 'active' : '' ?>" href="tools.php">Tools</a>
                <a class="<?= $currentPage === 'tasks.php' ? 'active' : '' ?>" href="tasks.php">Tasks</a>
                <a class="<?= $currentPage === 'skills.php' ? 'active' : '' ?>" href="skills.php">Skill Center</a>
                <a class="<?= $currentPage === 'mcp.php' ? 'active' : '' ?>" href="mcp.php">MCP</a>
                <a class="<?= $currentPage === 'settings.php' ? 'active' : '' ?>" href="settings.php">Settings</a>
            </nav>
            <details class="nav-notifications">
                <summary>
                    <span>通知</span>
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
            <a class="logout-link" href="logout.php">ログアウト</a>
        <?php endif; ?>
    </aside>

    <main class="main-panel">
        <div class="scanline" aria-hidden="true"></div>
        <?php if ($flash !== null): ?>
            <div class="flash <?= e($flash['type'] ?? 'success') ?>"><?= e($flash['message'] ?? '') ?></div>
        <?php endif; ?>
        <?= $content ?>
    </main>
</div>
</body>
</html>
