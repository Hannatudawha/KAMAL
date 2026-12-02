<?php
/**
 * Copy to app/config.php and adjust. config.php is git-ignored.
 * Environment variables (if set) override these values.
 */
return [
    'app_name'   => 'EcoCollect',
    'env'        => getenv('APP_ENV') ?: 'development',   // 'production' forces Secure cookies + HSTS
    'base_url'   => getenv('APP_BASE_URL') ?: '',          // '' when served from the web root
    'db' => [
        'host'     => getenv('DB_HOST') ?: '127.0.0.1',
        'port'     => (int)(getenv('DB_PORT') ?: 3306),
        'name'     => getenv('DB_NAME') ?: 'ecocollect',
        'user'     => getenv('DB_USER') ?: 'ecocollect_app',
        'password' => getenv('DB_PASS') ?: 'devpass',
    ],
    'session_name'     => 'ECOSESSID',
    'session_lifetime' => 3600,      // seconds of inactivity before forced sign-out
    'login_max_attempts' => 5,       // per session, per 15 minutes
];
