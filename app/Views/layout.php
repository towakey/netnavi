<?php
$title = $title ?? 'NETNAVI';
$user = $user ?? null;
$flash = get_flash();
$currentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$assetVersion = max(
    (int)@filemtime(dirname(__DIR__, 2) . '/public/assets/css/app.css'),
    (int)@filemtime(dirname(__DIR__, 2) . '/public/assets/js/app.js')
);
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e($title) ?> | NETNAVI</title>
    <link rel="icon" type="image/svg+xml" href="assets/images/favicon.svg">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= e((string)$assetVersion) ?>">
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
                <a class="<?= $currentPage === 'skills.php' ? 'active' : '' ?>" href="skills.php">Skill Center</a>
                <a class="<?= $currentPage === 'settings.php' ? 'active' : '' ?>" href="settings.php">Settings</a>
            </nav>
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
