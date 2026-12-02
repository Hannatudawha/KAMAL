/* AJAX interaction 5: SOAP/XML – build an envelope, POST it, show raw XML and parse the response with DOMParser. */
'use strict';
(() => {
  const { api, h, clear, busy, showErrors, clearErrors, fmtQty, fmtDate, badge } = App;
  const form = document.getElementById('soap-form');
  const out = document.getElementById('soap-result');
  const reqPre = document.getElementById('soap-req');
  const resPre = document.getElementById('soap-res');
  const statusEl = document.getElementById('soap-status');
  const NS = 'urn:ecocollect:pickup';
  const SOAP_NS = 'http://schemas.xmlsoap.org/soap/envelope/';

  const envelope = (id) => `<?xml version="1.0" encoding="UTF-8"?>
<soapenv:Envelope xmlns:soapenv="${SOAP_NS}" xmlns:pk="${NS}">
  <soapenv:Header/>
  <soapenv:Body>
    <pk:GetPickupStatus>
      <pk:requestId>${Number(id)}</pk:requestId>
    </pk:GetPickupStatus>
  </soapenv:Body>
</soapenv:Envelope>`;

  const pretty = (xml) => xml.replace(/>\s*</g, '>\n<').replace(/(<ns1:GetPickupStatusResponse>|<SOAP-ENV:Body>|<SOAP-ENV:Fault>)/g, '$1');

  // populate "pick one of yours"
  api('GET', '/pickup-requests' + (App.state.role === 'contributor' ? '?mine=1' : '')).then(({ data }) => {
    const sel = document.getElementById('soap-pick');
    data.forEach((r) => sel.append(h('option', { value: r.id }, `${r.reference} – ${r.material.name} (${r.status})`)));
    sel.addEventListener('change', () => { if (sel.value) form.requestId.value = sel.value; });
  }).catch(() => {});

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearErrors(form);
    const id = form.requestId.value.trim();
    if (!/^\d+$/.test(id) || Number(id) < 1) {
      showErrors(form, { message: 'Enter a valid request ID.', fields: { requestId: 'Request ID must be a positive whole number.' } });
      return;
    }
    const btn = form.querySelector('[type=submit]');
    const xmlReq = envelope(id);
    reqPre.textContent = xmlReq;
    resPre.textContent = 'Waiting for response…';
    statusEl.textContent = '';
    clear(out).append(h('div', { class: 'skeleton line', 'aria-hidden': 'true' }));
    busy(btn, true);
    try {
      const res = await fetch('soap/server.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'text/xml; charset=utf-8', SOAPAction: '"urn:ecocollect:pickup#GetPickupStatus"' },
        body: xmlReq,
      });
      const text = await res.text();
      statusEl.textContent = `HTTP ${res.status}`;
      resPre.textContent = pretty(text);
      render(new DOMParser().parseFromString(text, 'application/xml'));
    } catch (err) {
      clear(out).append(h('div', { class: 'state error', role: 'alert' }, 'Network error: ' + err.message));
      resPre.textContent = '–';
    } finally {
      busy(btn, false);
    }
  });

  function render(doc) {
    clear(out);
    if (doc.getElementsByTagName('parsererror').length) {
      out.append(h('div', { class: 'state error', role: 'alert' }, 'The response was not well-formed XML.'));
      return;
    }
    const fault = doc.getElementsByTagNameNS(SOAP_NS, 'Fault')[0];
    if (fault) {
      const code = fault.getElementsByTagName('faultcode')[0]?.textContent;
      const msg = fault.getElementsByTagName('faultstring')[0]?.textContent;
      out.append(h('div', { class: 'state error', role: 'alert' }, h('strong', {}, `SOAP Fault ${code}: `), msg));
      return;
    }
    const resp = doc.getElementsByTagNameNS(NS, 'GetPickupStatusResponse')[0];
    const get = (n) => {
      const el = resp?.getElementsByTagNameNS(NS, n)[0];
      return el && el.getAttribute('xsi:nil') !== 'true' && el.textContent !== '' ? el.textContent : null;
    };
    if (!resp) { out.append(h('div', { class: 'state error' }, 'Unexpected XML response.')); return; }
    const unit = get('unit');
    out.append(h('h2', {}, `Parsed result: ${get('reference')} `, badge(get('status'))),
      h('dl', { class: 'kv' },
        h('dt', {}, 'Material'), h('dd', {}, `${get('material')} (${get('category')})`),
        h('dt', {}, 'Estimated'), h('dd', {}, fmtQty(get('estimatedQty'), unit)),
        h('dt', {}, 'Collected'), h('dd', {}, get('collectedQty') ? fmtQty(get('collectedQty'), unit) : 'Not yet confirmed'),
        h('dt', {}, 'Scheduled'), h('dd', {}, get('scheduledDate') ? fmtDate(get('scheduledDate')) : '–'),
        h('dt', {}, 'Depot'), h('dd', {}, get('collectionPoint') || '–'),
        h('dt', {}, 'Last updated'), h('dd', {}, new Date(get('lastUpdated')).toLocaleString())));
  }
})();
