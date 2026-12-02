<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/views/layout.php';

$user = page_guard('contributor');
page_header('My pickups', 'requests', ['requests.js']);
?>
<div class="page-head">
  <h1>My pickup requests</h1>
  <div class="stat-row" id="my-stats" aria-label="Request counts"></div>
</div>

<div class="two-col">
  <section class="card" aria-labelledby="new-heading">
    <h2 id="new-heading">Offer materials for pickup</h2>
    <form id="request-form" class="stack" novalidate>
      <div class="form-alert" role="alert" hidden></div>
      <div class="field">
        <label for="material_type_id">Material</label>
        <select id="material_type_id" name="material_type_id" required><option value="">Loading materials…</option></select>
        <p class="hint" id="material-hint"></p>
        <p class="field-error" data-for="material_type_id"></p>
      </div>
      <div class="field">
        <label for="estimated_qty">Estimated quantity <span id="qty-unit" class="muted"></span></label>
        <input id="estimated_qty" name="estimated_qty" type="number" step="0.01" min="0.01" max="10000" required inputmode="decimal">
        <p class="field-error" data-for="estimated_qty"></p>
      </div>
      <div class="field">
        <label for="pickup_address">Pickup address</label>
        <input id="pickup_address" name="pickup_address" required minlength="5" maxlength="200" autocomplete="street-address">
        <p class="field-error" data-for="pickup_address"></p>
      </div>
      <div class="field">
        <label for="preferred_date">Preferred date</label>
        <input id="preferred_date" name="preferred_date" type="date" required>
        <p class="field-error" data-for="preferred_date"></p>
      </div>
      <div class="field">
        <label for="notes">Notes for the collector <span class="muted">(optional)</span></label>
        <textarea id="notes" name="notes" rows="3" maxlength="500"></textarea>
        <p class="field-error" data-for="notes"></p>
      </div>
      <button class="btn btn-primary" type="submit">Submit request</button>
    </form>
  </section>

  <section class="card" aria-labelledby="list-heading">
    <div class="card-head">
      <h2 id="list-heading">My requests</h2>
      <label class="inline-select">Status
        <select id="status-filter">
          <option value="">All</option><option>pending</option><option>scheduled</option>
          <option>collected</option><option>cancelled</option><option>rejected</option>
        </select>
      </label>
    </div>
    <div id="my-requests" class="list" aria-live="polite" aria-busy="false"></div>
  </section>
</div>

<dialog id="detail-dialog" class="dialog" aria-labelledby="dd-title">
  <div class="dialog-body" id="dd-body"></div>
  <form method="dialog" class="dialog-actions"><button class="btn btn-ghost">Close</button></form>
</dialog>

<dialog id="edit-dialog" class="dialog" aria-labelledby="ed-title">
  <form id="edit-form" class="stack dialog-body" novalidate>
    <h2 id="ed-title">Edit request</h2>
    <div class="form-alert" role="alert" hidden></div>
    <input type="hidden" name="id">
    <div class="field"><label for="ed-qty">Estimated quantity</label>
      <input id="ed-qty" name="estimated_qty" type="number" step="0.01" required><p class="field-error" data-for="estimated_qty"></p></div>
    <div class="field"><label for="ed-addr">Pickup address</label>
      <input id="ed-addr" name="pickup_address" required><p class="field-error" data-for="pickup_address"></p></div>
    <div class="field"><label for="ed-date">Preferred date</label>
      <input id="ed-date" name="preferred_date" type="date" required><p class="field-error" data-for="preferred_date"></p></div>
    <div class="field"><label for="ed-notes">Notes</label>
      <textarea id="ed-notes" name="notes" rows="3"></textarea><p class="field-error" data-for="notes"></p></div>
    <div class="dialog-actions">
      <button type="button" class="btn btn-ghost" data-close>Cancel</button>
      <button class="btn btn-primary" type="submit">Save changes</button>
    </div>
  </form>
</dialog>
<?php page_footer();
