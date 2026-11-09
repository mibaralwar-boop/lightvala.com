// v0.7.5 Labour 360 web: Admin Labour Control Center + labour "my requests" (local throw-away site only).
//   node tests/http/labour_center_browser.js <base_url> <accounts.json>
const { chromium } = require('playwright');
const fs = require('fs');
const [base, accFile] = process.argv.slice(2);
const A = JSON.parse(fs.readFileSync(accFile, 'utf8'));
let fail = 0;
const check = (n, ok, d = '') => { if (!ok) fail++; console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${n}${d ? '  (' + d + ')' : ''}`); };
(async () => {
  const b = await chromium.launch();
  let nativeDialogs = 0;
  const login = async (who, width = 390) => {
    const ctx = await b.newContext({ viewport: { width, height: 860 }, isMobile: true, hasTouch: true });
    const p = await ctx.newPage(); const errs = []; p.on('pageerror', e => errs.push(String(e))); p.on('dialog', d => { nativeDialogs++; d.dismiss(); });
    await p.goto(base + '/', { waitUntil: 'networkidle' });
    const ins = p.locator('.login input'); await ins.nth(0).fill(who.phone); await ins.nth(1).fill(who.password);
    await p.locator('#loginBtn').click(); await p.waitForTimeout(1300);
    return { p, ctx, errs };
  };
  const posts = (p, re) => { const c = { n: 0 }; p.on('request', r => { if (r.method() === 'POST' && re.test(r.url())) c.n++; }); return c; };
  const go = async (p, hash) => { await p.goto(base + '/#' + hash); await p.waitForTimeout(1100); };

  // ---------------------------------------------------------------- Admin
  const { p, ctx, errs } = await login(A.adminA);
  const seed = await p.evaluate(async () => {
    const d = todayIst();
    const v = (await api('/venues', { method: 'POST', body: { name_hi: 'राजमहल गार्डन', name_en: 'Rajmahal Garden', lat: 27.55, lng: 76.63, radius_m: 150 } })).venue;
    const e = (await api('/events', { method: 'POST', body: { title: 'शादी', start_date: d, end_date: d } })).event;
    const s = (await api('/sites', { method: 'POST', body: { event_id: e.id, venue_id: v.id, starts_at: d + 'T00:00:00Z', ends_at: d + 'T23:00:00Z' } })).site;
    const mk = async name => (await api('/workers', { method: 'POST', body: { name_hi: name, phone_type: 'NONE', rate_paise: 80000, rate_from: '2026-01-01' } })).worker.id;
    const w1 = await mk('सुरेश'), w2 = await mk('गोपाल');
    for (const w of [w1, w2]) {
      await api('/assignments', { method: 'POST', body: { worker_id: w, event_site_id: s.id, business_date: d, shift_kind: 'DAY' } });
      await api('/attendance/assisted', { method: 'POST', body: { worker_id: w, event_site_id: s.id, verified_by: 'KNOWN_PERSONALLY', shift_kind: 'DAY', business_date: d } });
    }
    return { site: s.id, w1, w2 };
  });
  check('seeded site + two pending attendance via the real API', !!seed.site);

  await go(p, 'labour');
  const nav = await p.locator('#side-nav').innerText();
  check('menu has "लेबर कंट्रोल"', /लेबर कंट्रोल|Labour control/.test(nav));
  const ov = await p.locator('main').innerText();
  check('overview shows Day shift and pending attendance tiles', /दिन शिफ्ट/.test(ov) && /हाज़िरी जाँच बाकी/.test(ov), ov.slice(0, 160).replace(/\n/g, ' | '));
  check('overview shows money tiles for Admin', /बाकी मजदूरी/.test(ov));

  await go(p, 'labour:review');
  const decide = posts(p, /\/attendance\/[^/]+\/decide$/);
  const row = n => p.locator('tbody tr', { hasText: n });
  check('review lists both workers', await row('सुरेश').count() === 1 && await row('गोपाल').count() === 1);
  await row('गोपाल').locator('button', { hasText: /अस्वीकार/ }).click(); await p.waitForTimeout(250);
  check('reject opens the in-page dialog with a reason field', await p.locator('dialog.lv-dialog[open] input').count() === 1);
  await p.keyboard.press('Escape'); await p.waitForTimeout(300);
  check('Escape sends nothing', decide.n === 0 && await p.locator('dialog').count() === 0);
  await row('गोपाल').locator('button', { hasText: /अस्वीकार/ }).click(); await p.waitForTimeout(250);
  await p.locator('dialog [data-dialog=confirm]').click(); await p.waitForTimeout(250);
  check('empty reason is refused inside the dialog', decide.n === 0 && await p.locator('dialog .err:not([hidden])').count() === 1);
  await p.locator('dialog input').fill('साइट पर नहीं था'); await p.locator('dialog [data-dialog=confirm]').click(); await p.waitForTimeout(1500);
  check('reject with reason sends exactly one request', decide.n === 1, String(decide.n));
  await row('सुरेश').locator('button', { hasText: /मंज़ूर/ }).click(); await p.waitForTimeout(250);
  const asksFraction = await p.locator('dialog input').count() === 1;
  if (asksFraction) { await p.locator('dialog input').fill('1'); await p.locator('dialog [data-dialog=confirm]').click(); }
  await p.waitForTimeout(1500);
  check('approve (assisted = flagged → fraction asked) sends one request', asksFraction && decide.n === 2, String(decide.n));
  await p.locator('main select').first().selectOption('ALL'); await p.waitForTimeout(1300);
  const all = await p.locator('main table').innerText();
  check('ALL filter shows approved ₹800 with rate source and the rejection reason', /₹800/.test(all) && /सामान्य दर/.test(all) && /साइट पर नहीं था/.test(all), all.replace(/\n/g, ' | ').slice(0, 300));
  const dl = p.waitForEvent('download', { timeout: 4000 }).catch(() => null);
  await p.locator('main button', { hasText: 'CSV' }).click();
  const file = await dl;
  check('attendance CSV export downloads', !!file && /lightvala_attendance\.csv/.test(file.suggestedFilename()));

  await go(p, 'labour:rates');
  await p.locator('main select').first().selectOption({ label: await p.locator('main select option', { hasText: 'सुरेश' }).first().innerText() }); await p.waitForTimeout(1200);
  const rateSet = posts(p, /\/workers\/[^/]+\/rate$/);
  const card = p.locator('.card', { hasText: /दर बदलें/ });
  await card.locator('select').selectOption('NIGHT');
  await card.locator('input[type=number]').fill('600');
  await card.locator('button', { hasText: /सेव/ }).click(); await p.waitForTimeout(250);
  const body = await p.locator('dialog').innerText().catch(() => '');
  check('rate change previews amount + "approved wages not changed"', /₹600/.test(body) && /नहीं बदलेगी/.test(body), body.replace(/\n/g, ' | '));
  await p.locator('dialog [data-dialog=confirm]').click(); await p.waitForTimeout(1500);
  const after = await p.locator('main').innerText();
  check('one rate POST; Night rate today shows ₹600, Day stays general ₹800', rateSet.n === 1 && /₹600/.test(after) && /₹800/.test(after), String(rateSet.n));

  await go(p, 'labour:rules');
  const ver = await p.locator('main').innerText();
  check('rules page shows fixed policies (overtime off, no tiffin deduction)', /ओवरटाइम: बंद/.test(ver) && /कटौती: बंद/.test(ver));
  await p.locator('main tr', { hasText: 'एडवांस' }).locator('input[type=number]').fill('30');
  await p.locator('main button', { hasText: /सेव/ }).first().click(); await p.waitForTimeout(200);
  await p.locator('dialog [data-dialog=confirm]').click(); await p.waitForTimeout(1400);
  check('rules saved → version 1 with history', /v1/.test(await p.locator('main').innerText()));
  // a second Admin saves meanwhile → our stale page must not overwrite silently
  await p.evaluate(async () => { const d = await api('/admin/labour-settings'); await api('/admin/labour-settings', { method: 'POST', body: { version: d.version, settings: d.settings } }); });
  await p.locator('main button', { hasText: /सेव/ }).first().click(); await p.waitForTimeout(200);
  await p.locator('dialog [data-dialog=confirm]').click(); await p.waitForTimeout(1300);
  const stale = await p.locator('main').innerText();
  check('stale settings page shows conflict + reload button', /दूसरे एडमिन/.test(stale) && await p.locator('main button', { hasText: /नई सेटिंग खोलें/ }).count() === 1);

  for (const w of [320, 360, 412]) {
    await p.setViewportSize({ width: w, height: 860 });
    for (const tab of ['overview', 'review', 'rates', 'meals', 'disputes', 'work', 'rules']) {
      await go(p, 'labour:' + tab);
      const o = await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      if (o > 1) check(`labour:${tab} at ${w}px fits`, false, String(o));
    }
  }
  check('all Labour tabs fit 320/360/412 px (tables scroll inside cards)', true);
  const unlabeled = await p.evaluate(() => [...document.querySelectorAll('main label')].filter(l => l.getAttribute('for') && !document.getElementById(l.getAttribute('for'))).length);
  check('labels point to their controls', unlabeled === 0, String(unlabeled));
  check('no JavaScript errors (Admin)', errs.length === 0, errs.join(' | '));

  // ---------------------------------------------------------------- Manager: no rates / corrections / rules
  const m = await login(A.managerA);
  await go(m.p, 'labour');
  const mt = await m.p.locator('.tabs').innerText();
  check('manager tabs: overview, review, tiffin, work only', /सारांश/.test(mt) && /टिफिन/.test(mt) && !/दर/.test(mt) && !/शिकायतें/.test(mt) && !/नियम/.test(mt), mt.replace(/\n/g, ' | '));
  await go(m.p, 'labour:rates');
  check('manager typing #labour:rates gets the overview instead', /सारांश/.test(await m.p.locator('.tabs [aria-selected=true]').innerText()));
  const mo = await m.p.locator('main').innerText();
  check('manager overview is scoped and has no money totals', /सिर्फ़ आपकी साइटें/.test(mo) && !/बाकी मजदूरी/.test(mo));
  check('no JavaScript errors (Manager)', m.errs.length === 0, m.errs.join(' | '));
  await m.ctx.close();

  // ---------------------------------------------------------------- Labour web: own correction request
  const l = await login(A.labourA);
  await go(l.p, 'myRequests');
  const lsend = posts(l.p, /\/me\/disputes$/);
  await l.p.locator('main textarea').fill('मैं पूरा दिन काम पर था');
  await l.p.locator('main button', { hasText: /भेजें/ }).dblclick(); await l.p.waitForTimeout(1500);
  const lt = await l.p.locator('main').innerText();
  check('labour request sent once (double click) and listed as "भेजी गई"', lsend.n === 1 && /भेजी गई/.test(lt), String(lsend.n));
  await go(l.p, 'labour');
  check('labour cannot open the Labour Control Center', !/लेबर कंट्रोल/.test(await l.p.locator('body').innerText()));
  check('no JavaScript errors (Labour)', l.errs.length === 0, l.errs.join(' | '));
  await l.ctx.close();

  await go(p, 'labour:disputes');
  const dt = await p.locator('main').innerText();
  check('Admin sees the labour request', /मैं पूरा दिन काम पर था/.test(dt));
  const dd = posts(p, /\/labour\/disputes\/[^/]+\/decide$/);
  await p.locator('main button', { hasText: /जानकारी माँगें/ }).first().click(); await p.waitForTimeout(250);
  await p.locator('dialog input').fill('किस साइट पर?'); await p.locator('dialog [data-dialog=confirm]').click(); await p.waitForTimeout(1400);
  check('ask-for-info with reason → status "जानकारी चाहिए"', dd.n === 1 && /जानकारी चाहिए/.test(await p.locator('main').innerText()));
  check('no native browser dialogs anywhere', nativeDialogs === 0, String(nativeDialogs));
  await ctx.close();
  await b.close();
  console.log(fail ? `\n${fail} FAIL` : '\nALL PASS');
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
