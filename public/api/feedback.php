<?php

declare(strict_types=1);

$app = require dirname(__DIR__) . '/bootstrap.php';
(new App\Controllers\FeedbackApiController($app))->handle();
