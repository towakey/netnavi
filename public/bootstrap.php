<?php

declare(strict_types=1);

// 通常配置では project/app/bootstrap.php を読む。
// 本番で public だけを公開ディレクトリへコピーする場合は、
// bootstrap-path.php に非公開アプリケーション側の bootstrap.php の絶対パスを記述する。
$customPathFile = __DIR__ . '/bootstrap-path.php';
if (is_file($customPathFile)) {
    $bootstrapPath = require $customPathFile;
    if (!is_string($bootstrapPath) || !is_file($bootstrapPath)) {
        throw new RuntimeException('bootstrap-path.php のアプリケーションパスが不正です。');
    }
    return require $bootstrapPath;
}

return require dirname(__DIR__) . '/app/bootstrap.php';
