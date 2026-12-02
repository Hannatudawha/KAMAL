<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Synchroniser-token CSRF protection. The token lives in the session and is
 * sent by the front end in the X-CSRF-Token header (fetch) or a hidden
 * `_csrf` field (HTML forms). Compared in constant time.
 */
final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function verify(?string $supplied): void
    {
        $expected = $_SESSION['csrf'] ?? '';
        if (!is_string($supplied) || $supplied === '' || $expected === '' || !hash_equals($expected, $supplied)) {
            throw new HttpException(403, 'Missing or invalid CSRF token. Refresh the page and try again.', 'csrf_invalid');
        }
    }

    public static function fromRequest(): ?string
    {
        return $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? null);
    }
}
