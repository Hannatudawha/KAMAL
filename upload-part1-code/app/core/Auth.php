<?php
declare(strict_types=1);

namespace App\Core;

use App\Repositories\UserRepository;

/**
 * Authentication + role-based authorization helpers.
 * The session stores only the user id; role and active flag are re-read from
 * the database on each request so that a demoted/deactivated user loses
 * access immediately.
 */
final class Auth
{
    public const ROLES = ['contributor', 'officer', 'admin'];
    private static ?array $cached = null;
    private static bool $loaded = false;

    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $id = $_SESSION['user_id'] ?? null;
            if ($id) {
                $u = (new UserRepository())->findById((int)$id);
                if ($u && (int)$u['is_active'] === 1) {
                    self::$cached = $u;
                } else {
                    unset($_SESSION['user_id']);
                }
            }
        }
        return self::$cached;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int)$u['id'] : null;
    }

    public static function role(): ?string
    {
        return self::user()['role'] ?? null;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function hasRole(string ...$roles): bool
    {
        $r = self::role();
        return $r !== null && in_array($r, $roles, true);
    }

    /** Require a signed-in user, optionally with one of the given roles. */
    public static function require(string ...$roles): array
    {
        $u = self::user();
        if (!$u) {
            throw HttpException::unauthenticated();
        }
        if ($roles && !in_array($u['role'], $roles, true)) {
            throw HttpException::forbidden('This action requires the ' . implode(' or ', $roles) . ' role.');
        }
        return $u;
    }

    public static function login(array $user): void
    {
        session_regenerate_id(true);           // prevent session fixation
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        self::$cached = $user;
        self::$loaded = true;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
        }
        session_destroy();
        self::$cached = null;
    }

    /** Public, non-sensitive view of a user. */
    public static function publicUser(?array $u): ?array
    {
        if (!$u) {
            return null;
        }
        return [
            'id'        => (int)$u['id'],
            'full_name' => $u['full_name'],
            'email'     => $u['email'],
            'role'      => $u['role'],
        ];
    }
}
