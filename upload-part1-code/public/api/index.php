<?php
declare(strict_types=1);

/**
 * REST API front controller.  Every /api/* request is routed here
 * (Apache .htaccess rewrite or the PHP built-in server router).
 */
require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Controllers\AuthController;
use App\Controllers\MaterialController;
use App\Controllers\OperationsController;
use App\Controllers\PickupRequestController;
use App\Core\Csrf;
use App\Core\Http;
use App\Core\HttpException;
use App\Core\Router;

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$base = rtrim((string)config('base_url', ''), '/') . '/api';
$path = '/' . trim(substr($path, strpos($path, $base) === 0 ? strlen($base) : 0), '/');
if (str_starts_with($path, '/index.php')) {
    $path = '/' . trim(substr($path, 10), '/');
}

$r = new Router();
$auth = new AuthController();
$mat  = new MaterialController();
$req  = new PickupRequestController();
$ops  = new OperationsController();

// --- authentication
$r->add('POST', '/auth/register', fn() => $auth->register());
$r->add('POST', '/auth/login',    fn() => $auth->login());
$r->add('POST', '/auth/logout',   fn() => $auth->logout());
$r->add('GET',  '/auth/me',       fn() => $auth->me());
// --- material category directory
$r->add('GET',    '/categories',              fn() => $mat->categories());
$r->add('GET',    '/collection-points',       fn() => $mat->points());
$r->add('GET',    '/material-types',          fn() => $mat->index());
$r->add('POST',   '/material-types',          fn() => $mat->store());
$r->add('GET',    '/material-types/{id}',     fn($p) => $mat->show($p));
$r->add('PUT',    '/material-types/{id}',     fn($p) => $mat->update($p));
$r->add('DELETE', '/material-types/{id}',     fn($p) => $mat->destroy($p));
// --- pickup workflow
$r->add('GET',    '/pickup-requests',         fn() => $req->index());
$r->add('POST',   '/pickup-requests',         fn() => $req->store());
$r->add('GET',    '/pickup-requests/{id}',    fn($p) => $req->show($p));
$r->add('PATCH',  '/pickup-requests/{id}',    fn($p) => $req->update($p));
// --- scheduling, confirmation, summary
$r->add('GET',    '/collection-slots',        fn() => $ops->slots());
$r->add('POST',   '/collection-slots',        fn() => $ops->createSlot());
$r->add('POST',   '/collections',             fn() => $ops->confirm());
$r->add('PATCH',  '/collections/{id}',        fn($p) => $ops->correct($p));
$r->add('GET',    '/summary',                 fn() => $ops->summary());
// --- administration
$r->add('GET',    '/users',                   fn() => $ops->users());
$r->add('PATCH',  '/users/{id}',              fn($p) => $ops->updateUser($p));
$r->add('GET',    '/officers',                fn() => $ops->officers());

try {
    // CSRF on every state-changing method (login/register included, token from GET /auth/me)
    if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        Csrf::verify(Csrf::fromRequest());
    }
    $r->dispatch($method, $path);
} catch (HttpException $e) {
    Http::error($e);
} catch (PDOException $e) {
    error_log('[ecocollect] DB error: ' . $e->getMessage());
    $code = (int)($e->errorInfo[1] ?? 0);
    if ($code === 1062) {
        Http::error(HttpException::conflict('That record already exists.'));
    } elseif (in_array($code, [3819, 4025, 1451, 1452], true)) {   // CHECK / FK violations
        Http::error(new HttpException(422, 'The data violates a database constraint.', 'constraint_violation'));
    } else {
        Http::error(new HttpException(500, 'A server error occurred. Please try again later.', 'server_error'));
    }
} catch (Throwable $e) {
    error_log('[ecocollect] ' . $e);
    Http::error(new HttpException(500, 'A server error occurred. Please try again later.', 'server_error'));
}
