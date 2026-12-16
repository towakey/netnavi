<?php

declare(strict_types=1);

$app = require __DIR__ . '/bootstrap.php';
(new App\Controllers\NotificationController($app))->handle();
