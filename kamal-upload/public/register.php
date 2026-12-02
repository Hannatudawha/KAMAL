<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/views/layout.php';

if (App\Core\Auth::check()) { header('Location: ' . url('index.php')); exit; }
page_header('Register', 'register', ['auth.js']);
?>
<section class="card narrow">
  <h1>Create a contributor account</h1>
  <p class="muted">Collection officer and administrator roles are granted by an administrator.</p>
  <form id="register-form" class="stack" novalidate>
    <div class="form-alert" role="alert" hidden></div>
    <div class="field">
      <label for="full_name">Full name</label>
      <input id="full_name" name="full_name" autocomplete="name" required minlength="2" maxlength="100">
      <p class="field-error" data-for="full_name"></p>
    </div>
    <div class="field">
      <label for="email">Email</label>
      <input id="email" name="email" type="email" autocomplete="email" required maxlength="150">
      <p class="field-error" data-for="email"></p>
    </div>
    <div class="field">
      <label for="phone">Phone <span class="muted">(optional, shared only with collection staff)</span></label>
      <input id="phone" name="phone" type="tel" autocomplete="tel" maxlength="20">
      <p class="field-error" data-for="phone"></p>
    </div>
    <div class="field">
      <label for="password">Password</label>
      <input id="password" name="password" type="password" autocomplete="new-password" required minlength="8">
      <p class="hint">At least 8 characters with a letter and a number.</p>
      <p class="field-error" data-for="password"></p>
    </div>
    <div class="field">
      <label for="password_confirm">Confirm password</label>
      <input id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" required>
      <p class="field-error" data-for="password_confirm"></p>
    </div>
    <button class="btn btn-primary" type="submit">Create account</button>
  </form>
</section>
<?php page_footer();
