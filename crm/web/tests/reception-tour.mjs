// Reception walkthrough for the manual and the reception review (mock API, signed in as the reception test user).
// Screenshots + the visible text of each step go to the out dir. Run: npm run build && node tests/reception-tour.mjs <outdir>
import { createRequire } from 'node:module';
import { spawn } from 'node:child_process';
import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createMock } from './mock-api.mjs';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const WEB = new URL('..', import.meta.url).pathname;
const OUT = process.argv[2] || join(WEB, 'screenshots', 'reception-tour');
mkdirSync(OUT, { recursive: true });
const PORT = 8097, BASE = `http://127.0.0.1:${PORT}`;
const cfg = mkdtempSync(join(tmpdir(), 'kd-tour-'));
const php = spawn('php', ['-S', `127.0.0.1:${PORT}`, join(WEB, '..', 'api', 'dev/router.php')], { env: { ...process.env, KD_CONFIG_DIR: cfg, KD_WEB_DIST: join(WEB, 'dist') }, stdio: 'ignore' });
await new Promise((r) => setTimeout(r, 800));
const browser = await chromium.launch();
const log = [];
const errors = [];

async function snap(page, name, note = '') {
  await page.waitForTimeout(500);
  await page.screenshot({ path: join(OUT, `${name}.png`) });
  const text = await page.evaluate(() => (document.querySelector('main') || document.body).innerText.replace(/\n{3,}/g, '\n\n'));
  const dialog = await page.evaluate(() => { const d = document.querySelector('[role="dialog"], .ds-drawer'); return d ? d.innerText : ''; });
  log.push(`##### ${name}${note ? ' — ' + note : ''}\n${dialog ? '[DIALOG]\n' + dialog + '\n[PAGE]\n' : ''}${text.slice(0, 6000)}\n`);
}

try {
  for (const [w, h, tag] of [[1440, 900, 'laptop'], [390, 844, 'phone']]) {
    const phone = w < 600;
    const ctx = await browser.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: phone ? 2 : 1, isMobile: phone, hasTouch: phone, serviceWorkers: 'block', locale: 'en-GB', timezoneId: 'Europe/London' });
    const mock = createMock({ signedInAs: 'amy@example.test', amyAcked: false });
    await ctx.route('**/*', (r) => (r.request().url().startsWith(BASE) ? r.fallback() : r.abort()));
    await ctx.route(`${BASE}/api/**`, (r) => mock.handle(r));
    const page = await ctx.newPage();
    page.on('pageerror', (e) => errors.push(`[${tag}] ${e.message}`));
    page.on('console', (m) => { if (m.type() === 'error') errors.push(`[${tag}] console: ${m.text()}`); });

    const go = async (route, name, note) => { await page.goto(`${BASE}/#/${route}`); await page.waitForLoadState('networkidle').catch(() => {}); await snap(page, `${tag}-${name}`, note); };
    await go('calls', '01-calls', 'first screen after sign-in');
    const ack = page.getByRole('button', { name: "I've read these" });
    if (await ack.count()) { await ack.click(); await page.waitForTimeout(600); await snap(page, `${tag}-01b-calls-after-rules`, 'Calls after house rules'); }
    if (!phone) {
      // Open the first person and step through what a caller does.
      const row = page.locator('.ds-calls .ds-qrow').first();
      if (await row.count()) { await row.click(); await page.locator('.ds-hero h2').waitFor().catch(() => {}); await snap(page, `${tag}-02-person-on-calls`); }
      await page.mouse.wheel(0, 700); await snap(page, `${tag}-03-person-scrolled`);
      await page.mouse.wheel(0, 900); await snap(page, `${tag}-04-person-scrolled-more`);
      await page.mouse.wheel(0, -3000);
      for (const [label, name] of [['Take details', '05-take-details'], ['No answer', '06-no-answer'], ['Call back', '07-call-back'], ['Not interested', '08-not-interested']]) {
        const b = page.getByRole('button', { name: new RegExp('^' + label) }).first();
        if (await b.count()) { await b.click().catch(() => {}); await snap(page, `${tag}-${name}`, `after pressing ${label}`); await page.keyboard.press('Escape').catch(() => {}); await page.waitForTimeout(300); }
      }
      const more = page.getByRole('button', { name: /^More/ }).first();
      if (await more.count()) { await more.click().catch(() => {}); await snap(page, `${tag}-09-more`, 'More menu'); await page.keyboard.press('Escape'); }
      const fam = page.getByRole('button', { name: /Add family member/ }).first();
      if (await fam.count()) { await fam.click().catch(() => {}); await snap(page, `${tag}-10-add-family`, 'Add family member'); await page.keyboard.press('Escape'); }
    }
    await go('callbacks', '11-callbacks');
    await go('people', '12-people');
    const prow = page.locator('table tbody tr').first();
    if (await prow.count()) { await prow.click().catch(() => {}); await page.waitForTimeout(800); await snap(page, `${tag}-13-person-page`, 'person page from People'); }
    await go('messages', '14-messages');
    await go('messages/templates', '15-messages-templates');
    await go('messages/say', '16-what-to-say');
    await go('numbers', '17-numbers');
    await go('settings/account', '18-my-account');
    await go('rules', '19-rules');
    await go('calls', '20-calls-again');
    const add = page.getByRole('button', { name: /Add someone/ }).first();
    if (await add.count()) { await add.click().catch(() => {}); await snap(page, `${tag}-21-add-someone`); await page.keyboard.press('Escape'); }
    const rang = page.getByRole('button', { name: /They rang us/ }).first();
    if (await rang.count()) { await rang.click().catch(() => {}); await snap(page, `${tag}-22-they-rang-us`); await page.keyboard.press('Escape'); }
    await ctx.close();
  }
  // Signed out: the sign-in screen.
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block', locale: 'en-GB' });
  const mock = createMock({});
  await ctx.route('**/*', (r) => (r.request().url().startsWith(BASE) ? r.fallback() : r.abort()));
  await ctx.route(`${BASE}/api/**`, (r) => mock.handle(r));
  const page = await ctx.newPage();
  await page.goto(BASE + '/'); await page.waitForTimeout(800); await snap(page, 'laptop-00-sign-in');
  await ctx.close();
} finally {
  writeFileSync(join(OUT, 'tour.txt'), log.join('\n') + '\n\nERRORS:\n' + errors.join('\n'));
  await browser.close();
  php.kill();
}
console.log('done', OUT, 'errors', errors.length);
