// Every screen at 1440 and 390 against the mock API (deviceScaleFactor 1), with three checks on each:
// - nothing paints a white or near-white background (the owner's sage palette: no white anywhere)
// - no button label wraps onto two lines
// - the page never scrolls sideways
// plus: a toast never covers the Calls outcome bar.
// Run: npm run build && node tests/shots-all.mjs [outdir]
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
const PORT = 8096, BASE = `http://127.0.0.1:${PORT}`;
const cfg = mkdtempSync(join(tmpdir(), 'kd-shots-'));
const php = spawn('php', ['-S', `127.0.0.1:${PORT}`, join(WEB, '..', 'api', 'dev/router.php')], { env: { ...process.env, KD_CONFIG_DIR: cfg, KD_WEB_DIST: join(WEB, 'dist') }, stdio: 'ignore' });
await new Promise((r) => setTimeout(r, 700));
const browser = await chromium.launch();
const problems = [];
const shots = [];

/** In the page: elements with a near-white background, and buttons whose label runs onto two lines. */
const audit = () => {
  const out = { white: [], wrapped: [] };
  const name = (el) => (el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).slice(0, 3).join('.') : ''));
  const visible = (el) => { const r = el.getBoundingClientRect(); const s = getComputedStyle(el); return r.width > 2 && r.height > 2 && s.visibility !== 'hidden' && s.display !== 'none' && +s.opacity > 0.05; };
  for (const el of document.querySelectorAll('body *')) {
    if (!visible(el)) continue;
    const s = getComputedStyle(el);
    const m = /rgba?\(([\d.]+),\s*([\d.]+),\s*([\d.]+)(?:,\s*([\d.]+))?\)/.exec(s.backgroundColor);
    if (m && +m[1] >= 244 && +m[2] >= 244 && +m[3] >= 240 && (m[4] === undefined || +m[4] > 0.5)) out.white.push(`${name(el)} ${s.backgroundColor}`);
    if (/(^|\s)white|#fff/i.test(s.backgroundImage) || /rgb\(255, 255, 255\)/.test(s.backgroundImage)) out.white.push(`${name(el)} gradient ${s.backgroundImage.slice(0, 60)}`);
  }
  for (const el of document.querySelectorAll('button, a.btn, a.ds-btn, .ds-btn, .btn, [role="button"], .ds-tab, .ds-fchip, .ds-segmented button')) {
    if (!visible(el)) continue;
    const text = [...el.childNodes].filter((n) => n.nodeType === 3 && n.textContent.trim()).concat([...el.querySelectorAll('span, b')].filter((n) => n.textContent.trim() && !n.querySelector('span,b')));
    for (const n of text) {
      const range = document.createRange(); range.selectNodeContents(n);
      const tops = new Set([...range.getClientRects()].filter((r) => r.width > 0).map((r) => Math.round(r.top)));
      if (tops.size > 1) { out.wrapped.push(`${name(el)} "${el.textContent.trim().replace(/\s+/g, ' ').slice(0, 40)}"`); break; }
    }
  }
  out.sideways = document.documentElement.scrollWidth > innerWidth + 1;
  return out;
};

async function check(page, label) {
  await page.waitForTimeout(450);
  const file = join(OUT, `${label}.png`);
  await page.screenshot({ path: file });
  shots.push(file);
  const a = await page.evaluate(audit);
  for (const w of [...new Set(a.white)].slice(0, 5)) problems.push(`${label}: white background ${w}`);
  for (const w of [...new Set(a.wrapped)].slice(0, 5)) problems.push(`${label}: label wraps ${w}`);
  if (a.sideways) problems.push(`${label}: scrolls sideways`);
}

const OWNER_ROUTES = ['calls', 'calls/dob', 'calls/anyone_else', 'calls/never_asked', 'callbacks', 'people', 'board', 'overview', 'messages', 'messages/templates', 'numbers', 'team', 'claude',
  'settings/team', 'settings/shifts', 'settings/calling', 'settings/wording', 'settings/claude', 'settings/meta', 'settings/account', 'audit', 'rules'];
const RECEPTION_ROUTES = ['calls', 'people', 'numbers', 'callbacks', 'messages', 'settings/account', 'rules'];

try {
  for (const [w, h] of [[1440, 900], [390, 844]]) {
    const phone = w < 600;
    const mk = async (opts) => {
      const ctx = await browser.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: 1, isMobile: phone, hasTouch: phone, serviceWorkers: 'block', locale: 'en-GB', timezoneId: 'Europe/London' });
      const mock = createMock(opts);
      await ctx.route('**/*', (r) => (r.request().url().startsWith(BASE) ? r.fallback() : r.abort()));
      await ctx.route(`${BASE}/api/**`, (r) => mock.handle(r));
      const page = await ctx.newPage();
      page.on('pageerror', (e) => problems.push(`[${w}] ${e.message}`));
      return { ctx, page };
    };
    // Signed out: the sign-in page.
    {
      const { ctx, page } = await mk({});
      await page.goto(BASE + '/');
      await page.getByLabel('Email').waitFor();
      await check(page, `all-login-${w}`);
      await ctx.close();
    }
    for (const [who, routes] of [['hamza@example.test', OWNER_ROUTES], ['amy@example.test', RECEPTION_ROUTES]]) {
      const role = who.startsWith('hamza') ? 'owner' : 'reception';
      const { ctx, page } = await mk({ signedInAs: who, amyAcked: true });
      for (const r of routes) {
        await page.goto(`${BASE}/#/${r}`);
        await page.waitForLoadState('networkidle').catch(() => {});
        await page.waitForTimeout(500);
        await check(page, `all-${role}-${r.replace(/\//g, '-')}-${w}`);
      }
      // Sort and filters (Dec 2026): the queue's Filter chips open, They asked › Delete my details, People filtered.
      await page.goto(`${BASE}/#/calls`);
      await page.locator('.ds-calls .ds-qrow').first().waitFor();
      await page.getByRole('button', { name: /^Filter/ }).click();
      await page.locator('.ds-qfilters').waitFor();
      await check(page, `all-${role}-calls-filters-${w}`);
      await page.getByRole('button', { name: /^Filter/ }).click();
      await page.locator('.ds-calls .ds-qrow').first().click();
      await page.locator('.ds-hero h2').waitFor();
      const del = page.locator('.ds-asked').getByRole('button', { name: 'Delete my details' });
      if (await del.count()) {
        await del.scrollIntoViewIfNeeded();
        await del.click();
        await page.getByRole('dialog', { name: 'Delete request for Hamza' }).waitFor();
        await check(page, `all-${role}-calls-delete-request-${w}`);
        await page.keyboard.press('Escape');
      } else problems.push(`[${w}] no Delete my details chip on Calls`);
      await page.goto(`${BASE}/#/people?sort=az&signed_up=custom&not_rung=1${role === 'owner' ? '&has_stop=1' : ''}`);
      await page.waitForLoadState('networkidle').catch(() => {});
      await page.waitForTimeout(500);
      await check(page, `all-${role}-people-filters-${w}`);
      // A person on Calls, then a toast: it must sit clear of the outcome bar.
      await page.goto(`${BASE}/#/calls`);
      await page.locator('.ds-calls .ds-qrow').first().waitFor();
      await page.locator('.ds-calls .ds-qrow').first().click();
      await page.locator('.ds-hero h2').waitFor();
      await check(page, `all-${role}-calls-person-${w}`);
      if (role === 'reception') {
        await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
        await check(page, `all-${role}-calls-person-scrolled-${w}`);
        await page.getByRole('button', { name: /No answer/ }).first().click();
        const toast = page.locator('.toast').first();
        await toast.waitFor({ timeout: 4000 }).catch(() => {});
        if (await toast.isVisible().catch(() => false)) {
          await page.waitForTimeout(400);
          const [t, o] = await Promise.all([toast.boundingBox(), page.locator('.ds-outcome:visible').first().boundingBox()]);
          if (t && o && t.y + t.height > o.y + 1 && t.y < o.y + o.height) problems.push(`[${w}] the toast covers the outcome bar (toast ${Math.round(t.y)}-${Math.round(t.y + t.height)}, bar ${Math.round(o.y)}-${Math.round(o.y + o.height)})`);
          await check(page, `all-${role}-calls-toast-${w}`);
        } else problems.push(`[${w}] no toast after No answer`);
      }
      // The person page.
      await page.goto(`${BASE}/#/people`);
      await page.waitForTimeout(600);
      const href = await page.locator('a[href*="#/p/"]').first().getAttribute('href').catch(() => null);
      if (href) { await page.goto(BASE + '/' + href.replace(/^\//, '')); await page.waitForTimeout(700); await check(page, `all-${role}-person-${w}`); }
      if (phone) { const menu = page.getByRole('button', { name: /^More$|Menu/ }).first(); if (await menu.isVisible().catch(() => false)) { await menu.click(); await check(page, `all-${role}-menu-${w}`); } }
      await ctx.close();
    }
  }
} finally {
  await browser.close();
  php.kill();
}
console.log(shots.length + ' screenshots');
console.log(problems.length ? 'PROBLEMS:\n' + problems.join('\n') : 'ok');
process.exit(problems.length ? 1 : 0);
