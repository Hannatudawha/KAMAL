<?php
/**
 * Router for PHP's built-in development server:
 *   php -S localhost:8000 -t public public/router.php
 * Mirrors the Apache .htaccess rewrites.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/api/') || $path === '/api') {
    require __DIR__ . '/api/index.php';
    return true;
}
if ($path === '/soap' || $path === '/soap/') {
    require __DIR__ . '/soap/server.php';
    return true;
}
return false;   // serve the requested file as-is
