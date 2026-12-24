<?php

declare(strict_types=1);

$app = require __DIR__ . '/bootstrap.php';

header('Content-Type: text/css; charset=utf-8');
header('Cache-Control: private, no-cache');

$user = App\Core\ServiceFactory::auth($app)->user();
echo (new App\Services\ThemeService())->cssForUser($user);
