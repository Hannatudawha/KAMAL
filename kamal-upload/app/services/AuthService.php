<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Validator;
use App\Repositories\UserRepository;

final class AuthService
{
    public function __construct(private UserRepository $users = new UserRepository()) {}

    /** Public self-registration always creates a contributor; staff roles are granted by an admin. */
    public function register(array $input): array
    {
        $d = Validator::validate($input, [
            'full_name' => 'required|string|min:2|max:100|nohtml',
            'email'     => 'required|email|max:150',
            'phone'     => 'phone',
            'password'  => 'required|password|max:72',
        ]);
        if (($input['password_confirm'] ?? null) !== $input['password']) {
            throw HttpException::validation(['password_confirm' => 'Passwords do not match.']);
        }
        $email = strtolower($d['email']);
        if ($this->users->emailExists($email)) {
            throw HttpException::validation(['email' => 'An account with this email already exists.']);
        }
        $id = $this->users->create($d['full_name'], $email, password_hash($d['password'], PASSWORD_DEFAULT), 'contributor', $d['phone']);
        $user = $this->users->findById($id);
        Auth::login($user);
        return $user;
    }

    public function login(array $input): array
    {
        $d = Validator::validate($input, ['email' => 'required|email', 'password' => 'required|string']);

        // simple per-session throttle against password guessing
        $window = 900;
        $attempts = array_filter($_SESSION['login_attempts'] ?? [], fn($t) => $t > time() - $window);
        if (count($attempts) >= (int)config('login_max_attempts', 5)) {
            throw new HttpException(429, 'Too many failed sign-in attempts. Try again in 15 minutes.', 'too_many_attempts');
        }

        $user = $this->users->findByEmailWithHash(strtolower($d['email']));
        // same message whether the email or the password is wrong (no account enumeration)
        if (!$user || !password_verify($d['password'], $user['password_hash'])) {
            $attempts[] = time();
            $_SESSION['login_attempts'] = $attempts;
            throw new HttpException(401, 'Incorrect email or password.', 'invalid_credentials');
        }
        if ((int)$user['is_active'] !== 1) {
            throw new HttpException(403, 'This account has been deactivated.', 'account_inactive');
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->users->updatePasswordHash((int)$user['id'], password_hash($d['password'], PASSWORD_DEFAULT));
        }
        unset($_SESSION['login_attempts']);
        Auth::login($user);
        return $user;
    }
}
