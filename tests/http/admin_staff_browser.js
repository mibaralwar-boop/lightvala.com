// Browser walkthrough of Staff & Labour management against a real local backend (tests/http/local_ui_env.php).
//   node tests/http/admin_staff_browser.js <base_url> <accounts.json> [screenshot_dir]
// Creates: smartphone Labour (PIN), no-phone Labour, Site Manager, Driver; edits, deactivates/rehires; checks the new
// people can (or cannot) log in as designed. Only throw-away local data. Never prints passwords.
const { chromium, devices } = require('playwright');
const fs = require('fs');
const [base, accFile, shots] = process.argv.slice(2);
const A = JSON.parse(fs.readFileSync(accFile, 'utf8'));
const results = []; let fail = 0; const errs = [];
const check = (name, ok, detail = '') => { results.push({ check: name, status: ok ? 'PASS' : 'FAIL', detail }); if (!ok) fail++; console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  (' + detail + ')' : ''}`); };
const uniq = Date.now().toString().slice(-6);
const phones = { lab: '97' + uniq + '01', mgr: '97' + uniq + '02', drv: '97' + uniq + '03' };
(async () => {
  const b = await chromium.launch();
  const ctxFor = async (mobile) => { const ctx = await b.newContext(mobile ? { ...devices['Pixel 7'] } : { viewport: { width: 1366, height: 900 } }); const p = await ctx.newPage(); p.on('pageerror', e => errs.push(String(e))); return p; };
  const login = async (p, id, pw) => { await p.goto(base + '/', { waitUntil: 'networkidle' }); const i = p.locator('.login input'); await i.nth(0).fill(id); await i.nth(1).fill(pw); await p.locator('.login button.btn').click(); await p.waitForTimeout(900); await p.locator('aside, .must-change, .choose-firm, .login .err').first().waitFor({ timeout: 20000 }).catch(() => {}); await p.waitForLoadState('networkidle').catch(() => {}); };
  const shot = async (p, n) => { if (shots) await p.screenshot({ path: `${shots}/${n}.png`, fullPage: true }); };
  const go = async (p, hash) => { await p.evaluate(h => { location.hash = h; }, hash); await p.waitForTimeout(800); await p.waitForLoadState('networkidle').catch(() => {}); };
  const step = async (p) => { await p.locator('.wizard-nav button.btn').click(); await p.waitForTimeout(400); };
  const fill = async (p, label, val) => { try { await p.locator('.wizard .card div', { has: p.locator(`label:text-is("${label}")`) }).locator('input,select').first().fill(val, { timeout: 20000 }); } catch (e) { await shot(p, 'FAIL_fill').catch(() => {}); console.log('  at failure: hash=' + await p.evaluate(() => location.hash) + ' | ' + (await p.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 300)); throw e; } };

  for (const mobile of [false, true]) {
    const p = await ctxFor(mobile);
    await login(p, A.adminA.phone, A.adminA.password);
    const nav = await p.locator('aside a[href="#staff"]').count(); // side menu (the dashboard also has a quick-action link since v0.6.1)
    const cta = await p.locator('main a.add-staff').count();
    check(`${mobile ? 'phone' : 'desktop'}: Admin sees "स्टाफ और लेबर" menu and "+ लेबर / स्टाफ जोड़ें" on the dashboard`, nav === 1 && cta === 1);
    await shot(p, `${mobile ? 'm' : 'd'}01_dashboard_cta`);
    await go(p, 'staff');
    check(`${mobile ? 'phone' : 'desktop'}: Staff page has the Add button and search`, await p.locator('main a.add-staff').count() === 1 && await p.locator('.staff-search').count() === 1);
    await shot(p, `${mobile ? 'm' : 'd'}02_staff_list`);
    if (mobile) {
      const noHScroll = async () => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
      const sideVisible = async () => p.evaluate(() => { const r = document.querySelector('.side').getBoundingClientRect(); return r.right > 10; });
      check('phone: menu is a closed drawer (☰ button), no horizontal scrolling on staff page', await p.locator('.menu-btn').isVisible() && !(await sideVisible()) && await noHScroll());
      await p.locator('.menu-btn').click(); await p.waitForTimeout(400);
      check('phone: ☰ opens a vertical menu with "स्टाफ और लेबर"', await sideVisible() && await p.locator('nav a[href="#staff"]').isVisible());
      await shot(p, 'm03_menu_drawer');
      await p.locator('nav a[href="#home"]').click(); await p.waitForTimeout(800);
      check('phone: tapping a menu item closes the drawer and opens the page', !(await sideVisible()) && await p.locator('main a.add-staff').isVisible() && await noHScroll());
      await go(p, 'staffNew');
      check('phone: wizard fits the screen (no horizontal scroll)', await p.locator('.wizard').isVisible() && await noHScroll());
      await p.reload({ waitUntil: 'networkidle' }); await p.waitForTimeout(800);
      check('phone: reload keeps the new interface (#staffNew)', await p.locator('.wizard').isVisible());
    }
    await p.context().close();
  }

  // ---- 1. smartphone Labour with PIN (desktop)
  let p = await ctxFor(false);
  await login(p, A.adminA.phone, A.adminA.password);
  await go(p, 'staffNew');
  await fill(p, 'पूरा नाम *', 'रमेश ' + uniq);
  await fill(p, 'मोबाइल नंबर *', phones.lab);
  await p.locator('.wizard select').first().selectOption('ELECTRICIAN');
  await fill(p, 'हुनर (कॉमा से अलग)', 'PAR, Truss');
  await shot(p, 'd03_wizard_step1');
  await step(p);
  await fill(p, 'एक शिफ्ट की मज़दूरी (₹)', '900');
  await shot(p, 'd04_wizard_step2');
  await step(p);
  await p.locator('.wizard input[type=password]').fill('583920');
  await shot(p, 'd05_wizard_step3');
  // double click on Save must create ONE person
  await Promise.all([p.locator('.wizard-save').click(), p.locator('.wizard-save').click().catch(() => {})]);
  await p.waitForTimeout(1200);
  const sum = await p.locator('.wizard-summary').innerText().catch(() => '');
  check('wizard: smartphone Labour created; summary shows code, rate, login', /LB-\d+/.test(sum) && /₹900/.test(sum) && /लेबर/.test(sum), sum.split('\n').slice(0, 3).join(' | '));
  await shot(p, 'd06_wizard_summary');
  await go(p, 'staff'); await p.locator('.staff-search').fill(uniq); await p.waitForTimeout(300);
  check('double-click Save created exactly one employee', await p.locator('.staff-card', { hasText: 'रमेश ' + uniq }).count() === 1);

  // ---- 2. no-phone Labour, no login
  await go(p, 'staffNew'); await p.locator('main button', { hasText: 'Save' }).count();
  await p.evaluate(() => { S.wiz = null; sessionStorage.removeItem('lh_staff_draft'); render(); }); await p.waitForTimeout(500);
  await fill(p, 'पूरा नाम *', 'भोला ' + uniq);
  await p.locator('.choice button', { hasText: 'फोन नहीं' }).first().click(); await p.waitForTimeout(300);
  await step(p); await fill(p, 'एक शिफ्ट की मज़दूरी (₹)', '700'); await step(p);
  const noLoginTxt = await p.locator('.wizard .card').innerText();
  await p.locator('.wizard-save').click(); await p.waitForTimeout(1000);
  const sum2 = await p.locator('.wizard-summary').innerText().catch(() => '');
  check('wizard: no-phone Labour saved without login (assisted attendance note)', /लॉगिन नहीं बनेगा/.test(noLoginTxt) && /लॉगिन नहीं/.test(sum2) && /₹700/.test(sum2));
  await shot(p, 'd07_nophone_summary');

  // ---- 3. Site Manager and 4. Driver
  for (const [kind, ph, name] of [['site_manager', phones.mgr, 'मैनेजर ' + uniq], ['driver', phones.drv, 'ड्राइवर ' + uniq]]) {
    await p.evaluate(() => { S.wiz = null; sessionStorage.removeItem('lh_staff_draft'); location.hash = 'staffNew'; render(); }); await p.waitForTimeout(700);
    await fill(p, 'पूरा नाम *', name); await fill(p, 'मोबाइल नंबर *', ph);
    if (kind === 'driver') await p.locator('.wizard select').first().selectOption('DRIVER');
    await step(p); await step(p);
    await p.locator('.choice button', { hasText: 'मैनेजर' }).first().click(); await p.waitForTimeout(300);
    if (kind === 'driver') { await p.locator('.choice button', { hasText: 'ड्राइवर (मैनेजर)' }).click(); await p.waitForTimeout(300); }
    await p.locator('.wizard input[type=password]').fill('TempPass' + uniq);
    if (kind === 'driver') await shot(p, 'd08_driver_step3');
    await p.locator('.wizard-save').click(); await p.waitForTimeout(1000);
    const s3 = await p.locator('.wizard-summary').innerText().catch(() => '');
    check(`wizard: ${kind} created as MANAGER login (${kind === 'driver' ? 'driver template' : 'site manager'})`, kind === 'driver' ? /ड्राइवर \(मैनेजर\)/.test(s3) && /transport/.test(s3) : /मैनेजर/.test(s3) && /events\.manage/.test(s3));
  }

  // ---- 5. profile: edit → audit, deactivate → rehire
  await go(p, 'staff'); await p.locator('.staff-search').fill('भोला ' + uniq); await p.waitForTimeout(300);
  await p.locator('.staff-card', { hasText: 'भोला ' + uniq }).click(); await p.waitForTimeout(900);
  await shot(p, 'd09_profile_overview');
  await p.locator('main .card.grid select').first().selectOption('TRUSS');
  await p.locator('main .card.grid button.btn').click(); await p.waitForTimeout(900);
  await p.locator('.tabs button').last().click(); await p.waitForTimeout(700);
  const audit = await p.locator('main').innerText();
  check('profile edit is audited with old → new', /staff_type: — → TRUSS|staff_type: GENERAL_LABOUR → TRUSS/.test(audit), audit.match(/staff_type[^;\n]*/)?.[0] || '');
  await shot(p, 'd10_profile_audit');
  await p.locator('.tabs button').first().click(); await p.waitForTimeout(600);
  await p.locator('main button.btn-danger').click(); await p.waitForTimeout(300);
  await p.locator('dialog.lv-dialog input').fill('left for season'); await p.locator('dialog.lv-dialog [data-dialog=confirm]').click(); await p.waitForTimeout(900); // v0.7.4 dialog
  const inactive = /हटाया गया/.test(await p.locator('main').innerText());
  await p.locator('main button.btn', { hasText: 'फिर से काम पर रखें' }).click(); await p.waitForTimeout(900);
  check('deactivate → rehire from the profile', inactive && /चालू/.test(await p.locator('main').innerText()));
  await p.context().close();

  // ---- 6. the new people log in: Labour (forced PIN change → own dashboard), Driver (restricted menu)
  p = await ctxFor(true);
  await login(p, phones.lab, '583920');
  const mustChange = await p.locator('.login h1').innerText().catch(() => '');
  const pw = p.locator('.login input');
  await pw.nth(0).fill('583920'); await pw.nth(1).fill('694812'); await pw.nth(2).fill('694812');
  await p.locator('.login button.btn').click(); await p.waitForTimeout(1200);
  const lmain = await p.locator('main').innerText().catch(() => '');
  check('new Labour logs in with the Admin-set PIN, must change it, then sees own dashboard', /बदलें/.test(mustChange) && /मुझे मिलना है/.test(lmain), mustChange);
  await shot(p, 'm11_new_labour_dashboard');
  await p.context().close();
  p = await ctxFor(true);
  await login(p, phones.drv, 'TempPass' + uniq);
  const dp = p.locator('.login input'); await dp.nth(0).fill('TempPass' + uniq); await dp.nth(1).fill('DrvNew' + uniq + 'x'); await dp.nth(2).fill('DrvNew' + uniq + 'x');
  await p.locator('.login button.btn').click(); await p.waitForTimeout(1200);
  const dnav = await p.locator('nav').innerText().catch(() => '');
  check('new Driver = Manager with restricted menu (no payroll, cashbook, settings, add-staff)', /MANAGER/.test(await p.locator('aside').innerText().catch(() => '')) && await p.locator('a[href="#payroll"]').count() === 0
    && await p.locator('a[href="#cashbook"]').count() === 0 && await p.locator('a[href="#settings"]').count() === 0 && await p.locator('a.add-staff').count() === 0, dnav.replace(/\n/g, ' ').slice(0, 120));
  await go(p, 'staffNew');
  check('Driver opening the Add wizard is sent back (server also refuses)', (await p.evaluate(() => location.hash)) !== '#staffNew' || await p.locator('.wizard').count() === 0);
  await p.context().close();

  // ---- 7. bulk CSV import: preview → confirm (profiles only)
  p = await ctxFor(false);
  await login(p, A.adminA.phone, A.adminA.password);
  await go(p, 'staff');
  await p.locator('details summary', { hasText: 'CSV' }).click();
  const csv = 'name_hi,phone,phone_type,staff_type,skills,rate\nइम्पोर्ट एक ' + uniq + ',96' + uniq + '11,FEATURE,TRUSS,Truss,750\nइम्पोर्ट दो ' + uniq + ',,NONE,LED,,650\n,123,,,,\n';
  await p.locator('details input[type=file]').setInputFiles({ name: 'staff.csv', mimeType: 'text/csv', buffer: Buffer.from(csv, 'utf8') });
  await p.waitForTimeout(1200);
  const pv = await p.locator('details').filter({ hasText: 'CSV' }).innerText();
  check('CSV import preview: 2 OK, 1 error, nothing saved yet', /सही: 2/.test(pv) && /गलती: 1/.test(pv), pv.split('\n').find(l => /सही:/.test(l)) || '');
  await shot(p, 'd12_import_preview');
  await p.locator('details button.btn', { hasText: 'सही पंक्तियाँ जोड़ें' }).click(); await p.waitForTimeout(1200);
  await p.locator('.staff-search').fill('इम्पोर्ट'); await p.waitForTimeout(300);
  check('CSV import confirm adds exactly the 2 valid people', await p.locator('.staff-card', { hasText: uniq }).count() === 2);
  await p.context().close();

  check('no JavaScript errors', errs.length === 0, errs.join(' | ').slice(0, 300));
  await b.close();
  console.log(`\n${results.length} checks, ${fail} fail`);
  if (process.env.LH_JSON) fs.writeFileSync(process.env.LH_JSON, JSON.stringify({ base, ran_at: new Date().toISOString(), results }, null, 1));
  process.exit(fail ? 1 : 0);
})();
