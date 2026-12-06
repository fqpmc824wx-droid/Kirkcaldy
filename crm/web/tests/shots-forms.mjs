// The Calls drawers at 1440 and 390 against the mock API, for comparing with design-mocks/02–06.
// Run: npm run build && node tests/shots-forms.mjs [outdir]
import { createRequire } from 'node:module';
import { spawn } from 'node:child_process';
import { mkdirSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createMock } from './mock-api.mjs';

const require = createRequire(import.meta.url);
const { chromium } = (() => { try { return require('playwright'); } catch { return require('/opt/node22/lib/node_modules/playwright'); } })();
const WEB = new URL('..', import.meta.url).pathname;
const OUT = process.argv[2] || join(WEB, 'screenshots');
mkdirSync(OUT, { recursive: true });
const PORT = 8095, BASE = `http://127.0.0.1:${PORT}`;
const cfg = mkdtempSync(join(tmpdir(), 'kd-shots-'));
const php = spawn('php', ['-S', `127.0.0.1:${PORT}`, join(WEB, '..', 'api', 'dev/router.php')], { env: { ...process.env, KD_CONFIG_DIR: cfg, KD_WEB_DIST: join(WEB, 'dist') }, stdio: 'ignore' });
await new Promise((r) => setTimeout(r, 700));
const browser = await chromium.launch();
const errors = [];
try {
  for (const [w, h] of [[1440, 900], [390, 844]]) {
    const phone = w < 600;
    const ctx = await browser.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: phone ? 2 : 1, isMobile: phone, hasTouch: phone, serviceWorkers: 'block', locale: 'en-GB', timezoneId: 'Europe/London' });
    const mock = createMock();
    await ctx.route('**/*', (r) => (r.request().url().startsWith(BASE) ? r.fallback() : r.abort()));
    await ctx.route(`${BASE}/api/**`, (r) => mock.handle(r));
    const page = await ctx.newPage();
    page.on('pageerror', (e) => errors.push(`[${w}] ${e.message}`));
    await page.goto(BASE + '/');
    await page.getByLabel('Email').fill('amy@example.test');
    await page.getByLabel('Password', { exact: true }).fill('harbour-lantern-oats-71');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.getByRole('button', { name: "I've read these" }).click();
    await page.locator('.ds-calls .ds-qrow').first().waitFor();
    await page.waitForTimeout(700);
    await page.locator('.ds-qrow', { hasText: 'Morag Baird' }).click();
    await page.locator('.ds-hero h2', { hasText: 'Morag Baird' }).waitFor();
    await page.waitForTimeout(400);
    const shot = async (name) => { await page.waitForTimeout(350); await page.screenshot({ path: join(OUT, `form-${name}-${w}.png`) });
      const side = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1); if (side) errors.push(`[${w}] ${name} scrolls sideways`); };
    const esc = async () => { await page.keyboard.press('Escape'); await page.waitForTimeout(200); };
    // 02 Take details
    await page.keyboard.press('d');
    await page.getByRole('dialog', { name: 'Take details' }).waitFor();
    await page.waitForTimeout(100);
    await page.keyboard.type('03051984');
    await page.locator('#td-l1').fill('12 High Street');
    await page.getByRole('button', { name: /Different phone or email/ }).click();
    await page.locator('#td-em').fill('morag@example');
    await shot('02-take-details'); await esc();
    // 03 Add family
    await page.getByRole('button', { name: /Add family member/ }).first().click();
    await page.getByRole('dialog', { name: 'Add family member' }).waitFor();
    await page.locator('#af-first').fill('Ella');
    await page.locator('#af-dob-dd').fill('02062019');
    await shot('03-add-family'); await esc();
    // 04 Call back
    await page.keyboard.press('b');
    await page.getByRole('dialog', { name: 'Call back' }).waitFor();
    await page.getByRole('button', { name: /Pick a time/ }).click();
    await page.locator('.ds-slots .slot:not(.off)').last().click();
    await page.locator('#cb-note').fill('They asked to ring after work');
    await shot('04-call-back'); await esc();
    // 05 More, Not interested, Stop, Wrong number
    await page.keyboard.press('m');
    await page.locator('.ds-menu').waitFor();
    await shot('05a-more'); await esc();
    await page.keyboard.press('x');
    await page.getByRole('dialog', { name: 'Not interested' }).waitFor();
    await page.waitForTimeout(150); await page.keyboard.press('6'); await page.locator('#ni-note').fill('Going private with family in Edinburgh.');
    await shot('05b-not-interested'); await esc();
    await page.keyboard.press('m'); await page.locator('.ds-menu').waitFor(); await page.keyboard.press('s');
    await page.getByRole('alertdialog', { name: /Stop all contact/ }).waitFor();
    await shot('05c-stop'); await esc();
    await page.keyboard.press('m'); await page.locator('.ds-menu').waitFor(); await page.keyboard.press('w');
    await page.getByRole('alertdialog', { name: /as wrong/ }).waitFor();
    await shot('05d-wrong'); await esc();
    // 06 Send a text
    await page.getByRole('button', { name: /^Text$/ }).click();
    await page.getByRole('dialog', { name: 'Send a text' }).waitFor();
    await shot('06-send-text'); await esc();
    const sideways = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1);
    if (sideways) errors.push(`[${w}] the page scrolls sideways`);
    await ctx.close();
  }
} finally {
  await browser.close();
  php.kill();
}
console.log(errors.length ? 'PROBLEMS:\n' + errors.join('\n') : 'ok');
