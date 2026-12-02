<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/views/layout.php';

$user = page_guard('officer', 'admin');
page_header('Collection desk', 'officer', ['officer.js']);
?>
<div class="page-head">
  <h1>Collection desk</h1>
  <div class="stat-row" id="desk-stats"></div>
</div>

<div class="tabs" role="tablist" aria-label="Request queues">
  <button role="tab" aria-selected="true"  data-status="pending"   id="tab-pending">Awaiting scheduling</button>
  <button role="tab" aria-selected="false" data-status="scheduled" id="tab-scheduled">Scheduled</button>
  <button role="tab" aria-selected="false" data-status="collected" id="tab-collected">Collected</button>
  <button role="tab" aria-selected="false" data-status=""          id="tab-all">All</button>
</div>

<div class="two-col wide-left">
  <section class="card" aria-labelledby="queue-heading">
    <div class="card-head">
      <h2 id="queue-heading">Requests</h2>
      <?php if ($user['role'] === 'officer'): ?>
      <label class="inline-select"><input type="checkbox" id="assigned-only"> Only my slots</label>
      <?php endif; ?>
      <input type="search" id="queue-search" placeholder="Search ref, name, material" aria-label="Search requests" maxlength="60">
    </div>
    <div id="queue" class="table-wrap" aria-live="polite" aria-busy="false"></div>
  </section>

  <section class="card" aria-labelledby="slots-heading">
    <h2 id="slots-heading">Upcoming collection slots</h2>
    <div id="slots" class="list"></div>
    <details class="new-slot">
      <summary class="btn btn-ghost btn-sm">+ New slot</summary>
      <form id="slot-form" class="stack" novalidate>
        <div class="form-alert" role="alert" hidden></div>
        <div class="field"><label for="s-point">Collection point (depot)</label>
          <select id="s-point" name="point_id" required></select><p class="field-error" data-for="point_id"></p></div>
        <?php if ($user['role'] === 'admin'): ?>
        <div class="field"><label for="s-officer">Officer</label>
          <select id="s-officer" name="officer_id" required></select><p class="field-error" data-for="officer_id"></p></div>
        <?php endif; ?>
        <div class="field"><label for="s-date">Date</label>
          <input id="s-date" name="slot_date" type="date" required><p class="field-error" data-for="slot_date"></p></div>
        <div class="row">
          <div class="field"><label for="s-start">Start</label>
            <input id="s-start" name="start_time" type="time" value="09:00" required><p class="field-error" data-for="start_time"></p></div>
          <div class="field"><label for="s-end">End</label>
            <input id="s-end" name="end_time" type="time" value="12:00" required><p class="field-error" data-for="end_time"></p></div>
          <div class="field"><label for="s-cap">Capacity</label>
            <input id="s-cap" name="capacity" type="number" min="1" max="50" value="5" required><p class="field-error" data-for="capacity"></p></div>
        </div>
        <button class="btn btn-primary" type="submit">Create slot</button>
      </form>
    </details>
  </section>
</div>

<dialog id="schedule-dialog" class="dialog" aria-labelledby="sd-title">
  <form id="schedule-form" class="stack dialog-body" novalidate>
    <h2 id="sd-title">Schedule pickup</h2>
    <p id="sd-summary" class="muted"></p>
    <div class="form-alert" role="alert" hidden></div>
    <input type="hidden" name="id">
    <div class="field"><label for="sd-slot">Collection slot</label>
      <select id="sd-slot" name="slot_id" required></select>
      <p class="hint">Only slots whose depot accepts this material and that have space are listed.</p>
      <p class="field-error" data-for="slot_id"></p></div>
    <div class="dialog-actions">
      <button type="button" class="btn btn-ghost" data-close>Cancel</button>
      <button class="btn btn-primary" type="submit">Schedule</button>
    </div>
  </form>
</dialog>

<dialog id="confirm-dialog" class="dialog" aria-labelledby="cd-title">
  <form id="confirm-form" class="stack dialog-body" novalidate>
    <h2 id="cd-title">Confirm collection</h2>
    <p id="cd-summary" class="muted"></p>
    <div class="form-alert" role="alert" hidden></div>
    <input type="hidden" name="request_id">
    <div class="field"><label for="cd-qty">Collected quantity <span id="cd-unit" class="muted"></span></label>
      <input id="cd-qty" name="collected_qty" type="number" step="0.01" min="0.01" max="10000" required inputmode="decimal">
      <p class="hint">Weigh or count on site. Only this confirmed figure appears in summaries.</p>
      <p class="field-error" data-for="collected_qty"></p></div>
    <div class="field"><label for="cd-remarks">Remarks <span class="muted">(optional)</span></label>
      <input id="cd-remarks" name="remarks" maxlength="255"><p class="field-error" data-for="remarks"></p></div>
    <div class="dialog-actions">
      <button type="button" class="btn btn-ghost" data-close>Cancel</button>
      <button class="btn btn-primary" type="submit">Confirm collection</button>
    </div>
  </form>
</dialog>

<dialog id="reject-dialog" class="dialog" aria-labelledby="rd-title">
  <form id="reject-form" class="stack dialog-body" novalidate>
    <h2 id="rd-title">Reject request</h2>
    <div class="form-alert" role="alert" hidden></div>
    <input type="hidden" name="id">
    <div class="field"><label for="rd-reason">Reason (shown to the contributor)</label>
      <input id="rd-reason" name="reason" required minlength="5" maxlength="255"><p class="field-error" data-for="reason"></p></div>
    <div class="dialog-actions">
      <button type="button" class="btn btn-ghost" data-close>Cancel</button>
      <button class="btn btn-danger" type="submit">Reject</button>
    </div>
  </form>
</dialog>

<dialog id="detail-dialog" class="dialog" aria-labelledby="dd-title">
  <div class="dialog-body" id="dd-body"></div>
  <form method="dialog" class="dialog-actions"><button class="btn btn-ghost">Close</button></form>
</dialog>
<?php page_footer();
