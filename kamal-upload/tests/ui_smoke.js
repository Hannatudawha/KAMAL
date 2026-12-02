// Headless UI smoke test + screenshots. Usage: node tests/ui_smoke.js [baseUrl] [shotDir]
const { chromium } = require('playwright');
const base = process.argv[2] || 'http://127.0.0.1:8000';
const shots = process.argv[3] || 'docs/screenshots';
(async () => {
  const browser = await chromium.launch();
  const errors = [];
  async function session(email, pages) {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 860 } });
    const page = await ctx.newPage();
    page.on('console', (m) => { if (m.type() === 'error') errors.push(`${email} ${page.url()}: ${m.text()}`); });
    page.on('pageerror', (e) => errors.push(`${email} ${page.url()}: ${e.message}`));
    if (email) {
      await page.goto(base + '/login.php');
      await page.fill('#email', email); await page.fill('#password', 'Passw0rd!');
      await Promise.all([page.waitForNavigation(), page.click('#login-form [type=submit]')]);
    }
    for (const [path, name, fn] of pages) {
      await page.goto(base + path);
      await page.waitForLoadState('networkidle');
      if (fn) await fn(page);
      await page.waitForTimeout(400);
      await page.screenshot({ path: `${shots}/${name}.png`, fullPage: true });
    }
    await ctx.close();
  }
  await session(null, [['/index.php', '01-directory-guest'], ['/index.php?q=zzzz', '02-directory-empty'], ['/login.php', '03-login']]);
  await session('chidi@ecocollect.test', [['/requests.php', '10-contributor-requests'], ['/summary.php', '11-contributor-summary'], ['/soap-demo.php', '12-soap-demo', async (p) => { await p.click('#soap-form [type=submit]'); await p.waitForTimeout(800); }], ['/officer.php', '13-contributor-forbidden']]);
  await session('officer1@ecocollect.test', [['/officer.php', '20-officer-desk'], ['/summary.php', '21-officer-summary']]);
  await session('admin@ecocollect.test', [['/admin.php', '30-admin']]);
  await browser.close();
  console.log(errors.length ? 'ERRORS:\n' + errors.join('\n') : 'No console errors');
})();
