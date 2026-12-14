<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI専用です。');
}

$app = require dirname(__DIR__) . '/app/bootstrap.php';
$app->migrate();

// Phase 4で scheduled_tasks の実行ワーカーを追加する。現時点ではマイグレーション確認のみ。
echo '[' . date('c') . "] NETNAVI cron bootstrap ok\n";
