<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/views/layout.php';

$user = page_guard('admin');
page_header('Administration', 'admin', ['admin.js']);
?>
<h1>Administration</h1>
<div class="two-col">
  <section class="card" aria-labelledby="mat-heading">
    <div class="card-head">
      <h2 id="mat-heading">Material types</h2>
      <button class="btn btn-primary btn-sm" id="new-material" type="button">+ New material</button>
    </div>
    <div id="materials" class="table-wrap" aria-live="polite"></div>
  </section>
  <section class="card" aria-labelledby="users-heading">
    <div class="card-head">
      <h2 id="users-heading">Users</h2>
      <select id="user-role-filter" aria-label="Filter by role">
        <option value="">All roles</option><option>contributor</option><option>officer</option><option>admin</option>
      </select>
    </div>
    <div id="users" class="table-wrap" aria-live="polite"></div>
  </section>
</div>

<dialog id="material-edit" class="dialog" aria-labelledby="me-title">
  <form id="material-form" class="stack dialog-body" novalidate>
    <h2 id="me-title">Material</h2>
    <div class="form-alert" role="alert" hidden></div>
    <input type="hidden" name="id">
    <div class="field"><label for="me-name">Name</label><input id="me-name" name="name" required maxlength="80"><p class="field-error" data-for="name"></p></div>
    <div class="row">
      <div class="field"><label for="me-cat">Category</label><select id="me-cat" name="category_id" required></select><p class="field-error" data-for="category_id"></p></div>
      <div class="field"><label for="me-unit">Unit</label><select id="me-unit" name="unit"><option>kg</option><option>item</option></select><p class="field-error" data-for="unit"></p></div>
      <div class="field"><label for="me-min">Min. pickup</label><input id="me-min" name="min_pickup_qty" type="number" step="0.01" min="0.01" required><p class="field-error" data-for="min_pickup_qty"></p></div>
    </div>
    <div class="field"><label for="me-desc">Description</label><textarea id="me-desc" name="description" rows="2" maxlength="500"></textarea><p class="field-error" data-for="description"></p></div>
    <div class="field"><label for="me-notes">Handling notes (signed-in users only)</label><textarea id="me-notes" name="handling_notes" rows="2" maxlength="500"></textarea><p class="field-error" data-for="handling_notes"></p></div>
    <fieldset class="field"><legend>Accepted at</legend><div id="me-points" class="checks"></div><p class="field-error" data-for="point_ids"></p></fieldset>
    <label class="checkbox"><input type="checkbox" name="is_active" value="1" checked> Active (visible in directory)</label>
    <div class="dialog-actions">
      <button type="button" class="btn btn-ghost" data-close>Cancel</button>
      <button class="btn btn-primary" type="submit">Save</button>
    </div>
  </form>
</dialog>
<?php page_footer();
