<?php
// Fallback non-JS sign-out (POST with CSRF token)
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    App\Core\Csrf::verify(App\Core\Csrf::fromRequest());
    App\Core\Auth::logout();
}
header('Location: ' . url('index.php'));
