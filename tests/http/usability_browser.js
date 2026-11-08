/* Start usability_fixture.py first. Synthetic records only; no production requests. */
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');

(async () => {
  const browser = await chromium.launch({ headless: true, ...(fs.existsSync('/usr/bin/chromium') ? { executablePath: '/usr/bin/chromium' } : {}) });
  const checks = [];
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  const check = (name, condition) => { assert.ok(condition, name); checks.push(name); };
  try {
    await page.goto('http://127.0.0.1:8765/');
    await page.locator('.dashboard-link').first().waitFor();
    check('Admin has seven actionable overview tiles', await page.locator('.dashboard-link').count() === 7);
    await page.locator('.dashboard-link[href="#staff"]').click();
    await page.locator('.staff-count').waitFor();
    check('On-duty tile opens matching staff only', /3.*1/.test(await page.locator('.staff-count').innerText()) && await page.locator('.staff-card').count() === 1);
    check('Active filter exposes its pressed state', await page.locator('.today-tile').first().getAttribute('aria-pressed') === 'true');
    await page.locator('.today-tile').first().click();
    check('Toggle restores all staff without a page render', await page.locator('.staff-card').count() === 3);
    await page.locator('.staff-search').fill('Helper');
    check('Search count matches rendered staff', /3.*1/.test(await page.locator('.staff-count').innerText()) && await page.locator('.staff-card').count() === 1);
    await page.locator('.staff-search').fill('missing-person');
    check('No matches reports zero and provides reset', /3.*0/.test(await page.locator('.staff-count').innerText()) && await page.locator('.staff-empty button').count() === 1);
    await page.locator('.staff-empty button').click();
    await page.locator('.staff-card').nth(2).waitFor();
    check('Reset restores default filters and all three records', await page.locator('.staff-search').inputValue() === '');
    await page.getByRole('button', { name: 'English', exact: true }).click();
    await page.getByText('Showing 3 of 3 people', { exact: true }).waitFor();
    await page.getByLabel('Phone availability', { exact: true }).selectOption('NONE');
    check('Phone filter has translated label and correct count', await page.getByText('Showing 1 of 3 people', { exact: true }).count() === 1);
    await page.getByLabel('Phone availability', { exact: true }).selectOption('ALL');
    for (const width of [320, 375, 768]) {
      await page.setViewportSize({ width, height: 900 });
      check(`Staff cards fit ${width}px viewport`, await page.locator('.staff-card').evaluateAll(els => els.every(e => e.getBoundingClientRect().right <= innerWidth && e.getBoundingClientRect().left >= 0)));
      if (width === 320) {
        await page.locator('.menu-btn').click();
        check('Mobile drawer opens accessibly', await page.locator('.menu-btn').getAttribute('aria-expanded') === 'true');
        await page.keyboard.press('Escape');
        check('Escape closes mobile drawer', await page.locator('.menu-btn').getAttribute('aria-expanded') === 'false');
      }
    }
    await page.goto('http://127.0.0.1:8765/?manager');
    await page.locator('.dashboard-link').first().waitFor();
    check('Manager shortcuts respect its available navigation', await page.locator('.dashboard-link').count() === 3 && await page.locator('.dashboard-link[href="#payroll"],.dashboard-link[href="#devices"],.dashboard-link[href="#attendance"],.dashboard-link[href="#expenses"]').count() === 0);
    check('No browser JavaScript errors', errors.length === 0);
    console.log(JSON.stringify({ passed: checks.length, checks }, null, 2));
  } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exit(1); });
