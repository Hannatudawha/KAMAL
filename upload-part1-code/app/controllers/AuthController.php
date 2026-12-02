<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Http;
use App\Services\AuthService;

final class AuthController
{
    public function register(): void
    {
        $u = (new AuthService())->register(Http::body());
        Http::json(['user' => Auth::publicUser($u), 'csrf_token' => Csrf::token()], 201);
    }

    public function login(): void
    {
        $u = (new AuthService())->login(Http::body());
        Http::json(['user' => Auth::publicUser($u), 'csrf_token' => Csrf::token()]);
    }

    public function logout(): void
    {
        Auth::logout();
        Http::json(['ok' => true]);
    }

    public function me(): void
    {
        Http::json(['user' => Auth::publicUser(Auth::user()), 'csrf_token' => Csrf::token()]);
    }
}
