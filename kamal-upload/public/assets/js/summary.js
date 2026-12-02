/* AJAX interaction 4: contribution summary (confirmed collections only) rendered as KPI tiles and bar charts. */
'use strict';
(() => {
  const { api, h, clear, loading, done, emptyState, errorState, fmtQty, fmtDate } = App;
  const box = document.getElementById('summary');
  const seg = document.querySelectorAll('.segmented [data-scope]');
  let scope = App.state.role === 'contributor' ? 'mine' : 'all';

  function bars(rows, labelKey) {
    const max = Math.max(...rows.map((r) => Number(r.qty)), 1);
    return h('div', { class: 'bars' }, rows.map((r) => {
      const fill = h('div', { class: 'bar-fill' });
      requestAnimationFrame(() => { fill.style.width = `${(Number(r.qty) / max) * 100}%`; });
      return h('div', { class: 'bar-row' },
        h('span', {}, r[labelKey]),
        h('div', { class: 'bar-track', role: 'img', 'aria-label': `${r[labelKey]}: ${fmtQty(r.qty, r.unit)}` }, fill),
        h('span', { class: 'val' }, fmtQty(r.qty, r.unit)));
    }));
  }

  async function load() {
    loading(box, 'card', 2);
    try {
      const { data: s } = await api('GET', `/summary?scope=${scope}`);
      done(box);
      clear(box);
      if (!s.totals.collections) {
        emptyState(box, scope === 'mine' ? 'No confirmed collections yet. Totals appear once an officer confirms your first pickup.' : 'No confirmed collections yet.');
        return;
      }
      box.append(
        h('div', { class: 'kpis' },
          h('div', { class: 'kpi' }, h('div', { class: 'v' }, fmtQty(s.totals.total_kg, 'kg')), h('div', { class: 'l' }, 'confirmed by weight')),
          h('div', { class: 'kpi' }, h('div', { class: 'v' }, s.totals.total_items), h('div', { class: 'l' }, 'items (e-waste) confirmed')),
          h('div', { class: 'kpi' }, h('div', { class: 'v' }, s.totals.collections), h('div', { class: 'l' }, 'confirmed collections')),
          scope === 'all' ? h('div', { class: 'kpi' }, h('div', { class: 'v' }, s.totals.contributors), h('div', { class: 'l' }, 'contributing households')) : null),
        h('div', { class: 'two-col' },
          h('section', { class: 'card' }, h('h2', {}, 'By category'), bars(s.by_category, 'category_name')),
          h('section', { class: 'card' }, h('h2', {}, 'By material'), bars(s.by_material, 'material_name'))),
        h('div', { class: 'two-col' },
          h('section', { class: 'card' }, h('h2', {}, 'Recent confirmations'),
            h('div', { class: 'table-wrap' }, h('table', { class: 'responsive' },
              h('thead', {}, h('tr', {}, h('th', {}, 'Ref'), h('th', {}, 'Material'), scope === 'all' ? h('th', {}, 'Contributor') : null, h('th', { class: 'num' }, 'Qty'), h('th', {}, 'Date'))),
              h('tbody', {}, s.recent.map((r) => h('tr', {},
                h('td', { 'data-label': 'Ref' }, r.reference), h('td', { 'data-label': 'Material' }, r.material_name),
                scope === 'all' ? h('td', { 'data-label': 'Contributor' }, r.contributor_name) : null,
                h('td', { 'data-label': 'Qty', class: 'num' }, fmtQty(r.collected_qty, r.unit)),
                h('td', { 'data-label': 'Date' }, fmtDate(r.confirmed_at)))))))),
          s.top_contributors ? h('section', { class: 'card' }, h('h2', {}, 'Top contributors (kg)'),
            bars(s.top_contributors.map((t) => ({ name: t.contributor_name, qty: t.kg, unit: 'kg' })), 'name')) : null),
      );
    } catch (err) {
      errorState(box, err, load);
    }
  }

  seg.forEach((b) => b.addEventListener('click', () => {
    scope = b.dataset.scope;
    seg.forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
    load();
  }));
  load();
})();
