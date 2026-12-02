<?php
declare(strict_types=1);

/**
 * Application bootstrap: configuration, autoloading, secure session start,
 * security headers. Every entry point (page, REST API, SOAP) includes this file.
 */

define('APP_ROOT', __DIR__);

$configFile = APP_ROOT . '/config.php';
if (!is_file($configFile)) {
    $configFile = APP_ROOT . '/config.example.php';
}
$GLOBALS['config'] = require $configFile;

function config(string $key, $default = null)
{
    $value = $GLOBALS['config'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

// PSR-4-style autoloader for the App\ namespace
spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $map = [
        'Core/'         => '/core/',
        'Repositories/' => '/repositories/',
        'Services/'     => '/services/',
        'Controllers/'  => '/controllers/',
    ];
    foreach ($map as $ns => $dir) {
        if (str_starts_with($relative, $ns)) {
            $file = APP_ROOT . $dir . substr($relative, strlen($ns)) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

/** Escape for HTML output. */
function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    return rtrim((string)config('base_url', ''), '/') . '/' . ltrim($path, '/');
}

// ---------------------------------------------------------------------------
// Secure session
// ---------------------------------------------------------------------------
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    session_name((string)config('session_name', 'ECOSESSID'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https() || config('env') === 'production',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();

    // idle timeout
    $now = time();
    if (isset($_SESSION['last_seen']) && $now - $_SESSION['last_seen'] > (int)config('session_lifetime', 3600)) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = $now;

    // security headers
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}
