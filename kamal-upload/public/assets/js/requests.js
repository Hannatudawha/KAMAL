/* AJAX interaction 2: contributor creates, edits and cancels pickup requests; list and counts update in place. */
'use strict';
(() => {
  const { api, h, clear, loading, done, emptyState, errorState, formData, showErrors, clearErrors, busy,
    fmtQty, fmtDate, badge, today, toast, openDialog, closeDialog, showRequestDetail } = App;
  const form = document.getElementById('request-form');
  const list = document.getElementById('my-requests');
  const statusFilter = document.getElementById('status-filter');
  const stats = document.getElementById('my-stats');
  const materialSel = form.material_type_id;
  const materials = new Map();

  form.preferred_date.min = today();

  async function loadMaterials() {
    try {
      const { data } = await api('GET', '/material-types?per_page=50');
      clear(materialSel).append(h('option', { value: '' }, 'Choose a material…'));
      const groups = {};
      for (const m of data) {
        materials.set(String(m.id), m);
        (groups[m.category.name] ||= h('optgroup', { label: m.category.name })).append(h('option', { value: m.id }, m.name));
      }
      Object.values(groups).forEach((g) => materialSel.append(g));
      const pre = new URLSearchParams(location.search).get('material');
      if (pre && materials.has(pre)) { materialSel.value = pre; onMaterial(); }
    } catch (err) {
      clear(materialSel).append(h('option', { value: '' }, 'Could not load materials'));
      toast(err.message, true);
    }
  }

  function onMaterial() {
    const m = materials.get(materialSel.value);
    document.getElementById('qty-unit').textContent = m ? `(${m.unit})` : '';
    document.getElementById('material-hint').textContent = m ? `Minimum ${fmtQty(m.min_pickup_qty, m.unit)}. ${m.handling_notes || ''}` : '';
    form.estimated_qty.step = m && m.unit === 'item' ? '1' : '0.01';
  }
  materialSel.addEventListener('change', onMaterial);

  function renderStats(counts) {
    clear(stats);
    for (const [k, v] of Object.entries(counts)) stats.append(h('span', { class: 'stat' }, h('strong', {}, v), k));
  }

  function item(r, flash = false) {
    const actions = [];
    actions.push(h('button', { class: 'btn btn-ghost btn-sm', type: 'button', onclick: () => showRequestDetail(r.id) }, 'Details'));
    if (r.allowed_actions.includes('update')) actions.push(h('button', { class: 'btn btn-ghost btn-sm', type: 'button', onclick: () => edit(r) }, 'Edit'));
    if (r.allowed_actions.includes('cancel')) actions.push(h('button', { class: 'btn btn-ghost btn-sm', type: 'button', onclick: (e) => cancel(r, e.currentTarget) }, 'Cancel'));
    let sub = `${fmtQty(r.estimated_qty, r.material.unit)} estimated · preferred ${fmtDate(r.preferred_date)}`;
    if (r.slot && r.status === 'scheduled') sub = `Scheduled ${fmtDate(r.slot.date)} ${r.slot.start}–${r.slot.end} with ${r.slot.officer}`;
    if (r.collection) sub = `Collected ${fmtQty(r.collection.collected_qty, r.material.unit)} (estimate ${fmtQty(r.estimated_qty, r.material.unit)}) on ${fmtDate(r.collection.confirmed_at)}`;
    if (r.status === 'rejected') sub = `Rejected: ${r.rejection_reason}`;
    return h('article', { class: 'req-item' + (flash ? ' flash' : ''), id: `req-${r.id}` },
      h('h3', {}, `${r.material.name} `, h('span', { class: 'muted' }, r.reference)),
      badge(r.status),
      h('div', { class: 'sub' }, sub),
      h('div', { class: 'actions' }, actions));
  }

  async function loadList(flashId = null) {
    loading(list, 'line', 3);
    const qs = new URLSearchParams({ mine: '1' });
    if (statusFilter.value) qs.set('status', statusFilter.value);
    try {
      const { data, meta } = await api('GET', '/pickup-requests?' + qs);
      renderStats(meta.status_counts);
      done(list);
      clear(list);
      if (!data.length) {
        emptyState(list, statusFilter.value ? `You have no ${statusFilter.value} requests.` : 'You have not requested any pickups yet. Use the form to offer your first materials.');
        return;
      }
      data.forEach((r) => list.append(item(r, r.id === flashId)));
    } catch (err) {
      errorState(list, err, () => loadList());
    }
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = form.querySelector('[type=submit]');
    clearErrors(form);
    busy(btn, true);
    try {
      const { data } = await api('POST', '/pickup-requests', formData(form));
      toast(`Request ${data.reference} submitted.`);
      form.reset();
      onMaterial();
      statusFilter.value = '';
      await loadList(data.id);
    } catch (err) {
      showErrors(form, err);
    } finally {
      busy(btn, false);
    }
  });

  async function cancel(r, btn) {
    if (!confirm(`Cancel request ${r.reference}?`)) return;
    busy(btn, true);
    try {
      const { data } = await api('PATCH', `/pickup-requests/${r.id}`, { action: 'cancel', note: 'Cancelled by contributor' });
      document.getElementById(`req-${r.id}`)?.replaceWith(item(data, true));
      toast(`${data.reference} cancelled.`);
      api('GET', '/pickup-requests?mine=1').then((res) => renderStats(res.meta.status_counts)).catch(() => {});
    } catch (err) {
      toast(err.message, true);
      busy(btn, false);
    }
  }

  const editDlg = document.getElementById('edit-dialog');
  const editForm = document.getElementById('edit-form');
  function edit(r) {
    clearErrors(editForm);
    editForm.id.value = r.id;
    editForm.estimated_qty.value = r.estimated_qty;
    editForm.pickup_address.value = r.pickup_address;
    editForm.preferred_date.value = r.preferred_date;
    editForm.preferred_date.min = today();
    editForm.notes.value = r.notes || '';
    openDialog(editDlg);
  }
  editForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = editForm.querySelector('[type=submit]');
    const { id, ...body } = formData(editForm);
    busy(btn, true);
    try {
      const { data } = await api('PATCH', `/pickup-requests/${id}`, { action: 'update', ...body });
      document.getElementById(`req-${id}`)?.replaceWith(item(data, true));
      closeDialog(editDlg);
      toast('Request updated.');
    } catch (err) {
      showErrors(editForm, err);
    } finally {
      busy(btn, false);
    }
  });

  statusFilter.addEventListener('change', () => loadList());
  loadMaterials();
  loadList();
})();
