// v0.7.4 UI/UX: accessible dialogs, single toast, labelled fields, busy buttons, shortcuts, logout-everywhere (local site only).
//   node tests/http/ui_ux_browser.js <base_url> <accounts.json>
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
  const count = (p, re) => { const c = { n: 0 }; p.on('request', r => { if (r.method() === 'POST' && re.test(r.url())) c.n++; }); return c; };
  const { p, ctx, errs } = await login(A.adminA);
  check('#app is not one big live region', await p.evaluate(() => !document.getElementById('app').hasAttribute('aria-live')));
  const qa = await p.locator('.dashboard-actions').innerText();
  check('Admin dashboard shortcuts include Finance, Cashbook, Stock', /हिसाब-किताब|Finance/.test(qa) && /कैशबुक|Cashbook|cashbook/i.test(qa) && /स्टॉक|Stock|सामान/i.test(qa), qa.replace(/\n/g, ' | '));
  await p.evaluate(() => { toast('one'); toast('two'); toast('three'); });
  check('toast never stacks (one element, last message)', await p.locator('.toast').count() === 1 && (await p.locator('.toast').innerText()) === 'three');
  await p.goto(base + '/#settings'); await p.waitForTimeout(1500);
  const unlabeled = await p.evaluate(() => [...document.querySelectorAll('main label')].filter(l => { const f = l.getAttribute('for'); return !f || !document.getElementById(f); }).length);
  check('every form label in Settings points to its control', unlabeled === 0, String(unlabeled));
  // staff profile of a non-admin with login: Cancel / Escape send nothing, Confirm sends exactly one request
  await p.goto(base + '/#staff'); await p.waitForTimeout(1500);
  const box = p.locator('.login-actions', { has: p.locator('button', { hasText: /फ़ोन हटाएँ|Revoke/ }) }).first();
  const found = await box.count() === 1 && await box.locator('[data-action=logout-everywhere]').count() === 1;
  check('staff page shows login controls for a non-Admin', found);
  if (found) {
    const rev = count(p, /\/sessions\/revoke$/);
    await box.locator('[data-action=logout-everywhere]').click(); await p.waitForTimeout(200);
    check('custom dialog opens (Cancel focused first)', await p.locator('dialog.lv-dialog[open]').count() === 1 && await p.evaluate(() => document.activeElement?.dataset?.dialog === 'cancel'));
    await p.locator('dialog [data-dialog=cancel]').click(); await p.waitForTimeout(300);
    await box.locator('[data-action=logout-everywhere]').click(); await p.waitForTimeout(200); await p.keyboard.press('Escape'); await p.waitForTimeout(300);
    check('Cancel and Escape send nothing', rev.n === 0 && await p.locator('dialog').count() === 0);
    await box.locator('[data-action=logout-everywhere]').click(); await p.waitForTimeout(200);
    await p.locator('dialog [data-dialog=confirm]').dblclick(); await p.waitForTimeout(1200);
    check('confirm (even double-clicked) sends exactly one request', rev.n === 1, String(rev.n));
    const sus = count(p, /\/users\/[^/]+\/status$/);
    await box.locator('button', { hasText: /लॉगिन रोकें|Suspend login/i }).first().click(); await p.waitForTimeout(200);
    check('suspend asks for a reason in the same dialog (no browser prompt)', await p.locator('dialog input').count() === 1);
    await p.keyboard.press('Escape'); await p.waitForTimeout(300);
    check('suspend cancelled → nothing sent', sus.n === 0);
  }
  for (const w of [320, 360, 375]) {
    await p.setViewportSize({ width: w, height: 860 });
    for (const r of ['home', 'cashbook', 'finance', 'audit', 'staff']) { await p.goto(base + '/#' + r); await p.waitForTimeout(700); const o = await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth); if (o > 1) check(`${r} at ${w}px fits`, false, String(o)); }
  }
  check('Admin pages fit 320/360/375 px', true);
  check('no JavaScript errors (Admin)', errs.length === 0, errs.join(' | '));
  await ctx.close();
  const m = await login(A.managerA);
  const mq = await m.p.locator('.dashboard-actions').innerText().catch(() => '');
  check('Manager shortcuts have no Finance', !/हिसाब-किताब|Finance/.test(mq), mq.replace(/\n/g, ' | '));
  await m.ctx.close();
  const l = await login(A.labourA);
  await l.p.goto(base + '/#myPin'); await l.p.waitForTimeout(1200);
  const lo = count(l.p, /\/auth\/logout-all$/);
  await l.p.locator('[data-action=logout-others]').click(); await l.p.waitForTimeout(200);
  await l.p.locator('dialog [data-dialog=confirm]').click(); await l.p.waitForTimeout(1200);
  check('Labour can log out other sessions (one request) and stays logged in here', lo.n === 1 && await l.p.locator('.login').count() === 0);
  check('no JavaScript errors (Labour)', l.errs.length === 0, l.errs.join(' | '));
  check('no native browser confirm/prompt/alert used anywhere', nativeDialogs === 0, String(nativeDialogs));
  await b.close();
  console.log(`\n${fail ? fail + ' FAIL' : 'ALL PASS'}`); process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(2); });
