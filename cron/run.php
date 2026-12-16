<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI専用です。');
}

$app = require dirname(__DIR__) . '/app/bootstrap.php';

$lockDir = dirname($app->root('storage/cache/cron.lock'));
if (!is_dir($lockDir)) {
    mkdir($lockDir, 0775, true);
}
$lock = fopen($app->root('storage/cache/cron.lock'), 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo '[' . date('c') . "] NETNAVI cron skipped: another worker is running\n";
    exit(0);
}

try {
    $app->migrate();
    $options = getopt('', ['limit::', 'worker::']);
    $limit = max(1, min(100, (int)($options['limit'] ?? 20)));
    $worker = isset($options['worker']) ? (string)$options['worker'] : 'cron-' . getmypid();

    $results = App\Core\ServiceFactory::schedulerService($app)->runDueTasks($limit, $worker);
    echo '[' . date('c') . '] NETNAVI cron processed ' . count($results) . " task(s)\n";
    foreach ($results as $result) {
        $line = 'task #' . $result['task_id'] . ': ' . $result['status'];
        if (isset($result['error'])) {
            $line .= ' - ' . $result['error'];
        }
        echo $line . "\n";
    }
} catch (Throwable $e) {
    $app->logger()->error('cron failed', ['error' => $e->getMessage()]);
    fwrite(STDERR, '[' . date('c') . '] NETNAVI cron failed: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
