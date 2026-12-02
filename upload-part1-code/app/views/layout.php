<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;

/**
 * Presentation-tier helpers. Pages call page_guard() (server-side
 * authorization), then page_header()/page_footer(). No business logic here.
 */

function page_guard(string ...$roles): ?array
{
    $user = Auth::user();
    if ($roles && !$user) {
        header('Location: ' . url('login.php?next=' . urlencode($_SERVER['REQUEST_URI'] ?? '/')));
        exit;
    }
    if ($roles && !in_array($user['role'], $roles, true)) {
        http_response_code(403);
        page_header('Access denied', '');
        echo '<section class="card narrow"><h1>403 &ndash; Access denied</h1><p>This page is only available to: '
            . e(implode(', ', $roles)) . '.</p><p><a class="btn" href="' . e(url('index.php')) . '">Back to the directory</a></p></section>';
        page_footer();
        exit;
    }
    return $user;
}

function nav_items(?array $user): array
{
    $items = [['index.php', 'Directory', 'directory']];
    if (!$user) {
        return array_merge($items, [['login.php', 'Sign in', 'login'], ['register.php', 'Register', 'register']]);
    }
    switch ($user['role']) {
        case 'contributor':
            $items[] = ['requests.php', 'My pickups', 'requests'];
            break;
        case 'officer':
            $items[] = ['officer.php', 'Collection desk', 'officer'];
            break;
        case 'admin':
            $items[] = ['officer.php', 'Collection desk', 'officer'];
            $items[] = ['admin.php', 'Administration', 'admin'];
            break;
    }
    $items[] = ['summary.php', 'Summary', 'summary'];
    $items[] = ['soap-demo.php', 'SOAP demo', 'soap'];
    return $items;
}

function page_header(string $title, string $active, array $scripts = []): void
{
    $user = Auth::user();
    $GLOBALS['page_scripts'] = $scripts;
    ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= e(Csrf::token()) ?>">
  <meta name="api-base" content="<?= e(url('api')) ?>">
  <meta name="user-role" content="<?= e($user['role'] ?? 'guest') ?>">
  <meta name="user-id" content="<?= e((string)($user['id'] ?? '')) ?>">
  <title><?= e($title) ?> · EcoCollect</title>
  <link rel="icon" href="<?= e(url('assets/img/logo.svg')) ?>" type="image/svg+xml">
  <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand" href="<?= e(url('index.php')) ?>">
      <img src="<?= e(url('assets/img/logo.svg')) ?>" alt="" width="28" height="28"> EcoCollect
    </a>
    <button class="nav-toggle" aria-expanded="false" aria-controls="site-nav">Menu</button>
    <nav id="site-nav" class="site-nav" aria-label="Main">
      <?php foreach (nav_items($user) as [$href, $label, $key]): ?>
        <a href="<?= e(url($href)) ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
      <?php endforeach; ?>
      <?php if ($user): ?>
        <span class="user-chip" title="<?= e($user['email']) ?>"><?= e($user['full_name']) ?> <small class="role role-<?= e($user['role']) ?>"><?= e($user['role']) ?></small></span>
        <button type="button" class="btn btn-ghost btn-sm" id="logout-btn">Sign out</button>
      <?php endif; ?>
    </nav>
  </div>
</header>
<main id="main" class="container">
<div id="toast-region" class="toast-region" role="status" aria-live="polite"></div>
    <?php
}

function page_footer(): void
{
    ?>
</main>
<footer class="site-footer">
  <div class="container">EcoCollect &middot; recyclable pickup tracker &middot; synthetic demo data only</div>
</footer>
<script src="<?= e(url('assets/js/app.js')) ?>"></script>
<?php foreach ($GLOBALS['page_scripts'] ?? [] as $s): ?>
<script src="<?= e(url('assets/js/' . $s)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
    <?php
}
