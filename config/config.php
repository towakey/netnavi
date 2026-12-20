<?php

declare(strict_types=1);

$envFile = __DIR__ . '/env.php';
$env = file_exists($envFile) ? require $envFile : [];
if (!is_array($env)) {
    $env = [];
}

$value = static function (string $key, mixed $default = null) use ($env): mixed {
    if (array_key_exists($key, $env)) {
        return $env[$key];
    }
    $systemValue = getenv($key);
    return $systemValue === false || $systemValue === '' ? $default : $systemValue;
};

$bool = static fn (mixed $input): bool => filter_var($input, FILTER_VALIDATE_BOOLEAN);

$root = dirname(__DIR__);

return [
    'app' => [
        'name' => 'NETNAVI',
        'timezone' => 'Asia/Tokyo',
        'environment' => $value('NETNAVI_ENV', 'local'),
    ],
    'paths' => [
        'root' => $root,
        'database' => $root . '/storage/database/netnavi.sqlite',
        'backups' => $root . '/storage/backups',
        'logs' => $root . '/storage/logs/app.log',
    ],
    'database' => [
        'path' => $value('NETNAVI_DB_PATH', $root . '/storage/database/netnavi.sqlite'),
        'busy_timeout_ms' => 5000,
    ],
    'security' => [
        'session_name' => 'netnavi_session',
        'session_secure_cookie' => $value('NETNAVI_SESSION_SECURE_COOKIE') === null
            ? null
            : $bool($value('NETNAVI_SESSION_SECURE_COOKIE')),
        'password_min_length' => 12,
        'login_max_attempts' => 5,
        'login_window_minutes' => 15,
        'allow_web_setup' => $bool($value('NETNAVI_ALLOW_WEB_SETUP', 'false')),
    ],
    'openrouter' => [
        'api_key' => (string)$value('OPENROUTER_API_KEY', ''),
        'base_url' => rtrim((string)$value('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'), '/'),
        'referer' => (string)$value('OPENROUTER_REFERER', ''),
        'app_name' => (string)$value('OPENROUTER_APP_NAME', 'NETNAVI'),
        'timeout_seconds' => (int)$value('OPENROUTER_TIMEOUT_SECONDS', 90),
        'connect_timeout_seconds' => (int)$value('OPENROUTER_CONNECT_TIMEOUT_SECONDS', 10),
    ],
    'chat' => [
        'history_limit' => 30,
        'max_message_length' => 8000,
    ],
    'agent' => [
        'max_steps' => (int)$value('NETNAVI_AGENT_MAX_STEPS', 8),
        'time_budget_seconds' => (int)$value('NETNAVI_AGENT_TIME_BUDGET', 100),
    ],
    'marketplace' => [
        'github_repos' => array_values(array_filter(array_map('trim', explode(',', (string)$value('NETNAVI_MARKETPLACE_REPOS', 'anthropics/skills'))))),
    ],
    'update' => [
        'public_path' => (string)$value('NETNAVI_PUBLIC_PATH', ''),
        'repo' => (string)$value('UPDATE_REPO', 'towakey/netnavi'),
        'branch' => (string)$value('UPDATE_BRANCH', 'main'),
    ],
];
