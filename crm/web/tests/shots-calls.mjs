// Calls screen at 1440 and 390 against the mock API, for comparing with design-mocks/01-calls and 09-phone.
// Run: npm run build && node tests/shots-calls.mjs [outdir]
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
const PORT = 8094, BASE = `http://127.0.0.1:${PORT}`;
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
    if (phone) {
      await page.screenshot({ path: join(OUT, `calls-${w}-list.png`) });
      await page.locator('.ds-qrow', { hasText: 'Morag Baird' }).click();
    } else {
      await page.locator('.ds-qrow', { hasText: 'Morag Baird' }).click();
    }
    await page.locator('.ds-hero h2', { hasText: 'Morag Baird' }).waitFor();
    await page.waitForTimeout(400);
    await page.screenshot({ path: join(OUT, `calls-${w}.png`), fullPage: phone });
    const sideways = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1);
    if (sideways) errors.push(`[${w}] the page scrolls sideways`);
    await ctx.close();
  }
} finally {
  await browser.close();
  php.kill();
}
console.log(errors.length ? 'PROBLEMS:\n' + errors.join('\n') : 'ok');
