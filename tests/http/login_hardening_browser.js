// v0.7.0 web login hardening (local throw-away site from tests/http/local_ui_env.php only; never a real host).
//   node tests/http/login_hardening_browser.js <base_url> <accounts.json>
// Checks: one request per click burst, Hindi-keyboard PIN digits, offline message in Hindi, phone widths 320–430 px
// without horizontal overflow, Hindi + English. Never prints passwords.
const { chromium } = require('playwright');
const fs = require('fs');
const [base, accFile] = process.argv.slice(2);
const A = JSON.parse(fs.readFileSync(accFile, 'utf8'));
let fail = 0;
const check = (name, ok, detail = '') => { if (!ok) fail++; console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  (' + detail + ')' : ''}`); };
const toDevanagari = s => s.replace(/[0-9]/g, d => String.fromCharCode(0x0966 + Number(d)));
(async () => {
  const b = await chromium.launch();
  const page = async (width = 390, lang = 'hi') => {
    const ctx = await b.newContext({ viewport: { width, height: 800 }, isMobile: true, hasTouch: true });
    await ctx.addInitScript(l => { try { localStorage.setItem('lh_lang', l); } catch (_) {} }, lang);
    const p = await ctx.newPage(); const errs = []; p.on('pageerror', e => errs.push(String(e)));
    await p.goto(base + '/', { waitUntil: 'networkidle' });
    return { p, ctx, errs };
  };
  // 1. a burst of clicks + Enter sends ONE login request (no double lockout count)
  {
    const { p, ctx } = await page();
    let n = 0; p.on('request', r => { if (r.url().endsWith('/auth/login') && r.method() === 'POST') n++; });
    await p.route('**/auth/login', async route => { await new Promise(r => setTimeout(r, 700)); await route.continue(); });
    const ins = p.locator('.login input');
    await ins.nth(0).fill(A.adminA.phone); await ins.nth(1).fill('WrongPass12345');
    // all within the in-flight window: click, then two more clicks and two Enter key presses dispatched immediately
    const disabled = await p.evaluate(() => {
      const btn = document.getElementById('loginBtn'), pwd = document.querySelectorAll('.login input')[1];
      btn.click();
      const d = btn.disabled;
      btn.click(); btn.dispatchEvent(new MouseEvent('click', { bubbles: true }));
      for (let i = 0; i < 2; i++) pwd.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
      return d;
    });
    await p.waitForTimeout(1500);
    check('click burst sends exactly one login request', n === 1, `requests=${n}`);
    check('button is disabled while checking', disabled === true);
    check('wrong password shows an error after the single request', await p.locator('.login .err').count() === 1);
    await ctx.close();
  }
  // 2. Labour PIN typed with Hindi digits logs in
  {
    const { p, ctx } = await page();
    const ins = p.locator('.login input');
    await ins.nth(0).fill('+91 ' + A.labourA.phone); await ins.nth(1).fill(toDevanagari(A.labourA.password));
    await p.locator('#loginBtn').click(); await p.waitForTimeout(1200);
    check('Hindi-digit PIN + "+91 " number opens the Labour dashboard', await p.locator('.login').count() === 0);
    await ctx.close();
  }
  // 3. offline: clear Hindi message, no raw "Failed to fetch"
  {
    const { p, ctx } = await page();
    await p.route('**/auth/login', route => route.abort('internetdisconnected'));
    const ins = p.locator('.login input');
    await ins.nth(0).fill(A.adminA.phone); await ins.nth(1).fill('Whatever12345');
    await p.locator('#loginBtn').click(); await p.waitForTimeout(600);
    const txt = await p.locator('.login .err').innerText().catch(() => '');
    check('offline shows Hindi network message', /सर्वर से संपर्क नहीं हो पाया/.test(txt) && !/Failed to fetch/i.test(txt), txt.slice(0, 60));
    check('button usable again after a failure', !(await p.locator('#loginBtn').isDisabled()));
    await ctx.close();
  }
  // 4. empty fields: no request
  {
    const { p, ctx } = await page();
    let n = 0; p.on('request', r => { if (r.url().endsWith('/auth/login')) n++; });
    await p.locator('#loginBtn').click(); await p.waitForTimeout(300);
    check('empty form sends nothing and explains', n === 0 && await p.locator('.login .err').count() === 1);
    await ctx.close();
  }
  // 5. narrow Android widths, Hindi and English: login page + Admin dashboard without horizontal overflow or JS errors.
  //    One login per language (the server's own per-account rate limit is 20 per 15 min), then resize.
  for (const [lang, who] of [['hi', A.adminA], ['en', A.adminB]]) {
    const { p, ctx, errs } = await page(320, lang);
    const loginOverflow = {};
    for (const w of [320, 360, 390, 430]) { await p.setViewportSize({ width: w, height: 800 }); loginOverflow[w] = await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth); }
    const ins = p.locator('.login input');
    await ins.nth(0).fill(who.phone); await ins.nth(1).fill(who.password);
    await p.locator('#loginBtn').click(); await p.waitForTimeout(1500);
    const loggedIn = await p.locator('.login').count() === 0;
    for (const w of [320, 360, 390, 430, 768, 1280]) {
      await p.setViewportSize({ width: w, height: 800 }); await p.waitForTimeout(150);
      const dash = await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      check(`${lang} ${w}px: ${w <= 430 ? 'login + ' : ''}admin dashboard fit the screen`, loggedIn && dash <= 1 && (w > 430 || loginOverflow[w] <= 1), `login=${loginOverflow[w] ?? '-'} dash=${dash} loggedIn=${loggedIn}`);
    }
    check(`${lang}: no JavaScript errors`, errs.length === 0, errs.slice(0, 2).join(' | '));
    await ctx.close();
  }
  await b.close();
  console.log(`\n${fail === 0 ? 'ALL PASS' : fail + ' FAIL'}`);
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(2); });
