/* AJAX interaction 1: live, debounced material directory search with loading / empty / error states. */
'use strict';
(() => {
  const { api, h, clear, loading, done, emptyState, errorState, debounce, openDialog, fmtQty } = App;
  const form = document.getElementById('dir-filters');
  const results = document.getElementById('dir-results');
  const meta = document.getElementById('dir-meta');
  const chips = document.getElementById('category-chips');
  const pager = document.getElementById('dir-pager');
  let page = 1;
  let controller = null;   // abort stale searches

  function params() {
    const p = new URLSearchParams();
    const q = form.q.value.trim();
    if (q) p.set('q', q);
    if (form.category.value) p.set('category', form.category.value);
    if (form.point.value) p.set('point', form.point.value);
    if (form.include_inactive?.checked) p.set('include_inactive', '1');
    p.set('page', page);
    p.set('per_page', 12);
    return p;
  }

  async function search() {
    loading(results, 'card', 6);
    meta.textContent = 'Searching…';
    const qs = params();
    history.replaceState(null, '', '?' + qs.toString());
    try {
      const res = await api('GET', '/material-types?' + qs);
      render(res);
    } catch (err) {
      meta.textContent = '';
      pager.hidden = true;
      errorState(results, err, search);
    }
  }

  function render({ data, meta: m }) {
    done(results);
    clear(results);
    const q = form.q.value.trim();
    meta.textContent = `${m.total} material${m.total === 1 ? '' : 's'} found` + (q ? ` for “${q}”` : '');
    if (!data.length) {
      emptyState(results, 'No materials match these filters.', 'Clear filters', () => { form.reset(); syncChips(); page = 1; search(); });
      pager.hidden = true;
      return;
    }
    for (const m2 of data) {
      results.append(h('button', { type: 'button', class: 'mat-card' + (m2.is_active ? '' : ' inactive'), onclick: () => showDetail(m2.id) },
        h('span', { class: `cat-tag cat-${m2.category.slug}` }, m2.category.name),
        h('h3', {}, m2.name, m2.is_active ? '' : ' (inactive)'),
        h('p', {}, m2.description || ''),
        h('div', { class: 'meta' },
          h('span', {}, `Measured in ${m2.unit}`),
          h('span', {}, `${m2.point_count} collection point${m2.point_count === 1 ? '' : 's'}`))));
    }
    const pages = Math.max(1, Math.ceil(m.total / m.per_page));
    pager.hidden = pages <= 1;
    document.getElementById('dir-page').textContent = `Page ${m.page} of ${pages}`;
    document.getElementById('dir-prev').disabled = m.page <= 1;
    document.getElementById('dir-next').disabled = m.page >= pages;
  }

  async function showDetail(id) {
    const dlg = document.getElementById('material-dialog');
    const body = document.getElementById('md-body');
    loading(body, 'line', 3);
    openDialog(dlg);
    try {
      const { data: m } = await api('GET', `/material-types/${id}`);
      done(body);
      clear(body).append(
        h('span', { class: `cat-tag cat-${m.category.slug}` }, m.category.name),
        h('h2', { id: 'md-title' }, m.name),
        h('p', {}, m.description || ''),
        h('dl', { class: 'kv' },
          h('dt', {}, 'Unit'), h('dd', {}, m.unit),
          'min_pickup_qty' in m ? [h('dt', {}, 'Minimum pickup'), h('dd', {}, fmtQty(m.min_pickup_qty, m.unit))] : null,
          'handling_notes' in m ? [h('dt', {}, 'Preparation'), h('dd', {}, m.handling_notes || '–')] : null,
          m.stats ? [h('dt', {}, 'Requests'), h('dd', {}, `${m.stats.total_requests} total · ${m.stats.pending} pending · ${m.stats.scheduled} scheduled · ${m.stats.collected} collected`),
                     h('dt', {}, 'Confirmed'), h('dd', {}, fmtQty(m.stats.confirmed_qty, m.unit))] : null),
        h('h3', {}, 'Accepted at'),
        m.accepted_at.length
          ? h('ul', { class: 'points-list' }, m.accepted_at.map((p) => h('li', {}, h('strong', {}, p.name), ` – ${p.address}, ${p.city}`, p.opening_hours ? h('div', { class: 'muted' }, p.opening_hours) : null)))
          : h('p', { class: 'muted' }, 'No collection point currently accepts this material.'),
        App.state.role === 'guest' ? h('p', { class: 'muted' }, 'Sign in to see preparation notes and minimum pickup quantities.') : null,
        App.state.role === 'contributor' ? h('p', {}, h('a', { class: 'btn btn-primary', href: `requests.php?material=${m.id}` }, 'Request a pickup')) : null,
      );
    } catch (err) {
      errorState(body, err, () => showDetail(id));
    }
  }

  function syncChips() {
    chips.querySelectorAll('.chip').forEach((c) => c.setAttribute('aria-pressed', String(c.dataset.id === form.category.value)));
  }

  async function loadFilters() {
    try {
      const [cats, points] = await Promise.all([api('GET', '/categories'), api('GET', '/collection-points')]);
      chips.append(h('button', { type: 'button', class: 'chip', dataset: { id: '' }, 'aria-pressed': 'true', onclick: () => pick('') }, 'All'));
      for (const c of cats.data) {
        form.category.append(h('option', { value: c.id }, `${c.name} (${c.material_count})`));
        chips.append(h('button', { type: 'button', class: 'chip', dataset: { id: String(c.id) }, 'aria-pressed': 'false', onclick: () => pick(String(c.id)) }, c.name));
      }
      for (const p of points.data) form.point.append(h('option', { value: p.id }, p.name));
    } catch (err) {
      App.toast('Could not load filters: ' + err.message, true);
    }
    // restore filters from the URL (shareable searches)
    const url = new URLSearchParams(location.search);
    if (url.get('q')) form.q.value = url.get('q');
    if (url.get('category')) form.category.value = url.get('category');
    if (url.get('point')) form.point.value = url.get('point');
    syncChips();
  }

  function pick(id) { form.category.value = id; syncChips(); page = 1; search(); }

  form.addEventListener('submit', (e) => { e.preventDefault(); page = 1; search(); });
  form.q.addEventListener('input', debounce(() => { page = 1; search(); }, 300));
  form.addEventListener('change', (e) => { if (e.target.name !== 'q') { syncChips(); page = 1; search(); } });
  document.getElementById('dir-prev').addEventListener('click', () => { page--; search(); });
  document.getElementById('dir-next').addEventListener('click', () => { page++; search(); });

  loadFilters().then(search);
})();
