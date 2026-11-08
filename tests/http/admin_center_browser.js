// v0.7.3 Admin Control Center pages: Finance postings + ledger + P&L + reversal, Masters, Audit log, CSV (local throw-away site only).
//   node tests/http/admin_center_browser.js <base_url> <accounts.json>
const { chromium } = require('playwright');
const fs = require('fs');
const [base, accFile] = process.argv.slice(2);
const A = JSON.parse(fs.readFileSync(accFile, 'utf8'));
let fail = 0;
const check = (n, ok, d = '') => { if (!ok) fail++; console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${n}${d ? '  (' + d + ')' : ''}`); };
(async () => {
  const b = await chromium.launch();
  const login = async (who, width = 390) => {
    const ctx = await b.newContext({ viewport: { width, height: 900 }, isMobile: true, acceptDownloads: true });
    const p = await ctx.newPage(); const errs = []; p.on('pageerror', e => errs.push(String(e)));
    await p.goto(base + '/', { waitUntil: 'networkidle' });
    const ins = p.locator('.login input'); await ins.nth(0).fill(who.phone); await ins.nth(1).fill(who.password);
    await p.locator('#loginBtn').click(); await p.waitForTimeout(1200);
    return { p, ctx, errs };
  };
  const go = async (p, r) => { await p.goto(base + '/#' + r); await p.waitForTimeout(1300); };
  const { p, ctx, errs } = await login(A.adminA);
  // Masters: add a client, a vendor, an item, a vehicle, a venue
  await go(p, 'masters');
  const card = t => p.locator('.card', { hasText: t });
  const add = async (title, fill) => { const c = card(title).first(); await fill(c); await c.locator('button.btn').click(); await p.waitForTimeout(1100); };
  await add(/ग्राहक \/ वेंडर|Client \/ vendor/, async c => { await c.locator('input').nth(0).fill('शर्मा वेडिंग'); });
  await add(/ग्राहक \/ वेंडर|Client \/ vendor/, async c => { await c.locator('select').selectOption('VENDOR'); await c.locator('input').nth(0).fill('गुप्ता टेंट'); });
  await add(/सामान|Item/, async c => { const i = c.locator('input'); await i.nth(0).fill('PAR64-UI'); await i.nth(1).fill('पार लाइट'); });
  await add(/गाड़ी|Vehicle/, async c => { await c.locator('input').nth(0).fill('rj 02 ab 7777'); });
  await add(/जगह|Venue/, async c => { await c.locator('input').nth(0).fill('रॉयल गार्डन UI'); await c.locator('input').nth(2).fill('27.55'); });
  check('venue with only lat (no lng) is refused by the form', await card(/जगह|Venue/).first().locator('.err').count() === 1);
  const txt = await p.locator('main').innerText();
  check('Masters: client, vendor, item, vehicle saved and listed', /शर्मा वेडिंग/.test(txt) && /गुप्ता टेंट/.test(txt) && /PAR64-UI/.test(txt) && /RJ02AB7777/.test(txt));
  // Finance: client invoice ₹50,000 then receipt ₹20,000 via UPI (two-step confirm)
  await go(p, 'finance');
  const post = async (type, amt, acct) => {
    const c = card(/लेन-देन दर्ज करें|Record a transaction/);
    await c.locator('select').nth(0).selectOption(type); await p.waitForTimeout(100);
    await c.locator('input').nth(0).fill(amt);
    if (acct) await c.locator('select').nth(2).selectOption(acct);
    await c.locator('button.btn').click(); await p.waitForTimeout(200);
    const preview = await c.locator('.warn').innerText().catch(() => '');
    await c.locator('button.btn').click(); await p.waitForTimeout(1100);
    return [preview, await c.locator('.p-green').count()];
  };
  let [pv, ok] = await post('client-invoice', '50000');
  check('client invoice: preview shown before posting, then saved', /50,000/.test(pv) && ok === 1, pv.slice(0, 80));
  [pv, ok] = await post('client-receipt', '20000', 'UPI');
  check('client receipt via UPI saved', ok === 1);
  const c0 = card(/लेन-देन दर्ज करें|Record a transaction/);
  await c0.locator('select').nth(0).selectOption('transfer'); await c0.locator('input').nth(0).fill('abc'); await c0.locator('button.btn').click(); await p.waitForTimeout(200);
  check('invalid amount refused before any request', await c0.locator('.err').count() === 1);
  await card(/पार्टी खाता|Party ledger/).locator('select').selectOption({ index: 1 }); await p.waitForTimeout(900);
  check('party ledger shows ₹30,000 receivable', /30,000/.test(await card(/पार्टी खाता|Party ledger/).innerText()));
  check('trial balance balanced', /बराबर ✓|Balanced ✓/.test(await p.locator('main').innerText()));
  // Cashbook UPI: CSV export + reversal of the receipt
  await p.evaluate(() => { S.cbAcct = 'UPI'; }); await go(p, 'cashbook');
  const [dl] = await Promise.all([p.waitForEvent('download', { timeout: 5000 }).catch(() => null), p.locator('button', { hasText: 'CSV' }).click()]);
  const csvText = dl ? fs.readFileSync(await dl.path(), 'utf8') : '';
  check('cashbook CSV downloads with the receipt row', /CLIENT_RECEIPT/.test(csvText) && /20000\.00/.test(csvText));
  await p.locator('button', { hasText: /उलटें|Reverse/ }).first().click(); await p.waitForTimeout(300);
  const rc = p.locator('.card', { hasText: /एंट्री उलटें|Reverse entry/ });
  await rc.locator('button.btn').click(); await p.waitForTimeout(200);
  check('reversal needs a reason', await rc.locator('.err').count() === 1);
  await rc.locator('input').fill('गलत खाते में दर्ज'); await rc.locator('button.btn').click(); await p.waitForTimeout(200); await rc.locator('button.btn').click(); await p.waitForTimeout(2200);
  const cb = await p.locator('main').innerText();
  const closing = (cb.match(/(अंतिम|आख़िरी|बंद|Closing|closing)[^:\n]*:\s*(-?₹[\d,]+)/) || [])[2];
  check('reversal posted: original kept + REVERSAL row, closing back to ₹0', /CLIENT_RECEIPT/.test(cb) && /REVERSAL/.test(cb) && closing === '₹0', String(closing));
  // Audit log
  await go(p, 'audit');
  const at = await p.locator('main').innerText();
  check('audit log lists journal posts and the reversal', /journal\.post/.test(at) && /journal\.reverse|finance\.reverse/.test(at));
  await p.locator('main input[type=search]').fill('reverse'); await p.waitForTimeout(200);
  check('audit filter works', (await p.locator('main tbody tr').count()) >= 1 && !/journal\.post\b/.test(await p.locator('main tbody').innerText()));
  for (const w of [320, 430]) { await p.setViewportSize({ width: w, height: 900 }); for (const r of ['finance', 'masters', 'audit']) { await go(p, r); const o = await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth); if (o > 1) check(`${r} at ${w}px fits`, false, String(o)); } }
  check('pages fit 320/430 px (no overflow reported above)', true);
  check('no JavaScript errors (Admin)', errs.length === 0, errs.join(' | '));
  await ctx.close();
  // Manager: no Finance/Masters/Audit in the menu, direct URL goes back home
  const m = await login(A.managerA);
  const menu = await m.p.locator('nav.nav').innerText();
  check('Manager menu has no Finance / Masters / Audit', !/हिसाब-किताब|Finance|मास्टर|Masters|बदलाव का रिकॉर्ड|Audit/.test(menu));
  await go(m.p, 'masters');
  check('Manager opening #masters lands on own dashboard', !/जगह \/ वेन्यू|Venue/.test(await m.p.locator('main').innerText()));
  check('no JavaScript errors (Manager)', m.errs.length === 0, m.errs.join(' | '));
  await b.close();
  console.log(`\n${fail ? fail + ' FAIL' : 'ALL PASS'}`); process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(2); });
