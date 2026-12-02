/* EcoCollect shared front-end helpers (fetch wrapper, DOM utilities, form errors). */
'use strict';

const App = (() => {
  const meta = (n) => document.querySelector(`meta[name="${n}"]`)?.content ?? '';
  const state = {
    csrf: meta('csrf-token'),
    apiBase: meta('api-base') || '/api',
    role: meta('user-role'),
    userId: Number(meta('user-id')) || null,
  };

  class ApiError extends Error {
    constructor(status, body) {
      super(body?.error?.message || `Request failed (${status})`);
      this.status = status;
      this.code = body?.error?.code || 'error';
      this.fields = body?.error?.fields || {};
    }
  }

  /** JSON fetch wrapper: sends CSRF header on writes, parses JSON, throws ApiError on non-2xx. */
  async function api(method, path, body) {
    const opts = {
      method,
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    };
    if (method !== 'GET') {
      opts.headers['X-CSRF-Token'] = state.csrf;
    }
    if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    let res;
    try {
      res = await fetch(state.apiBase + path, opts);
    } catch (networkErr) {
      throw new ApiError(0, { error: { code: 'network', message: 'Network error – check your connection and try again.' } });
    }
    let data = null;
    const text = await res.text();
    if (text) {
      try { data = JSON.parse(text); } catch { data = null; }
    }
    if (!res.ok) {
      if (res.status === 401 && state.role !== 'guest') {
        toast('Your session has expired. Please sign in again.', true);
      }
      throw new ApiError(res.status, data);
    }
    if (data && data.csrf_token) state.csrf = data.csrf_token;
    return data;
  }

  /** Tiny element builder: h('div', {class:'x', onclick: fn}, 'text', child) – text is always set via textContent. */
  function h(tag, attrs = {}, ...children) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs || {})) {
      if (v === null || v === undefined || v === false) continue;
      if (k.startsWith('on') && typeof v === 'function') el.addEventListener(k.slice(2), v);
      else if (k === 'class') el.className = v;
      else if (k === 'dataset') Object.assign(el.dataset, v);
      else if (v === true) el.setAttribute(k, '');
      else el.setAttribute(k, v);
    }
    for (const c of children.flat()) {
      if (c === null || c === undefined || c === false) continue;
      el.append(c instanceof Node ? c : document.createTextNode(String(c)));
    }
    return el;
  }

  function clear(el) { while (el.firstChild) el.removeChild(el.firstChild); return el; }

  function loading(container, kind = 'card', n = 3) {
    container.setAttribute('aria-busy', 'true');
    clear(container);
    for (let i = 0; i < n; i++) container.append(h('div', { class: kind === 'line' ? 'skeleton line' : 'skeleton', 'aria-hidden': 'true' }));
  }

  function done(container) { container.setAttribute('aria-busy', 'false'); }

  function emptyState(container, message, actionLabel, action) {
    done(container);
    clear(container).append(h('div', { class: 'state' }, h('p', {}, message),
      actionLabel ? h('button', { class: 'btn btn-ghost', type: 'button', onclick: action }, actionLabel) : null));
  }

  function errorState(container, err, retry) {
    done(container);
    clear(container).append(h('div', { class: 'state error', role: 'alert' },
      h('p', {}, h('strong', {}, err.status ? `Error ${err.status}: ` : ''), err.message),
      retry ? h('button', { class: 'btn', type: 'button', onclick: retry }, 'Try again') : null));
  }

  function toast(message, isError = false) {
    const region = document.getElementById('toast-region');
    if (!region) return;
    const t = h('div', { class: 'toast' + (isError ? ' error' : '') }, message);
    region.append(t);
    setTimeout(() => t.remove(), 4500);
  }

  // ---------- forms
  function formData(form) {
    const out = {};
    for (const el of form.elements) {
      if (!el.name || el.disabled) continue;
      if (el.type === 'checkbox') {
        if (el.name.endsWith('[]')) {
          const key = el.name.slice(0, -2);
          out[key] = out[key] || [];
          if (el.checked) out[key].push(el.value);
        } else out[el.name] = el.checked ? 1 : 0;
      } else out[el.name] = el.value;
    }
    return out;
  }

  function clearErrors(form) {
    form.querySelectorAll('.field-error').forEach((p) => { p.textContent = ''; });
    form.querySelectorAll('.field.invalid').forEach((f) => f.classList.remove('invalid'));
    form.querySelectorAll('[aria-invalid]').forEach((i) => i.removeAttribute('aria-invalid'));
    const alert = form.querySelector('.form-alert');
    if (alert) { alert.hidden = true; alert.textContent = ''; alert.classList.remove('ok'); }
  }

  /** Show server-side validation errors next to each field (and a summary alert). */
  function showErrors(form, err) {
    clearErrors(form);
    const alert = form.querySelector('.form-alert');
    let firstInvalid = null;
    for (const [field, msg] of Object.entries(err.fields || {})) {
      const p = form.querySelector(`.field-error[data-for="${CSS.escape(field)}"]`);
      const input = form.querySelector(`[name="${CSS.escape(field)}"]`);
      if (p) {
        p.textContent = msg;
        p.id = p.id || `err-${field}-${Math.random().toString(36).slice(2, 7)}`;
        p.closest('.field')?.classList.add('invalid');
      }
      if (input) {
        input.setAttribute('aria-invalid', 'true');
        if (p) input.setAttribute('aria-describedby', p.id);
        firstInvalid = firstInvalid || input;
      }
    }
    if (alert) {
      alert.hidden = false;
      alert.textContent = err.message;
    }
    (firstInvalid || alert)?.focus?.();
  }

  function busy(button, on) {
    if (!button) return;
    button.disabled = on;
    button.classList.toggle('loading', on);
  }

  // ---------- formatting
  const fmtQty = (n, unit) => `${Number(n).toLocaleString(undefined, { maximumFractionDigits: 2 })} ${unit || ''}`.trim();
  const fmtDate = (d) => d ? new Date(d.length === 10 ? d + 'T00:00:00' : d.replace(' ', 'T')).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '–';
  const fmtDateTime = (d) => d ? new Date(d.replace(' ', 'T')).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '–';
  const badge = (status) => h('span', { class: `badge badge-${status}` }, status);
  const today = () => new Date().toISOString().slice(0, 10);
  const debounce = (fn, ms = 300) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };

  function openDialog(dlg) {
    if (typeof dlg.showModal === 'function') dlg.showModal(); else dlg.setAttribute('open', '');
  }
  function closeDialog(dlg) {
    if (typeof dlg.close === 'function') dlg.close(); else dlg.removeAttribute('open');
  }

  /** Shared request-detail renderer (used by contributor and officer pages). */
  async function showRequestDetail(id) {
    const dlg = document.getElementById('detail-dialog');
    const body = document.getElementById('dd-body');
    loading(body, 'line', 4);
    openDialog(dlg);
    try {
      const { data: r } = await api('GET', `/pickup-requests/${id}`);
      done(body);
      clear(body).append(
        h('h2', { id: 'dd-title' }, `${r.reference} `, badge(r.status)),
        h('dl', { class: 'kv' },
          h('dt', {}, 'Material'), h('dd', {}, `${r.material.name} (${r.material.category})`),
          h('dt', {}, 'Estimate'), h('dd', {}, fmtQty(r.estimated_qty, r.material.unit)),
          h('dt', {}, 'Confirmed'), h('dd', {}, r.collection ? `${fmtQty(r.collection.collected_qty, r.material.unit)} by ${r.collection.confirmed_by}` : 'Not yet collected'),
          h('dt', {}, 'Contributor'), h('dd', {}, r.contributor.name + (r.contributor.phone ? ` · ${r.contributor.phone}` : '')),
          h('dt', {}, 'Address'), h('dd', {}, r.pickup_address),
          h('dt', {}, 'Preferred'), h('dd', {}, fmtDate(r.preferred_date)),
          h('dt', {}, 'Slot'), h('dd', {}, r.slot ? `${fmtDate(r.slot.date)} ${r.slot.start}–${r.slot.end}, ${r.slot.point} (${r.slot.officer})` : '–'),
          r.notes ? [h('dt', {}, 'Notes'), h('dd', {}, r.notes)] : null,
          r.rejection_reason ? [h('dt', {}, 'Rejected'), h('dd', {}, r.rejection_reason)] : null,
        ),
        h('h3', {}, 'History'),
        h('ol', { class: 'timeline' }, r.history.map((ev) =>
          h('li', {}, h('strong', {}, ev.to_status), ` · ${fmtDateTime(ev.changed_at)} · ${ev.changed_by} (${ev.role})`, ev.note ? h('div', { class: 'muted' }, ev.note) : null))),
      );
    } catch (err) {
      errorState(body, err, () => showRequestDetail(id));
    }
  }

  // ---------- global UI wiring
  document.addEventListener('DOMContentLoaded', () => {
    const toggle = document.querySelector('.nav-toggle');
    const nav = document.getElementById('site-nav');
    toggle?.addEventListener('click', () => {
      const open = nav.classList.toggle('open');
      toggle.setAttribute('aria-expanded', String(open));
    });
    document.getElementById('logout-btn')?.addEventListener('click', async (e) => {
      busy(e.currentTarget, true);
      try { await api('POST', '/auth/logout'); } catch { /* ignore */ }
      window.location.href = 'index.php';
    });
    // clear a field's server error as soon as the user edits it
    document.addEventListener('input', (e) => {
      const field = e.target.closest?.('.field.invalid');
      if (!field) return;
      field.classList.remove('invalid');
      e.target.removeAttribute('aria-invalid');
      field.querySelectorAll('.field-error').forEach((p) => { p.textContent = ''; });
      const form = field.closest('form');
      if (form && !form.querySelector('.field.invalid')) {
        const alert = form.querySelector('.form-alert');
        if (alert) alert.hidden = true;
      }
    });
    document.querySelectorAll('dialog [data-close]').forEach((b) =>
      b.addEventListener('click', () => closeDialog(b.closest('dialog'))));
  });

  return { state, api, ApiError, h, clear, loading, done, emptyState, errorState, toast, formData, clearErrors,
    showErrors, busy, fmtQty, fmtDate, fmtDateTime, badge, today, debounce, openDialog, closeDialog, showRequestDetail };
})();
