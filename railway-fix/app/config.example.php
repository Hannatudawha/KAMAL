<?php
/**
 * Copy to app/config.php and adjust. config.php is git-ignored; when it is
 * missing (e.g. on Railway) this file is used and everything comes from
 * environment variables.
 *
 * Database variables are read in this order:
 *   DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS        (generic)
 *   MYSQLHOST / MYSQLPORT / MYSQLDATABASE / MYSQLUSER / MYSQLPASSWORD   (Railway MySQL)
 *   MYSQL_URL = mysql://user:pass@host:port/dbname          (Railway MySQL)
 */
$env = static function (string ...$names) {
    foreach ($names as $n) {
        $v = getenv($n);
        if ($v !== false && $v !== '') {
            return $v;
        }
    }
    return null;
};

$url = $env('MYSQL_URL', 'DATABASE_URL');
$u = $url ? parse_url($url) : [];

return [
    'app_name'   => 'EcoCollect',
    'env'        => $env('APP_ENV') ?? ($env('RAILWAY_ENVIRONMENT') ? 'production' : 'development'),
    'base_url'   => $env('APP_BASE_URL') ?? '',          // '' when served from the web root
    'db' => [
        'host'     => $env('DB_HOST', 'MYSQLHOST') ?? ($u['host'] ?? '127.0.0.1'),
        'port'     => (int)($env('DB_PORT', 'MYSQLPORT') ?? ($u['port'] ?? 3306)),
        'name'     => $env('DB_NAME', 'MYSQLDATABASE', 'MYSQL_DATABASE') ?? (isset($u['path']) ? ltrim($u['path'], '/') : 'ecocollect'),
        'user'     => $env('DB_USER', 'MYSQLUSER') ?? (isset($u['user']) ? urldecode($u['user']) : 'ecocollect_app'),
        'password' => $env('DB_PASS', 'MYSQLPASSWORD') ?? (isset($u['pass']) ? urldecode($u['pass']) : 'devpass'),
    ],
    'session_name'     => 'ECOSESSID',
    'session_lifetime' => 3600,      // seconds of inactivity before forced sign-out
    'login_max_attempts' => 5,       // per session, per 15 minutes
];
