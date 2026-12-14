<?php

declare(strict_types=1);

$app = require __DIR__ . '/bootstrap.php';
$controller = new App\Controllers\AuthController($app);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $controller->login();
} else {
    $controller->showLogin();
}
