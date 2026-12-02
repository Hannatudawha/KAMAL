/* Admin: material-type CRUD and user role management via the REST API. */
'use strict';
(() => {
  const { api, h, clear, loading, done, emptyState, errorState, formData, showErrors, clearErrors, busy, toast, openDialog, closeDialog, fmtQty } = App;
  const matBox = document.getElementById('materials');
  const userBox = document.getElementById('users');
  const dlg = document.getElementById('material-edit');
  const form = document.getElementById('material-form');
  const roleFilter = document.getElementById('user-role-filter');

  async function loadMaterials() {
    loading(matBox, 'line', 4);
    try {
      const { data } = await api('GET', '/material-types?include_inactive=1&per_page=50');
      done(matBox); clear(matBox);
      if (!data.length) { emptyState(matBox, 'No materials yet.'); return; }
      matBox.append(h('table', { class: 'responsive' },
        h('thead', {}, h('tr', {}, h('th', {}, 'Name'), h('th', {}, 'Category'), h('th', {}, 'Points'), h('th', {}, 'Status'), h('th', {}, ''))),
        h('tbody', {}, data.map((m) => h('tr', { class: m.is_active ? '' : 'inactive' },
          h('td', { 'data-label': 'Name' }, m.name, h('div', { class: 'muted' }, `min ${fmtQty(m.min_pickup_qty, m.unit)}`)),
          h('td', { 'data-label': 'Category' }, m.category.name),
          h('td', { 'data-label': 'Points' }, m.point_count),
          h('td', { 'data-label': 'Status' }, m.is_active ? 'Active' : 'Inactive'),
          h('td', { 'data-label': '' }, h('div', { class: 'actions' },
            h('button', { class: 'btn btn-ghost btn-sm', type: 'button', onclick: () => edit(m.id) }, 'Edit'),
            h('button', { class: 'btn btn-ghost btn-sm', type: 'button', onclick: (e) => remove(m, e.currentTarget) }, 'Delete'))))))));
    } catch (err) { errorState(matBox, err, loadMaterials); }
  }

  let refsLoaded = false;
  async function loadRefs() {
    if (refsLoaded) return;
    const [cats, points] = await Promise.all([api('GET', '/categories'), api('GET', '/collection-points')]);
    cats.data.forEach((c) => form.category_id.append(h('option', { value: c.id }, c.name)));
    const box = document.getElementById('me-points');
    points.data.forEach((p) => box.append(h('label', {}, h('input', { type: 'checkbox', name: 'point_ids[]', value: p.id }), p.name)));
    refsLoaded = true;
  }

  async function edit(id) {
    clearErrors(form);
    form.reset();
    form.id.value = id || '';
    document.getElementById('me-title').textContent = id ? 'Edit material' : 'New material';
    try {
      await loadRefs();
      form.querySelectorAll('[name="point_ids[]"]').forEach((c) => { c.checked = false; });
      if (id) {
        const { data: m } = await api('GET', `/material-types/${id}`);
        form.name.value = m.name; form.category_id.value = m.category.id; form.unit.value = m.unit;
        form.min_pickup_qty.value = m.min_pickup_qty; form.description.value = m.description || '';
        form.handling_notes.value = m.handling_notes || ''; form.is_active.checked = m.is_active;
        const ids = new Set(m.accepted_at.map((p) => String(p.id)));
        form.querySelectorAll('[name="point_ids[]"]').forEach((c) => { c.checked = ids.has(c.value); });
      }
      openDialog(dlg);
    } catch (err) { toast(err.message, true); }
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = form.querySelector('[type=submit]');
    const { id, ...body } = formData(form);
    busy(btn, true);
    try {
      await api(id ? 'PUT' : 'POST', id ? `/material-types/${id}` : '/material-types', body);
      closeDialog(dlg);
      toast(id ? 'Material updated.' : 'Material created.');
      loadMaterials();
    } catch (err) { showErrors(form, err); } finally { busy(btn, false); }
  });

  async function remove(m, btn) {
    if (!confirm(`Delete “${m.name}”? Materials with pickup history are deactivated instead.`)) return;
    busy(btn, true);
    try {
      const res = await api('DELETE', `/material-types/${m.id}`);
      toast(res.message || 'Material deleted.');
      loadMaterials();
    } catch (err) { toast(err.message, true); busy(btn, false); }
  }

  async function loadUsers() {
    loading(userBox, 'line', 4);
    try {
      const qs = roleFilter.value ? `?role=${encodeURIComponent(roleFilter.value)}` : '';
      const { data } = await api('GET', '/users' + qs);
      done(userBox); clear(userBox);
      if (!data.length) { emptyState(userBox, 'No users match.'); return; }
      userBox.append(h('table', { class: 'responsive' },
        h('thead', {}, h('tr', {}, h('th', {}, 'User'), h('th', {}, 'Role'), h('th', {}, 'Activity'), h('th', {}, 'Active'))),
        h('tbody', {}, data.map((u) => {
          const self = Number(u.id) === App.state.userId;
          const sel = h('select', { 'aria-label': `Role for ${u.full_name}`, disabled: self }, ['contributor', 'officer', 'admin'].map((r) => h('option', { value: r, selected: r === u.role }, r)));
          const chk = h('input', { type: 'checkbox', 'aria-label': `${u.full_name} active`, checked: Number(u.is_active) === 1, disabled: self });
          const save = async () => {
            try {
              await api('PATCH', `/users/${u.id}`, { role: sel.value, is_active: chk.checked ? '1' : '0' });
              toast(`${u.full_name} updated.`);
            } catch (err) { toast(err.message, true); loadUsers(); }
          };
          sel.addEventListener('change', save); chk.addEventListener('change', save);
          return h('tr', {},
            h('td', { 'data-label': 'User' }, u.full_name, h('div', { class: 'muted' }, u.email)),
            h('td', { 'data-label': 'Role' }, sel),
            h('td', { 'data-label': 'Activity' }, `${u.request_count} requests · ${u.confirmations_recorded} confirmations`),
            h('td', { 'data-label': 'Active' }, chk));
        }))));
    } catch (err) { errorState(userBox, err, loadUsers); }
  }

  document.getElementById('new-material').addEventListener('click', () => edit(null));
  roleFilter.addEventListener('change', loadUsers);
  loadMaterials();
  loadUsers();
})();
