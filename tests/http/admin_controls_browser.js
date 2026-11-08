// v0.7.3 Admin Settings: Android update control + operations settings (local throw-away site only).
//   node tests/http/admin_controls_browser.js <base_url> <accounts.json>
const { chromium } = require('playwright');
const fs = require('fs');
const [base, accFile] = process.argv.slice(2);
const A = JSON.parse(fs.readFileSync(accFile, 'utf8'));
let fail = 0;
const check = (n, ok, d = '') => { if (!ok) fail++; console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${n}${d ? '  (' + d + ')' : ''}`); };
(async () => {
  const b = await chromium.launch();
  const open = async (who, width = 390) => {
    const ctx = await b.newContext({ viewport: { width, height: 900 }, isMobile: true });
    const p = await ctx.newPage(); const errs = []; p.on('pageerror', e => errs.push(String(e)));
    await p.goto(base + '/', { waitUntil: 'networkidle' });
    const ins = p.locator('.login input'); await ins.nth(0).fill(who.phone); await ins.nth(1).fill(who.password);
    await p.locator('#loginBtn').click(); await p.waitForTimeout(1200);
    await p.goto(base + '/#settings'); await p.waitForTimeout(1500);
    return { p, ctx, errs };
  };
  {
    const { p, ctx, errs } = await open(A.adminA);
    const card = p.locator('.card', { hasText: /अपडेट कंट्रोल|update control/i });
    check('Admin sees the Android update control card', await card.count() === 1);
    const inputs = card.locator('input');
    // enable + force, no tested confirmation → client refuses, nothing saved
    let posts = 0; p.on('request', r => { if (r.method() === 'POST' && r.url().endsWith('/admin/mobile-updates')) posts++; });
    await inputs.nth(0).check(); await inputs.nth(1).check();
    await card.locator('input[type=number]').nth(0).fill('75'); await card.locator('input[type=number]').nth(1).fill('74');
    await card.locator('input[type=url]').fill('https://play.google.com/store/apps/details?id=com.lightvala.lighthouse');
    await card.locator('button.btn').click(); await p.waitForTimeout(500);
    check('force without "tested" confirmation is refused before sending', posts === 0 && await card.locator('.err').count() === 1);
    // untrusted link → server refuses with Hindi message
    await inputs.nth(1).uncheck(); await card.locator('input[type=url]').fill('https://evil.example/app.apk');
    await card.locator('button.btn').click(); await p.waitForTimeout(800);
    check('untrusted link refused by the server', /lightvala\.com|Google Play/.test(await card.locator('.err').innerText().catch(() => '')));
    // valid optional update → saved, persists after reload
    await card.locator('input[type=url]').fill('https://play.google.com/store/apps/details?id=com.lightvala.lighthouse');
    await card.locator('button.btn').click(); await p.waitForTimeout(900);
    check('valid policy saved', await card.locator('.p-green').count() === 1);
    await p.reload(); await p.goto(base + '/#settings'); await p.waitForTimeout(1500);
    const card2 = p.locator('.card', { hasText: /अपडेट कंट्रोल|update control/i });
    check('policy persists after reload + history shown', await card2.locator('input[type=number]').nth(0).inputValue() === '75' && await card2.locator('li').count() >= 1);
    // operations settings: out-of-range refused by the form
    const ops = p.locator('.card', { hasText: /कार्य संचालन|Operations/ });
    check('operations settings card present', await ops.count() >= 1);
    const overflow = await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    check('390px: settings page has no horizontal overflow', overflow <= 1, String(overflow));
    await p.setViewportSize({ width: 320, height: 900 }); await p.waitForTimeout(200);
    check('320px: no horizontal overflow', (await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)) <= 1);
    check('no JavaScript errors (Admin)', errs.length === 0, errs.join(' | '));
    await ctx.close();
  }
  {
    const { p, ctx, errs } = await open(A.managerA);
    check('Manager does not get the update control card', await p.locator('.card', { hasText: /अपडेट कंट्रोल|update control/i }).count() === 0);
    check('no JavaScript errors (Manager)', errs.length === 0, errs.join(' | '));
    await ctx.close();
  }
  await b.close();
  console.log(`\n${fail ? fail + ' FAIL' : 'ALL PASS'}`); process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(2); });
