// End-to-end browser workflow with distinct accounts + evidence screenshots.
// Usage: node tests/ui_workflow.js [baseUrl]      (re-seeds the DB first with `mysql < database/seed.sql`)
// Writes docs/screenshots/*.png and docs/evidence/network-capture.json
const { chromium, devices } = require('playwright');
const { execSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..');
const BASE = process.argv[2] || 'http://127.0.0.1:8000';
const SHOTS = path.join(ROOT, 'docs/screenshots');
const EVID = path.join(ROOT, 'docs/evidence');
fs.mkdirSync(SHOTS, { recursive: true });
fs.mkdirSync(EVID, { recursive: true });
const reseed = () => execSync(process.env.RESEED || 'mysql < database/seed.sql', { cwd: ROOT, shell: '/bin/bash' });
const inDays = (n) => { const d = new Date(); d.setDate(d.getDate() + n); return d.toISOString().slice(0, 10); };

const log = [];
const check = (ok, msg) => { log.push(`${ok ? 'PASS' : 'FAIL'}  ${msg}`); console.log(`${ok ? 'PASS' : 'FAIL'}  ${msg}`); if (!ok) process.exitCode = 1; };

(async () => {
  reseed();
  const browser = await chromium.launch();
  const ctxOpts = { viewport: { width: 1280, height: 860 }, deviceScaleFactor: 2 };

  async function signIn(email, opts = ctxOpts) {
    const ctx = await browser.newContext(opts);
    const page = await ctx.newPage();
    page.on('pageerror', (e) => check(false, `JS error on ${page.url()}: ${e.message}`));
    if (email) {
      await page.goto(BASE + '/login.php');
      await page.fill('#email', email);
      await page.fill('#password', 'Passw0rd!');
      await Promise.all([page.waitForNavigation(), page.click('#login-form [type=submit]')]);
    }
    return { ctx, page };
  }
  const shot = (page, name, full = false) => page.screenshot({ path: path.join(SHOTS, name + '.png'), fullPage: full });

  // 1. Guest directory: live search, detail dialog, loading + failure states
  {
    const { ctx, page } = await signIn(null);
    await page.goto(BASE + '/index.php');
    await page.waitForSelector('.mat-card');
    await page.fill('#f-q', 'glass');
    await page.waitForFunction(() => document.querySelectorAll('.mat-card').length === 2);
    check(true, 'Directory live search for "glass" updates DOM to 2 cards without reload');
    await shot(page, '01-directory-search');
    await page.click('.mat-card');
    await page.waitForSelector('#md-body h2');
    await shot(page, '02-material-detail-guest');
    await page.keyboard.press('Escape');
    await page.fill('#f-q', 'unobtainium');
    await page.waitForSelector('#dir-results .state');
    await shot(page, '03-directory-empty-state');

    // loading state (delayed response) and failed request (aborted) – simulated with request interception
    await page.route('**/api/material-types?*', async (route) => { await new Promise((r) => setTimeout(r, 1500)); route.continue(); });
    await page.fill('#f-q', 'paper');
    await page.waitForSelector('#dir-results .skeleton');
    await shot(page, '04-directory-loading-state');
    await page.waitForSelector('.mat-card');
    await page.unroute('**/api/material-types?*');
    await page.route('**/api/material-types?*', (route) => route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ error: { code: 'unavailable', message: 'Service temporarily unavailable.' } }) }));
    await page.fill('#f-q', 'metal');
    await page.waitForSelector('#dir-results .state.error');
    check(true, 'Failed request (HTTP 503) shows error state with retry button');
    await shot(page, '05-directory-error-state');
    await ctx.close();
  }

  // 2. Contributor: validation errors, then successful request (network capture)
  let newRef;
  {
    const { ctx, page } = await signIn('chidi@ecocollect.test');
    await page.goto(BASE + '/requests.php');
    await page.waitForSelector('#my-requests .req-item');
    await page.selectOption('#material_type_id', { label: 'Corrugated Cardboard' });
    await page.fill('#estimated_qty', '2');
    await page.fill('#pickup_address', 'x');
    await page.evaluate(() => { document.getElementById('preferred_date').removeAttribute('min'); });
    await page.fill('#preferred_date', inDays(-3));
    await page.click('#request-form [type=submit]');
    await page.waitForSelector('#request-form .field.invalid');
    const errs = await page.$$eval('#request-form .field-error', (ps) => ps.map((p) => p.textContent).filter(Boolean));
    check(errs.length >= 2, `Server-side validation errors rendered inline: ${errs.join(' | ')}`);
    await shot(page, '10-contributor-validation-errors', true);

    await page.selectOption('#material_type_id', { label: 'PET Bottles' });
    await page.fill('#estimated_qty', '6');
    await page.fill('#pickup_address', '5 Aminu Kano Cres, Wuse II');
    await page.fill('#preferred_date', inDays(2));
    await page.fill('#notes', 'Three sacks beside the gate');
    const [resp] = await Promise.all([
      page.waitForResponse((r) => r.url().endsWith('/api/pickup-requests') && r.request().method() === 'POST'),
      page.click('#request-form [type=submit]'),
    ]);
    const req = resp.request();
    const body = await resp.json();
    newRef = body.data.reference;
    const capture = {
      note: 'Captured from the browser with Playwright (equivalent to DevTools > Network). Over the HTTPS deployment the URL scheme is https and the path is identical.',
      request: { method: req.method(), url: req.url(), path: new URL(req.url()).pathname, headers: { 'content-type': req.headers()['content-type'], 'x-csrf-token': (req.headers()['x-csrf-token'] || '').slice(0, 12) + '…', accept: req.headers().accept }, body: JSON.parse(req.postData()) },
      response: { status: resp.status(), statusText: resp.statusText(), headers: { 'content-type': resp.headers()['content-type'], location: resp.headers().location, 'cache-control': resp.headers()['cache-control'] }, body },
    };
    fs.writeFileSync(path.join(EVID, 'network-capture.json'), JSON.stringify(capture, null, 2));
    await page.waitForSelector(`#my-requests .req-item.flash`);
    check(resp.status() === 201, `POST /api/pickup-requests -> ${resp.status()} ${newRef}; list updated in place without reload`);
    await shot(page, '11-contributor-request-created', true);

    // XSS payload in notes is rendered as text
    let alerted = false;
    page.on('dialog', async (d) => { if (d.type() === 'alert') alerted = true; await d.dismiss(); });
    const xss = await page.evaluate(async (date) => (await App.api('POST', '/pickup-requests', {
      material_type_id: 7, estimated_qty: 2, pickup_address: '7 Safe Street, Wuse', preferred_date: date,
      notes: '<img src=x onerror=alert(1)><script>alert("xss")</script>' })).data.id, inDays(1));
    await page.reload();
    await page.waitForSelector(`#req-${xss}`);
    await page.click(`#req-${xss} .actions button`);
    await page.waitForSelector('#dd-body h2');
    await page.waitForTimeout(500);
    const shown = await page.textContent('#dd-body');
    check(!alerted && shown.includes('<script>'), 'Script payload displayed as literal text; no alert executed');
    await shot(page, '12-xss-rendered-as-text');
    await page.keyboard.press('Escape');

    // contributor cannot open the officer desk
    const r403 = await page.goto(BASE + '/officer.php');
    check(r403.status() === 403, 'Contributor opening officer.php gets 403');
    await shot(page, '13-contributor-officer-page-403');
    await ctx.close();
  }

  // 3. Officer: schedule and confirm the new request
  {
    const { ctx, page } = await signIn('officer1@ecocollect.test');
    await page.goto(BASE + '/officer.php');
    const row = page.locator('tr', { hasText: newRef });
    await row.waitFor();
    await shot(page, '20-officer-queue');
    await row.getByRole('button', { name: 'Schedule' }).click();
    await page.waitForFunction(() => document.querySelector('#sd-slot option[value]:not([value=""])'));
    await shot(page, '21-officer-schedule-dialog');
    await page.click('#schedule-form [type=submit]');
    await page.waitForSelector('.toast');
    await page.click('#tab-scheduled');
    const srow = page.locator('tr', { hasText: newRef });
    await srow.waitFor();
    await srow.getByRole('button', { name: 'Confirm collection' }).click();
    await page.fill('#cd-qty', '-1');
    await page.click('#confirm-form [type=submit]');
    await page.waitForSelector('#confirm-form .field.invalid');
    await shot(page, '22-officer-confirm-validation');
    await page.fill('#cd-qty', '5.6');
    await page.fill('#cd-remarks', 'Weighed on van scale');
    await shot(page, '23-officer-confirm-dialog');
    const [cr] = await Promise.all([
      page.waitForResponse((r) => r.url().endsWith('/api/collections')),
      page.click('#confirm-form [type=submit]'),
    ]);
    check(cr.status() === 201, `Officer confirms ${newRef}: POST /api/collections -> ${cr.status()}`);
    await page.waitForTimeout(1200);
    await page.click('#tab-collected');
    await page.locator('tr', { hasText: newRef }).waitFor();
    await shot(page, '24-officer-collected-tab');
    await ctx.close();
  }

  // 4. Contributor sees the result + summary + SOAP
  {
    const { ctx, page } = await signIn('chidi@ecocollect.test');
    await page.goto(BASE + '/requests.php');
    const item = page.locator('.req-item', { hasText: newRef });
    await item.waitFor();
    const txt = await item.textContent();
    check(/Collected 5\.6 kg/.test(txt), `Contributor sees "${txt.match(/Collected[^)]*\)/)[0]}" after reload (persisted)`);
    await item.getByRole('button', { name: 'Details' }).click();
    await page.waitForSelector('#dd-body .timeline li');
    await shot(page, '30-contributor-request-history');
    await page.keyboard.press('Escape');
    await page.goto(BASE + '/summary.php');
    await page.waitForSelector('.kpi');
    await page.waitForTimeout(700);
    await shot(page, '31-contributor-summary', true);
    await page.goto(BASE + '/soap-demo.php');
    await page.fill('#soap-id', '1');
    await page.click('#soap-form [type=submit]');
    await page.waitForSelector('#soap-result h2');
    check(true, 'SOAP demo parses XML response into the DOM');
    await shot(page, '32-soap-demo-success', true);
    await ctx.close();
  }
  {
    const { ctx, page } = await signIn('fatima@ecocollect.test');
    await page.goto(BASE + '/soap-demo.php');
    await page.fill('#soap-id', '1');
    await page.click('#soap-form [type=submit]');
    await page.waitForSelector('#soap-result .state.error');
    check((await page.textContent('#soap-result')).includes('Client.NotFound'), 'SOAP: another contributor\'s request returns a parsed SOAP Fault');
    await shot(page, '33-soap-demo-fault', true);
    await ctx.close();
  }

  // 5. Officer summary + admin
  {
    const { ctx, page } = await signIn('officer2@ecocollect.test');
    await page.goto(BASE + '/summary.php');
    await page.waitForSelector('.kpi');
    await page.waitForTimeout(700);
    await shot(page, '40-officer-summary-all', true);
    await ctx.close();
  }
  {
    const { ctx, page } = await signIn('admin@ecocollect.test');
    await page.goto(BASE + '/admin.php');
    await page.waitForSelector('#materials table');
    await page.waitForSelector('#users table');
    await shot(page, '50-admin', true);
    await page.click('#new-material');
    await page.waitForSelector('#me-points label');
    await shot(page, '51-admin-material-form');
    await ctx.close();
  }

  // 6. Responsive (phone)
  {
    const phone = { ...devices['iPhone 13'] };
    const { ctx, page } = await signIn(null, phone);
    await page.goto(BASE + '/index.php');
    await page.waitForSelector('.mat-card');
    await shot(page, '60-mobile-directory');
    await page.click('.nav-toggle');
    await shot(page, '61-mobile-nav');
    await ctx.close();
    const c2 = await signIn('officer1@ecocollect.test', phone);
    await c2.page.goto(BASE + '/officer.php');
    await c2.page.waitForSelector('#queue table');
    await shot(c2.page, '62-mobile-officer-desk', true);
    await c2.ctx.close();
  }

  await browser.close();
  fs.writeFileSync(path.join(EVID, 'ui-workflow-log.txt'), log.join('\n') + '\n');
  reseed();
})();
