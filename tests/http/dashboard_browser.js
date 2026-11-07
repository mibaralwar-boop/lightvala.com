// Headless Chromium against the Apache deployment: dashboard loads, Admin logs in, no console errors, no external requests.
// node tests/http/dashboard_browser.js https://lh.test lightvala 9876501234 OwnerPass123 [screenshot.png]
const { chromium } = require('playwright');
(async () => {
  const [base, firm, phone, pass, shot] = process.argv.slice(2);
  // LH_BROWSER_PROXY=1 routes Chromium through the session's HTTPS proxy (needed for real hosts from a sandbox).
  const proxy = process.env.LH_BROWSER_PROXY && process.env.HTTPS_PROXY ? { server: process.env.HTTPS_PROXY } : undefined;
  const browser = await chromium.launch({ args: proxy ? [] : ['--ignore-certificate-errors'], proxy });
  const page = await (await browser.newContext({ ignoreHTTPSErrors: !proxy, viewport: { width: 390, height: 844 } })).newPage();
  const errors = [], external = [], apiStatus = [];
  page.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
  page.on('pageerror', e => errors.push(String(e)));
  page.on('request', r => { const u = new URL(r.url()); if (u.origin !== new URL(base).origin && !u.protocol.startsWith('data')) external.push(r.url()); });
  page.on('response', r => { if (r.url().includes('/api/')) apiStatus.push(r.status() + ' ' + new URL(r.url()).pathname); });
  const out = { checks: [] }; const check = (n, ok, d = '') => { out.checks.push({ check: n, status: ok ? 'PASS' : 'FAIL', detail: d }); console.log((ok ? '  PASS  ' : '  FAIL  ') + n + (d ? '  (' + d + ')' : '')); };
  await page.goto(base + '/', { waitUntil: 'networkidle' });
  const inputs = await page.locator('input').count();
  check('login form rendered', inputs >= 3, inputs + ' inputs');
  await page.locator('input[autocomplete="organization"]').fill(firm);
  await page.locator('input[autocomplete="username"]').fill(phone);
  await page.locator('input[type="password"]').fill(pass);
  await page.locator('button.btn').first().click();
  await page.waitForTimeout(2500);
  const token = await page.evaluate(() => sessionStorage.getItem('lh_token'));
  check('admin login from the browser (token in sessionStorage only)', !!token);
  check('token not in localStorage', await page.evaluate(() => !Object.values(localStorage).some(v => String(v).length > 30 && !String(v).startsWith('{'))));
  const body = await page.locator('body').innerText();
  check('dashboard content after login', body.length > 200 && !/Login required|लॉगिन करें।$/.test(body), body.slice(0, 80).replace(/\n/g, ' | '));
  check('authenticated API calls succeeded (no 401)', apiStatus.length > 1 && !apiStatus.some(s => s.startsWith('401')), apiStatus.slice(0, 6).join(', '));
  check('no console / page errors', errors.length === 0, errors.slice(0, 3).join(' || '));
  check('no requests to any external origin (CSP self, no CDN)', external.length === 0, external.slice(0, 3).join(', '));
  if (shot) await page.screenshot({ path: shot, fullPage: false });
  await browser.close();
  console.log(JSON.stringify({ pass: out.checks.filter(c => c.status === 'PASS').length, fail: out.checks.filter(c => c.status === 'FAIL').length }));
  process.exit(out.checks.some(c => c.status === 'FAIL') ? 1 : 0);
})();
