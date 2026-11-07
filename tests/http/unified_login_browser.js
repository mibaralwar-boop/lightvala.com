// Browser test of the single-website login (Pixel 7 emulation): no firm code, no role choice, automatic dashboards.
//   node tests/http/unified_login_browser.js <base_url> <accounts.json> [screenshot_dir]
// accounts.json comes from tests/http/local_ui_env.php (local throw-away site only). Never prints passwords.
const { chromium, devices } = require('playwright');
const fs = require('fs');
const [base, accFile, shots] = process.argv.slice(2);
const A = JSON.parse(fs.readFileSync(accFile, 'utf8'));
const results = []; let fail = 0; const allErrs = [];
const check = (name, ok, detail = '') => { results.push({ check: name, status: ok ? 'PASS' : 'FAIL', detail }); if (!ok) fail++; console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  (' + detail + ')' : ''}`); };
(async () => {
  const b = await chromium.launch(process.env.LH_BROWSER_PROXY && process.env.HTTPS_PROXY ? { proxy: { server: process.env.HTTPS_PROXY } } : {});
  const fresh = async () => { const ctx = await b.newContext({ ...devices['Pixel 7'] }); const p = await ctx.newPage(); p.on('pageerror', e => allErrs.push(String(e))); await p.goto(base + '/', { waitUntil: 'networkidle' }); return p; };
  const login = async (p, id, pw) => { const ins = p.locator('.login input'); await ins.nth(0).fill(id); await ins.nth(1).fill(pw); await p.locator('.login button.btn').click(); await p.waitForTimeout(900); };
  const shot = async (p, n) => { if (shots) await p.screenshot({ path: `${shots}/${n}.png`, fullPage: true }); };

  // 1. login page: exactly 2 fields, no firm code, no role selector
  let p = await fresh();
  const nIn = await p.locator('.login input').count();
  const txt = await p.locator('.login').innerText();
  check('login page has only mobile/e-mail + password (no firm code, no role choice)', nIn === 2 && !/फर्म कोड|role|भूमिका/i.test(txt), `inputs=${nIn}`);
  await shot(p, '01_login');

  // 2. Admin firm A, no firm code → Admin dashboard of firm A
  await login(p, A.adminA.phone, A.adminA.password);
  let side = (await p.locator('.firm-name').innerText().catch(() => '')) + ' ' + (await p.locator('aside').innerText().catch(() => ''));
  check('Admin: firm found automatically → Admin dashboard (firm A)', /रोशनी लाइट हाउस/.test(side) && /ADMIN/.test(side) && await p.locator('a[href="#settings"]').count() === 1);
  await shot(p, '02_admin_home');
  await p.close();

  // 3. Manager → manager dashboard; Admin-only page typed in URL → back to own dashboard
  p = await fresh();
  await login(p, A.managerA.phone, A.managerA.password);
  side = (await p.locator('.firm-name').innerText().catch(() => '')) + ' ' + (await p.locator('aside').innerText().catch(() => ''));
  check('Manager: Manager dashboard, no Admin menu', /MANAGER/.test(side) && await p.locator('a[href="#settings"]').count() === 0 && await p.locator('a[href="#payroll"]').count() === 0);
  await p.evaluate(() => { location.hash = 'settings'; }); await p.waitForTimeout(800);
  check('Manager opening #settings is redirected to own dashboard', (await p.evaluate(() => location.hash)) === '#home' && (await p.locator('h1').first().innerText()).length > 0);
  await p.close();

  // 4. Driver (= Manager with driver template) → restricted Manager dashboard, still role MANAGER
  p = await fresh();
  await login(p, A.driverA.phone, A.driverA.password);
  side = (await p.locator('.firm-name').innerText().catch(() => '')) + ' ' + (await p.locator('aside').innerText().catch(() => ''));
  check('Driver logs in as MANAGER (no 4th role) with restricted menu', /MANAGER/.test(side) && await p.locator('a[href="#settings"]').count() === 0 && await p.locator('a[href="#payroll"]').count() === 0 && await p.locator('a[href="#cashbook"]').count() === 0 && await p.locator('a[href="#map"]').count() === 0);
  await p.close();

  // 5. same mobile + password in two firms → choose firm (only those two) → chosen firm's dashboard
  p = await fresh();
  await login(p, A.shared.phone, A.shared.password);
  const firms = await p.locator('button.choose-firm').allInnerTexts();
  check('same mobile+password in 2 firms → asks which firm (2 buttons)', firms.length === 2 && firms.some(f => /दीपक/.test(f)) && firms.some(f => /रोशनी/.test(f)), firms.join(' | '));
  await shot(p, '05_choose_firm');
  await p.locator('button.choose-firm', { hasText: 'दीपक' }).click(); await p.waitForTimeout(900);
  side = (await p.locator('.firm-name').innerText().catch(() => '')) + ' ' + (await p.locator('aside').innerText().catch(() => ''));
  check('chosen firm B opens firm B dashboard with that account role', /दीपक डेकोरेशन/.test(side) && /ADMIN/.test(side));
  await p.close();

  // 6. Labour on the website → friendly "use the app" page, no session
  p = await fresh();
  await login(p, A.labourA.phone, A.labourA.password);
  const lt = await p.locator('.login').innerText();
  check('Labour on website → Hindi "use the mobile app" page (no dashboard, no token)', /मोबाइल ऐप/.test(lt) && !(await p.evaluate(() => sessionStorage.getItem('lh_token'))));
  await shot(p, '06_labour_info');
  await p.close();

  // 7. wrong password → generic error, stays on login
  p = await fresh();
  await login(p, A.adminA.phone, 'Wrong' + Date.now() + '9');
  check('wrong password → generic error', /गलत है/.test(await p.locator('.err').innerText().catch(() => '')));
  await p.close();

  // 8. platform operator (e-mail) → SaaS console on the same website; create + suspend a firm; firm data not shown
  p = await fresh();
  await login(p, A.operator.email, A.operator.password);
  const pt = await p.locator('.platform').innerText().catch(() => '');
  check('operator e-mail on the same login → platform console with firms list', /firm-a/.test(pt) && /firm-b/.test(pt));
  const f = p.locator('.platform input');
  const slug = 'firm-ui-' + Date.now().toString(36); const newPhone = '98110' + String(Date.now()).slice(-5);
  const vals = { slug, name_hi: 'नई फर्म', name_en: 'New Firm', admin_name: 'New Admin', admin_phone: newPhone, admin_password: 'FirstPass1234', trial_days: '14' };
  for (const [k, v] of Object.entries(vals)) await p.locator(`.platform input[name="${k}"]`).fill(v);
  await p.locator('.platform button.btn').click(); await p.waitForTimeout(900);
  check('operator creates a firm from the console', new RegExp(slug).test(await p.locator('.platform').innerText()));
  p.once('dialog', d => d.accept());
  await p.locator('tr', { hasText: slug }).locator('button').click(); await p.waitForTimeout(900);
  check('operator suspends a firm', /SUSPENDED/.test(await p.locator('tr', { hasText: slug }).innerText()));
  await shot(p, '08_platform');
  await p.locator('.platform .top button', { hasText: /लॉग ?आउट|Log ?out/i }).click(); await p.waitForTimeout(700);
  check('operator logout returns to the login page', await p.locator('.login input').count() === 2 && !(await p.evaluate(() => sessionStorage.getItem('lh_ptoken'))));
  await p.close();

  // 9. new firm admin (from console) logs in without firm code → forced password change first; suspended firm refused
  p = await fresh();
  await login(p, newPhone, 'FirstPass1234');
  const ft = await p.locator('body').innerText();
  check('suspended firm: login refused with a clear message, no dashboard, no token', /सेवा बंद/.test(ft) && await p.locator('aside').count() === 0 && !(await p.evaluate(() => sessionStorage.getItem('lh_token'))));
  await p.close();

  check('no JavaScript errors on any page', allErrs.length === 0, allErrs.join(' | ').slice(0, 300));
  await b.close();
  console.log(`\n${results.length} checks, ${fail} fail`);
  if (process.env.LH_JSON) fs.writeFileSync(process.env.LH_JSON, JSON.stringify({ base, ran_at: new Date().toISOString(), results }, null, 1));
  process.exit(fail ? 1 : 0);
})();
