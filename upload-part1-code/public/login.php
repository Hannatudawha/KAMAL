<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/views/layout.php';

if (App\Core\Auth::check()) { header('Location: ' . url('index.php')); exit; }
$next = $_GET['next'] ?? '';
// only allow local redirect targets
if (!preg_match('#^/[A-Za-z0-9_\-./?=&%]*$#', $next) || str_starts_with($next, '//')) { $next = ''; }
page_header('Sign in', 'login', ['auth.js']);
?>
<section class="card narrow">
  <h1>Sign in</h1>
  <form id="login-form" class="stack" novalidate data-next="<?= e($next) ?>">
    <div class="form-alert" role="alert" hidden></div>
    <div class="field">
      <label for="email">Email</label>
      <input id="email" name="email" type="email" autocomplete="username" required>
      <p class="field-error" data-for="email"></p>
    </div>
    <div class="field">
      <label for="password">Password</label>
      <input id="password" name="password" type="password" autocomplete="current-password" required>
      <p class="field-error" data-for="password"></p>
    </div>
    <button class="btn btn-primary" type="submit">Sign in</button>
    <p class="muted">No account? <a href="register.php">Register as a contributor</a>.</p>
  </form>
  <details class="demo-accounts">
    <summary>Demo accounts (synthetic)</summary>
    <p>Password for all: <code>Passw0rd!</code></p>
    <ul>
      <li><button type="button" class="link-btn" data-demo="admin@ecocollect.test">admin@ecocollect.test</button> &ndash; administrator</li>
      <li><button type="button" class="link-btn" data-demo="officer1@ecocollect.test">officer1@ecocollect.test</button> &ndash; collection officer</li>
      <li><button type="button" class="link-btn" data-demo="officer2@ecocollect.test">officer2@ecocollect.test</button> &ndash; collection officer</li>
      <li><button type="button" class="link-btn" data-demo="chidi@ecocollect.test">chidi@ecocollect.test</button> &ndash; contributor</li>
      <li><button type="button" class="link-btn" data-demo="fatima@ecocollect.test">fatima@ecocollect.test</button> &ndash; contributor</li>
    </ul>
  </details>
</section>
<?php page_footer();
