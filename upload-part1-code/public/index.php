<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/views/layout.php';

$user = page_guard();   // public page
page_header('Material directory', 'directory', ['directory.js']);
?>
<section class="hero">
  <div>
    <h1>What can be recycled, and where?</h1>
    <p class="lead">Search the material directory, see which collection points accept each material, and
      <?= $user && $user['role'] === 'contributor' ? '<a href="requests.php">request a pickup</a>' : 'sign in as a contributor to request a pickup' ?>.</p>
  </div>
</section>

<section class="card" aria-labelledby="dir-heading">
  <h2 id="dir-heading" class="sr-only">Material directory</h2>
  <form id="dir-filters" class="filters" role="search" autocomplete="off">
    <div class="field grow">
      <label for="f-q">Search materials</label>
      <input id="f-q" name="q" type="search" placeholder="e.g. bottles, cardboard, phones" maxlength="80">
    </div>
    <div class="field">
      <label for="f-category">Category</label>
      <select id="f-category" name="category"><option value="">All categories</option></select>
    </div>
    <div class="field">
      <label for="f-point">Accepted at</label>
      <select id="f-point" name="point"><option value="">Any collection point</option></select>
    </div>
    <?php if ($user && $user['role'] === 'admin'): ?>
    <div class="field checkbox">
      <label><input type="checkbox" name="include_inactive" value="1"> Include inactive</label>
    </div>
    <?php endif; ?>
  </form>
  <div class="chips" id="category-chips" aria-label="Quick category filter"></div>
  <p class="result-meta" id="dir-meta" aria-live="polite"></p>
  <div id="dir-results" class="grid-cards" aria-busy="false"></div>
  <div class="pager" id="dir-pager" hidden>
    <button class="btn btn-ghost" id="dir-prev" type="button">&larr; Previous</button>
    <span id="dir-page"></span>
    <button class="btn btn-ghost" id="dir-next" type="button">Next &rarr;</button>
  </div>
</section>

<dialog id="material-dialog" class="dialog" aria-labelledby="md-title">
  <div class="dialog-body" id="md-body"></div>
  <form method="dialog" class="dialog-actions"><button class="btn btn-ghost">Close</button></form>
</dialog>
<?php page_footer();
