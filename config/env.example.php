<?php
// Copy this file to config/env.php and fill in environment-specific values.
// config/env.php is excluded from Git.

return [
    // Use "production" on the public server.
    'NETNAVI_ENV' => 'local',

    // Optional fallback. The Settings screen can store the key encrypted instead.
    'OPENROUTER_API_KEY' => '',

    // Optional OpenRouter metadata.
    'OPENROUTER_BASE_URL' => 'https://openrouter.ai/api/v1',
    'OPENROUTER_REFERER' => '',
    'OPENROUTER_APP_NAME' => 'NETNAVI',

    // Set true only while creating the first user through the web UI, then set false again.
    'NETNAVI_ALLOW_WEB_SETUP' => 'false',

    // Force secure cookies in production HTTPS deployments. Empty means auto-detect.
    'NETNAVI_SESSION_SECURE_COOKIE' => '',
];
