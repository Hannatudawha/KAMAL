/* AJAX interaction 3: officer queue – schedule into a slot, confirm collected quantity (atomic transaction), reject.
   Rows update in place without a page reload. */
'use strict';
(() => {
  const { api, h, clear, loading, done, emptyState, errorState, formData, showErrors, clearErrors, busy,
    fmtQty, fmtDate, badge, today, toast, openDialog, closeDialog, debounce, showRequestDetail, state } = App;
  const queue = document.getElementById('queue');
  const tabs = document.querySelectorAll('.tabs [role=tab]');
  const search = document.getElementById('queue-search');
  const assignedOnly = document.getElementById('assigned-only');
  const slotsBox = document.getElementById('slots');
  const deskStats = document.getElementById('desk-stats');
  let status = 'pending';
  let slots = [];

  // ------------------------------------------------------------ queue
  function row(r) {
    const act = [h('button', { class: 'btn btn-ghost btn-sm', type: 'button', onclick: () => showRequestDetail(r.id) }, 'View')];
    if (r.allowed_actions.includes('schedule')) act.push(h('button', { class: 'btn btn-sm', type: 'button', onclick: () => openSchedule(r) }, r.status === 'scheduled' ? 'Reschedule' : 'Schedule'));
    if (r.allowed_actions.includes('confirm')) act.push(h('button', { class: 'btn btn-primary btn-sm', type: 'button', onclick: () => openConfirm(r) }, 'Confirm collection'));
    if (r.allowed_actions.includes('reject')) act.push(h('button', { class: 'btn btn-ghost btn-sm', type: 'button', onclick: () => openReject(r) }, 'Reject'));
    const when = r.slot ? `${fmtDate(r.slot.date)} ${r.slot.start}` : `pref. ${fmtDate(r.preferred_date)}`;
    const qty = r.collection ? `${fmtQty(r.collection.collected_qty, r.material.unit)} ✓` : `~${fmtQty(r.estimated_qty, r.material.unit)}`;
    return h('tr', { id: `row-${r.id}` },
      h('td', { 'data-label': 'Ref' }, r.reference),
      h('td', { 'data-label': 'Material' }, r.material.name),
      h('td', { 'data-label': 'Contributor' }, r.contributor.name),
      h('td', { 'data-label': 'Qty', class: 'num' }, qty),
      h('td', { 'data-label': 'When' }, when, r.slot ? h('div', { class: 'muted' }, r.slot.officer) : null),
      h('td', { 'data-label': 'Status' }, badge(r.status)),
      h('td', { 'data-label': 'Actions' }, h('div', { class: 'actions' }, act)));
  }

  async function loadQueue() {
    loading(queue, 'line', 4);
    const qs = new URLSearchParams();
    if (status) qs.set('status', status);
    if (search.value.trim()) qs.set('q', search.value.trim());
    if (assignedOnly?.checked) qs.set('assigned', '1');
    try {
      const { data, meta } = await api('GET', '/pickup-requests?' + qs);
      renderCounts(meta.status_counts);
      done(queue);
      clear(queue);
      if (!data.length) {
        emptyState(queue, status ? `No ${status} requests${search.value ? ' match your search' : ''}.` : 'No requests found.');
        return;
      }
      queue.append(h('table', { class: 'responsive' },
        h('thead', {}, h('tr', {}, ['Ref', 'Material', 'Contributor', 'Qty', 'When', 'Status', 'Actions'].map((t) => h('th', { class: t === 'Qty' ? 'num' : null }, t)))),
        h('tbody', {}, data.map(row))));
    } catch (err) {
      errorState(queue, err, loadQueue);
    }
  }

  function renderCounts(c) {
    clear(deskStats);
    deskStats.append(h('span', { class: 'stat' }, h('strong', {}, c.pending), 'awaiting'),
      h('span', { class: 'stat' }, h('strong', {}, c.scheduled), 'scheduled'),
      h('span', { class: 'stat' }, h('strong', {}, c.collected), 'collected'));
  }

  function replaceRow(r) {
    const tr = document.getElementById(`row-${r.id}`);
    if (!tr) return;
    if (status && r.status !== status) {
      tr.classList.add('req-item', 'flash');
      setTimeout(() => { tr.remove(); if (!queue.querySelector('tbody tr')) loadQueue(); }, 900);
    } else {
      tr.replaceWith(row(r));
    }
  }

  async function refreshCounts() {
    try { const { meta } = await api('GET', '/pickup-requests?status=pending'); renderCounts(meta.status_counts); } catch { /* ignore */ }
  }

  tabs.forEach((t) => t.addEventListener('click', () => {
    tabs.forEach((x) => x.setAttribute('aria-selected', String(x === t)));
    status = t.dataset.status;
    loadQueue();
  }));
  search.addEventListener('input', debounce(loadQueue, 300));
  assignedOnly?.addEventListener('change', loadQueue);

  // ------------------------------------------------------------ slots
  async function loadSlots() {
    loading(slotsBox, 'line', 2);
    try {
      ({ data: slots } = await api('GET', '/collection-slots?upcoming=1'));
      done(slotsBox);
      clear(slotsBox);
      if (!slots.length) { emptyState(slotsBox, 'No upcoming slots. Create one below.'); return; }
      for (const s of slots) {
        const bar = h('span');
        bar.style.width = `${Math.min(100, (s.booked / s.capacity) * 100)}%`;
        slotsBox.append(h('div', { class: 'slot' },
          h('strong', {}, `${fmtDate(s.date)} · ${s.start}–${s.end}`),
          h('div', { class: 'muted' }, `${s.point.name} · ${s.officer.name}`),
          h('div', {}, `${s.booked}/${s.capacity} booked`),
          h('div', { class: 'cap', 'aria-hidden': 'true' }, bar)));
      }
    } catch (err) {
      errorState(slotsBox, err, loadSlots);
    }
  }

  const slotForm = document.getElementById('slot-form');
  slotForm.slot_date.min = today();
  (async () => {
    try {
      const { data } = await api('GET', '/collection-points');
      data.forEach((p) => slotForm.point_id.append(h('option', { value: p.id }, p.name)));
      if (slotForm.officer_id) {
        const { data: officers } = await api('GET', '/officers');
        officers.forEach((o) => slotForm.officer_id.append(h('option', { value: o.id }, o.full_name)));
      }
    } catch (err) { toast(err.message, true); }
  })();
  slotForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = slotForm.querySelector('[type=submit]');
    clearErrors(slotForm);
    busy(btn, true);
    try {
      const { data } = await api('POST', '/collection-slots', formData(slotForm));
      toast(`Slot created for ${fmtDate(data.date)} at ${data.point.name}.`);
      slotForm.closest('details').open = false;
      loadSlots();
    } catch (err) {
      showErrors(slotForm, err);
    } finally {
      busy(btn, false);
    }
  });

  // ------------------------------------------------------------ schedule
  const schedDlg = document.getElementById('schedule-dialog');
  const schedForm = document.getElementById('schedule-form');
  async function openSchedule(r) {
    clearErrors(schedForm);
    schedForm.id.value = r.id;
    document.getElementById('sd-summary').textContent = `${r.reference} · ${r.material.name} · ${r.contributor.name} · preferred ${fmtDate(r.preferred_date)}`;
    const sel = schedForm.slot_id;
    clear(sel).append(h('option', { value: '' }, 'Loading…'));
    openDialog(schedDlg);
    try {
      const { data: m } = await api('GET', `/material-types/${r.material.id}`);
      const accepted = new Set(m.accepted_at.map((p) => p.id));
      const usable = slots.filter((s) => accepted.has(s.point.id) && (s.booked < s.capacity || (r.slot && r.slot.id === s.id))
        && (state.role === 'admin' || s.officer.id === state.userId));
      clear(sel);
      if (!usable.length) sel.append(h('option', { value: '' }, 'No suitable slot – create one first'));
      usable.forEach((s) => sel.append(h('option', { value: s.id },
        `${fmtDate(s.date)} ${s.start}–${s.end} · ${s.point.name} · ${s.officer.name} (${s.booked}/${s.capacity})`)));
      if (r.slot) sel.value = r.slot.id;
    } catch (err) {
      showErrors(schedForm, err);
    }
  }
  schedForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = schedForm.querySelector('[type=submit]');
    busy(btn, true);
    try {
      const { data } = await api('PATCH', `/pickup-requests/${schedForm.id.value}`, { action: 'schedule', slot_id: schedForm.slot_id.value });
      closeDialog(schedDlg);
      toast(`${data.reference} scheduled for ${fmtDate(data.slot.date)}.`);
      replaceRow(data);
      loadSlots();
      refreshCounts();
    } catch (err) {
      showErrors(schedForm, err);
    } finally {
      busy(btn, false);
    }
  });

  // ------------------------------------------------------------ confirm (atomic transaction on the server)
  const confDlg = document.getElementById('confirm-dialog');
  const confForm = document.getElementById('confirm-form');
  function openConfirm(r) {
    clearErrors(confForm);
    confForm.reset();
    confForm.request_id.value = r.id;
    document.getElementById('cd-unit').textContent = `(${r.material.unit})`;
    document.getElementById('cd-summary').textContent = `${r.reference} · ${r.material.name} from ${r.contributor.name} · estimate ${fmtQty(r.estimated_qty, r.material.unit)}`;
    openDialog(confDlg);
    confForm.collected_qty.focus();
  }
  confForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = confForm.querySelector('[type=submit]');
    busy(btn, true);
    try {
      const body = formData(confForm);
      const { data } = await api('POST', '/collections', body);
      closeDialog(confDlg);
      toast(`${data.reference} confirmed: ${fmtQty(data.collection.collected_qty, data.material.unit)} collected.`);
      replaceRow(data);
      loadSlots();
      refreshCounts();
    } catch (err) {
      showErrors(confForm, err);
    } finally {
      busy(btn, false);
    }
  });

  // ------------------------------------------------------------ reject
  const rejDlg = document.getElementById('reject-dialog');
  const rejForm = document.getElementById('reject-form');
  function openReject(r) { clearErrors(rejForm); rejForm.reset(); rejForm.id.value = r.id; openDialog(rejDlg); }
  rejForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = rejForm.querySelector('[type=submit]');
    busy(btn, true);
    try {
      const { data } = await api('PATCH', `/pickup-requests/${rejForm.id.value}`, { action: 'reject', reason: rejForm.reason.value });
      closeDialog(rejDlg);
      toast(`${data.reference} rejected.`);
      replaceRow(data);
      refreshCounts();
    } catch (err) {
      showErrors(rejForm, err);
    } finally {
      busy(btn, false);
    }
  });

  loadSlots().then(loadQueue);
})();
