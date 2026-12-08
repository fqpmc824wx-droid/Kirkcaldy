// Playwright run of the front end against the REAL PHP API (local MariaDB, local php -S, test env).
// Covers what the foundation has built: sign-in, the owner's 2FA set-up screen, the house-rules card,
// re-auth, invite links → set password, settings (narrow-only window), the audit viewer + verify,
// the idle curtain (via X-KD-Test-Now time travel, test env only) and sign-out. Screens whose
// endpoints are still 501 must show "Not built yet" cleanly, never crash.
// Synthetic people only (.test emails). Nothing leaves 127.0.0.1.
// Run: npm run build && node tests/real-api.mjs   (needs the kd_test MariaDB user from api/README.md)
import { createRequire } from 'node:module';
import { spawn, execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { mkdirSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { createServer } from 'node:net';
import { join } from 'node:path';

// A sheet moves focus to its first field just after it opens: wait for that before typing, so no keystroke is lost.
const sheetReady = (pg) => pg.waitForFunction(() => !!document.activeElement?.closest('.sheet-body'), null, { timeout: 5000 });
const require = createRequire(import.meta.url);
const { chromium } = (() => { try { return require('playwright'); } catch { return require('/opt/node22/lib/node_modules/playwright'); } })();

const WEB = new URL('..', import.meta.url).pathname;
const API = join(WEB, '..', 'api');
const SHOTS = join(WEB, 'screenshots');
const PORT = Number(process.env.KD_REAL_API_PORT || 8094);
const BASE = `http://127.0.0.1:${PORT}`;
const DB = { host: process.env.KD_TEST_DB_HOST || '127.0.0.1', port: process.env.KD_TEST_DB_PORT || '3306', user: process.env.KD_TEST_DB_USER || 'kd_test', pass: process.env.KD_TEST_DB_PASS || 'kd_test_pw', name: process.env.KD_TEST_FRONTEND_DB || (process.env.KD_TEST_DB_PREFIX || 'kd_test_') + 'frontend' };
if (!/^kd_test[a-z0-9_]*$/.test(DB.name)) throw new Error('KD_TEST_FRONTEND_DB must start kd_test');
const OWNER = { email: 'owner@example.test', password: 'tolbooth-lighthouse-kettle-29' };
const AMY = { email: 'amy@example.test', password: 'harbour-lantern-oats-71' };
mkdirSync(SHOTS, { recursive: true });

const results = [];
let failed = 0;
const check = (name, cond, extra = '') => { results.push(`${cond ? 'PASS' : 'FAIL'}  ${name}${extra ? ` (${extra})` : ''}`); if (!cond) failed++; };
// Pick (ui/kit.tsx) stands in for <select> (the iPhone picker is white): list its options, or choose one by value / { label }.
const pickOpts = async (ctl) => { await ctl.click(); const lb = ctl.page().locator('.pick-pop'); const t = await lb.getByRole('option').allTextContents(); await ctl.page().keyboard.press('Escape'); await lb.waitFor({ state: 'detached' }); return t; };
const choose = async (ctl, v) => { await ctl.click(); const lb = ctl.page().locator('.pick-pop'); await (typeof v === 'string' ? lb.locator(`[data-v="${v}"]`) : lb.getByRole('option', { name: v.label, exact: true })).click(); };

function totp(secret, offsetSteps = 0) {
  const alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const c of secret.replace(/[\s=]/g, '').toUpperCase()) bits += alpha.indexOf(c).toString(2).padStart(5, '0');
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const msg = Buffer.alloc(8);
  msg.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000) + offsetSteps));
  const h = createHmac('sha1', key).update(msg).digest();
  const o = h[h.length - 1] & 15;
  return String((h.readUInt32BE(o) & 0x7fffffff) % 1000000).padStart(6, '0');
}

// Fresh database and config.
execFileSync('mariadb', [`-u${DB.user}`, `-p${DB.pass}`, `-h${DB.host}`, `-P${DB.port}`, '-e', `DROP DATABASE IF EXISTS ${DB.name}; CREATE DATABASE ${DB.name} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`]);
const root = mkdtempSync(join(tmpdir(), 'kd-real-'));
mkdirSync(join(root, 'config')); mkdirSync(join(root, 'storage/logs'), { recursive: true });
// Another checkout's server on this port would be tested instead of this one (silently: php -S just fails to bind).
await new Promise((ok) => { const s = createServer(); s.once('error', () => { console.error(`Port ${PORT} is already in use (another checkout's test server?). Set KD_REAL_API_PORT to a free port.`); process.exit(2); }); s.listen(PORT, '127.0.0.1', () => s.close(ok)); });
const php = spawn('php', ['-S', `127.0.0.1:${PORT}`, join(API, 'dev/router.php')], {
  env: { ...process.env, KD_CONFIG_DIR: join(root, 'config'), KD_STORAGE_DIR: join(root, 'storage'), KD_INSTALL_ENV: 'test', KD_WEB_DIST: join(WEB, 'dist') }, stdio: 'ignore',
});
await new Promise((r) => setTimeout(r, 800));

// Installer step 1 only (writes secret.php, migrates, creates the owner WITHOUT 2FA), so the
// front end's own 2FA set-up screen is what turns the owner's code on.
{
  const r1 = await fetch(`${BASE}/install/`, { headers: { Accept: 'text/html' } });
  const html = await r1.text();
  const token = html.match(/name="form_token" value="([^"]+)"/)?.[1];
  const cookie = (r1.headers.getSetCookie?.() || []).map((c) => c.split(';')[0]).join('; ');
  const body = new URLSearchParams({ action: 'setup', form_token: token, db_host: DB.host, db_port: DB.port, db_name: DB.name, db_user: DB.user, db_pass: DB.pass, app_url: BASE, owner_name: 'Hamza', owner_email: OWNER.email, owner_password: OWNER.password, owner_password2: OWNER.password });
  const r2 = await fetch(`${BASE}/install/`, { method: 'POST', body, redirect: 'manual', headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'text/html', Cookie: cookie, Origin: BASE } });
  check('installer step 1 (test env, local DB)', r2.status === 303, `status ${r2.status}`);
}

const browser = await chromium.launch();
const outbound = [];
let lastPage = null;
const consoleErrors = [];
const bad = [];
const newCtx = async (viewport, extra = {}) => {
  const ctx = await browser.newContext({ viewport, isMobile: viewport.width < 600, hasTouch: viewport.width < 600, serviceWorkers: 'block', locale: 'en-GB', timezoneId: 'Europe/London', ...extra });
  await ctx.route('**/*', (r) => { const u = r.request().url(); if (u.startsWith(BASE)) return r.fallback(); outbound.push(u); return r.abort(); });
  const page = await ctx.newPage();
  lastPage = page;
  page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource: the server responded with a status of (40[01349]|409|422|501)/.test(m.text())) consoleErrors.push(m.text()); });
  page.on('pageerror', (e) => consoleErrors.push('pageerror ' + e.message));
  page.on('response', async (r) => { if (r.status() === 400 || r.status() >= 500) { let b = ''; try { b = (await r.text()).slice(0, 200); } catch { /* */ } bad.push(`${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}${new URL(r.url()).search} ${b}`); } });
  return { ctx, page };
};
const shot = (page, n) => page.screenshot({ path: join(SHOTS, `${n}.png`) });

/** Runs one step; a failure is recorded with a screenshot and the run carries on. */
async function step(name, page, fn) {
  try { await fn(); }
  catch (e) {
    check(name, false, e.message.split('\n')[0].slice(0, 160));
    await page.screenshot({ path: join(SHOTS, `_fail-real-${name.replace(/[^a-z0-9]+/gi, '-').slice(0, 40)}.png`) }).catch(() => {});
  }
}

try {
  const { ctx, page } = await newCtx({ width: 1280, height: 800 });
  // ------------------------------------------------------------ owner: sign in → 2FA set-up → house rules
  await page.goto(BASE + '/');
  await page.waitForURL(/\/login$/);
  await page.getByLabel('Email').fill(OWNER.email);
  await page.getByLabel('Password', { exact: true }).fill(OWNER.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await page.getByRole('heading', { name: 'Set up your code' }).waitFor();
  const secret = (await page.locator('.secret').textContent()).trim();
  check('owner without 2FA gets the set-up screen (totp_setup), QR drawn by our server', (await page.locator('img.qr').getAttribute('src')).startsWith('data:image/svg+xml'));
  await shot(page, 'real-01-totp-setup-1280');
  await page.getByLabel('6-digit code').fill('000000');
  await page.getByRole('button', { name: 'Turn on the code' }).click();
  await page.getByText(/didn't work/).waitFor();
  check('a wrong code is refused with the server copy', true);
  // B5 (V36): with the code on, re-auth takes only a code (or a recovery code); each code works once.
  let lastStep = Math.floor(Date.now() / 30000);
  const freshCode = async () => {
    for (;;) {
      const now = Math.floor(Date.now() / 30000);
      for (const off of [0, 1]) if (now + off > lastStep) { lastStep = now + off; return totp(secret, off); }
      await new Promise((r) => setTimeout(r, 2000));
    }
  };
  let codesShown = '';
  page.once('dialog', (d) => { codesShown = d.message(); void d.accept(); });
  await page.getByLabel('6-digit code').fill(totp(secret));
  await page.getByRole('button', { name: 'Turn on the code' }).click();
  await page.getByText('Before you start: our house rules').waitFor();
  check('2FA turned on → session upgraded → house-rules card', true);
  const shownCodes = codesShown.match(/\d{4} \d{4} \d{4}/g) || [];
  check('B5: ten recovery codes are shown once, in a box to close, when the code is turned on', shownCodes.length === 10 && new Set(shownCodes).size === 10, codesShown.slice(0, 80));
  await page.getByRole('button', { name: "I've read these" }).click();

  await step('Overview renders from the real API', page, async () => {
    // Home is Calls for everyone (redesign, Dec 2026); the owner's Overview report is one link away.
    await page.locator('.ds-calls .ds-tabs').waitFor({ timeout: 8000 });
    check('owner lands on Calls', true);
    // The owner's Overview (Team now, Queue) is still there, linked from Numbers (review: regressions 2).
    await page.goto(`${BASE}/#/overview`);
    await page.getByRole('heading', { name: 'Team now' }).waitFor({ timeout: 8000 });
    check('owner Overview renders from the real API (Team now, Queue)', await page.getByRole('heading', { name: 'Queue' }).isVisible());
    await page.goto(`${BASE}/#/numbers`);
    await page.locator('.ds-tile').first().waitFor({ timeout: 8000 });
    await page.waitForTimeout(400);
    await shot(page, 'real-02-numbers-1280');
    check('Numbers v2 renders from the real API (4 waiting-list cards, 14 days, 4 drop-outs)', (await page.locator('.ds-tile').count()) === 4
      && (await page.locator('.ds-chart circle').count()) === 14 && (await page.locator('.ds-drops li').count()) === 4);
    // Set targets: PATCH /api/settings (owner, audited), read back through GET /api/numbers.
    await page.getByRole('button', { name: 'Set targets' }).click();
    const tg = page.getByRole('dialog', { name: 'Set targets' });
    await tg.waitFor();
    await tg.getByLabel('Calls a day (whole desk)').fill('40');
    await tg.getByLabel('Complete in Dentally (%)').fill('95');
    await tg.getByRole('button', { name: 'Save targets' }).click();
    await page.locator('.toast').getByText('Targets saved').waitFor({ timeout: 8000 });
    const t = await page.evaluate(async () => (await (await fetch('/api/numbers?range=week')).json()));
    check('Set targets → PATCH /api/settings → Numbers measures against them (a day target × 7 for the week)', t.targets.calls_day === 40 && t.targets.complete_pct === 95 && t.calls_range.made_target === 280, JSON.stringify(t.targets));
  });

  // ------------------------------------------------------------ Add someone (synthetic) → person page
  const NAME = 'Testy Alpha';
  await step('Add someone', page, async () => {
    await page.goto(`${BASE}/#/people`);
    await page.locator('.topbar').getByRole('button', { name: 'Add someone' }).click();
    await sheetReady(page);
    await page.getByLabel('Full name').fill(NAME);
    await page.getByLabel('Mobile').fill('07700 900111');
    await page.getByLabel('Postcode').fill('KY1 1AA');
    await page.getByText('They asked to join the waiting list').click();
    await page.getByRole('button', { name: 'Add to the list' }).click();
    await page.getByRole('heading', { name: new RegExp(NAME) }).waitFor({ timeout: 8000 });
    await page.waitForTimeout(400);
    await shot(page, 'real-03-person-added-1280');
    check('Add someone → POST /api/leads → person page', true);
    check('Send a text: off in plain English until the record is complete', await page.getByText('Text opens once their details are in Dentally', { exact: false }).first().isVisible());
  });
  await step('search by digits', page, async () => {
    await page.keyboard.press('/');
    await page.keyboard.type('900111');
    await page.getByRole('option', { name: new RegExp(NAME) }).waitFor({ timeout: 8000 });
    check('search finds them by the last digits (blind-index search)', true);
    await page.keyboard.press('Escape');
  });
  await step('search by name and sort A-Z (names are encrypted at rest, M40)', page, async () => {
    const found = await page.evaluate(async (q) => (await fetch('/api/search', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': (await (await fetch('/api/me')).json()).session.csrf }, body: JSON.stringify({ q }) })).json(), 'testy al');
    check('search finds them by first name + the start of the surname (decrypt-and-scan, no name index)', (found.rows || []).some((r) => r.name === NAME), JSON.stringify(found).slice(0, 160));
    const sql = (q) => execFileSync('mariadb', [`-u${DB.user}`, `-p${DB.pass}`, `-h${DB.host}`, `-P${DB.port}`, '-N', '-e', q, DB.name]).toString().trim();
    check('no plain name column in the database (0018 on a fresh install)',
      sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('lead','person') AND COLUMN_NAME IN ('name','first_name','last_name','name_norm')") === '0');
    check('their name is stored encrypted, with its exact-match hash', sql("SELECT COUNT(*) FROM `lead` WHERE is_practice = 0 AND name_enc IS NOT NULL AND name_hmac IS NOT NULL") !== '0');
    // sort=name is the older address of sort=az: surname, then first name (Find::nameKey), worked out after decryption.
    const names = await page.evaluate(async () => (await (await fetch('/api/people?sort=name&per_page=100')).json()).rows.map((r) => r.name));
    const norm = (x) => x.normalize('NFD').replace(/\p{Mn}+/gu, '').toLowerCase();
    const key = (n) => { const w = n.trim().split(/\s+/); const last = w.length > 1 ? w.pop() : ''; return [norm(last), norm(w.join(' '))]; };
    const cmp = (a, b) => { const x = key(a); const y = key(b); return x[0] < y[0] ? -1 : x[0] > y[0] ? 1 : x[1] < y[1] ? -1 : x[1] > y[1] ? 1 : 0; };
    const inOrder = names.every((n, i) => i === 0 || cmp(names[i - 1], n) <= 0);
    check('People sort=name is A-Z by surname on the decrypted names', names.length > 0 && inOrder, names.join(', ').slice(0, 120));
  });
  await step('sort, filters and the family tabs (real server)', page, async () => {
    const r = await page.evaluate(async () => {
      const get = async (u) => { const x = await fetch(u); return [x.status, x.status === 200 ? await x.json() : null]; };
      const [qs, q] = await get('/api/queue?category=anyone_else&sort=az&source=facebook&not_rung=1');
      const [ps, p] = await get('/api/people?sort=people&signed_up=custom&signed_from=2020-01-01&signed_to=2030-12-31');
      const [bad] = await get('/api/people?sort=random');
      const [badDate] = await get('/api/queue?signed_up=custom&signed_from=2026-13-40');
      return { qs, cats: q && Object.keys(q.categories), sort: q && q.sort, ps, n: p && p.total, bad, badDate };
    });
    check('GET /api/queue with a tab, a sort and filters: 200, six tab counts', r.qs === 200 && r.cats?.join('|') === 'all|dob|address|family|anyone_else|never_asked' && r.sort === 'az', JSON.stringify(r));
    check('GET /api/people sorted by most people with a custom date range: 200', r.ps === 200 && r.n >= 1, JSON.stringify(r));
    check('the server refuses a made-up sort and a bad date (400)', r.bad === 400 && r.badDate === 400);
  });
  await step('Calls: claim + outcome + undo', page, async () => {
    await page.goto(`${BASE}/#/calls`);
    await page.locator('.ds-calls').waitFor();
    const opened = await Promise.race([
      page.locator('.ds-hero h2').waitFor({ timeout: 10000 }).then(() => true),
      page.locator('.ds-blank').waitFor({ timeout: 10000 }).then(() => false),
    ]).catch(() => false);
    await page.waitForTimeout(800);
    await shot(page, 'real-04-calls-1280');
    if (!opened) {
      check('Calls: no one to claim right now (server said)', true, ((await page.locator('.ds-calls').textContent()) || '').trim().slice(0, 120));
      return;
    }
    check('Calls: atomic claim opened a person by themselves', true, (await page.locator('.ds-hero h2').textContent()).trim());
    const noAns = page.locator('.ds-outcome').getByRole('button', { name: /No answer/ });
    if (!(await noAns.isEnabled())) { check('Calls: No answer is off for this person (server rules)', true); return; }
    await page.keyboard.press('n');
    await page.locator('.toast').first().waitFor({ timeout: 8000 });
    const toastText = (await page.locator('.toast').first().textContent()).trim();
    check('No answer logged (POST /api/leads/{id}/outcome); the toast is server copy', toastText.length > 5, toastText.slice(0, 80));
    await shot(page, 'real-05-after-outcome-1280');
    await page.keyboard.press('u');
    await page.waitForTimeout(800);
    const after = (await page.locator('.toasts').textContent()).trim();
    check('U → POST /api/activity/{id}/undo answered', /Undone|Too late|undo/i.test(after), after.slice(0, 80));
  });
  await step('Practice Patient call loop', page, async () => {
    await page.goto(`${BASE}/#/next?practice=1`); // an old address: lands on Calls with the Practice Patient open
    await page.getByText('Practice call: a safe pretend person').waitFor({ timeout: 8000 });
    check('practice claim (POST /api/queue/claim {practice:true}) opens the Practice Patient on Calls', true);
    await page.waitForTimeout(400);
    await shot(page, 'real-04b-practice-card-1280');
    const out = page.waitForResponse((r) => /\/outcome$/.test(r.url()), { timeout: 8000 });
    await page.locator('.ds-outcome').getByRole('button', { name: /No answer/ }).click();
    const res = await out;
    const body = await res.json().catch(() => ({}));
    check('practice outcome logged (POST /api/leads/{id}/outcome)', res.status() === 200, `${res.status()} ${JSON.stringify(body).slice(0, 90)}`);
    await page.locator('.toast').filter({ hasText: /No answer|logged|Practice/i }).first().waitFor({ timeout: 8000 }).catch(() => {});
    await shot(page, 'real-04c-practice-outcome-1280');
    await page.keyboard.press('u');
    await page.waitForTimeout(900);
    const after = (await page.locator('.toasts').textContent()).trim();
    check('practice undo (POST /api/activity/{id}/undo)', /Undone|Too late|undo/i.test(after), after.slice(0, 90));
  });
  // Any time of day (the Practice Patient's buttons and a queued text don't depend on calling hours).
  await step('Practice Patient: Send a text (nothing is sent)', page, async () => {
    const pid = execFileSync('mariadb', [`-u${DB.user}`, `-p${DB.pass}`, `-h${DB.host}`, `-P${DB.port}`, '-N', '-e', 'SELECT public_id FROM `lead` WHERE is_practice = 1', DB.name]).toString().trim();
    await page.goto(`${BASE}/#/p/${pid}`);
    const tx = page.locator('section.texts');
    await tx.waitFor({ timeout: 8000 });
    check('real: Send a text with the six approved templates', (await pickOpts(tx.locator('.pick'))).length === 6);
    await choose(tx.locator('.pick'), { label: 'Address only' });
    check('real: the template is filled and fits one text', /\/160 characters · 1 text/.test(await tx.locator('[aria-live]').textContent()));
    await tx.getByRole('button', { name: 'Send text' }).click();
    await page.locator('.toast').getByText(/Practice: nothing is sent/).waitFor({ timeout: 8000 });
    check('real: POST /api/leads/{id}/texts on the Practice Patient queues nothing (M16)', true);
    check('real: the Practice Patient\'s Call works at any hour (M16)', await page.getByRole('button', { name: 'Call', exact: true }).first().isVisible());
    await shot(page, 'real-05b-practice-text-1280');
  });
  await step('Got details from the person page', page, async () => {
    const seen = [];
    const onReq = (r) => { if (r.url().includes('/api/')) seen.push(`${r.method()} ${r.url()}`); };
    page.on('request', onReq);
    await page.goto(`${BASE}/#/people?q=${encodeURIComponent(NAME)}`); // an old address with ?q= (before B4)
    await page.getByRole('link', { name: NAME }).first().waitFor();
    check('real: an old ?q= address moves the text into memory and out of the address (B4)', !(await page.evaluate(() => location.href)).includes('q='), await page.evaluate(() => location.href));
    check('real: People search is POST /api/people with no text in any request address (B4)',
      seen.some((x) => /^POST .*\/api\/people$/.test(x)) && !seen.some((x) => /[?&]q=/.test(x)), seen.join(' | '));
    page.off('request', onReq);
    await page.getByRole('link', { name: NAME }).first().click();
    await page.getByRole('heading', { name: new RegExp(NAME) }).waitFor();
    await page.getByRole('button', { name: 'Add details' }).click();
    await page.locator('[id$="-dob-dd"]').first().fill('120884');
    await page.waitForTimeout(150);
    check('real: 120884 read back as Sunday 12 August 1984 · age 42', ((await page.locator('.dob-words').first().textContent()) || '').includes('Sunday 12 August 1984 · age 42'));
    await page.getByLabel('First line').fill('14 Example Road');
    await page.getByRole('button', { name: 'Save details' }).click();
    await page.locator('.toast').getByText(/✓ Saved/).waitFor({ timeout: 8000 });
    await page.waitForTimeout(600);
    await shot(page, 'real-06-person-details-1280');
    check('POST /api/leads/{id}/details saved; household card updates', await page.getByText(/✓ Saved|✓ Complete/).first().isVisible());
  });
  await step('Show DOB (logged reveal)', page, async () => {
    await page.getByRole('button', { name: 'Show date of birth' }).first().click();
    await page.getByText(/12\/08\/1984/).first().waitFor({ timeout: 8000 });
    check('Show reveals the DOB from POST /api/persons/{id}/reveal', true);
  });
  await step('Stop removes the buttons', page, async () => {
    await page.getByRole('button', { name: 'They said stop' }).first().click();
    await page.getByRole('button', { name: 'Next' }).click();
    await page.getByRole('button', { name: /Yes, stop all calls/ }).click();
    await page.getByText('STOP · DO NOT CONTACT').waitFor({ timeout: 8000 });
    await page.waitForTimeout(400);
    await shot(page, 'real-07-person-stopped-1280');
    check('real Stop: banner shown, Call/WhatsApp/Email not drawn', (await page.getByRole('button', { name: /^(Call|WhatsApp|Email)$/ }).count()) === 0);
    check('owner sees Undo Stop', await page.getByRole('button', { name: 'Undo Stop' }).isVisible());
  });
  for (const [path, name, file] of [['/calls', 'Calls', 'real-08-calls-owner-1280'], ['/callbacks', 'Call-backs', 'real-09-callbacks-1280'], ['/people', 'People', 'real-10-people-1280'], ['/messages/script', 'What to say', 'real-11-what-to-say-1280'], ['/numbers', 'Numbers', 'real-11b-numbers-1280']]) {
    await step(`${name} renders from the real API`, page, async () => {
      await page.goto(`${BASE}/#${path}`);
      await page.waitForTimeout(1500);
      const err = await page.getByRole('heading', { name: 'Something went wrong' }).count();
      await shot(page, file);
      check(`${name} renders from the real API`, !err, err ? 'error' : '');
    });
  }

  // ------------------------------------------------------------ owner makes Amy's invite link (re-auth)
  let url = '';
  await step('invite link', page, async () => {
    await page.goto(`${BASE}/#/settings/team`);
    await page.getByRole('button', { name: 'Add a team member' }).click();
    await sheetReady(page);
    await page.getByLabel('First name').fill('Amy');
    await page.getByLabel('Email').fill(AMY.email);
    // Keep the password path tested: Reception defaults to a one-tap link now (CONTRACT §2.2).
    await page.getByRole('dialog', { name: 'Add a team member' }).getByLabel('Password', { exact: true }).check({ force: true });
    await page.getByRole('button', { name: 'Make invite link' }).click();
    if (await page.getByRole('dialog', { name: "Check it's you" }).isVisible().catch(() => false) || await page.getByRole('dialog', { name: "Check it's you" }).waitFor({ timeout: 3000 }).then(() => true).catch(() => false)) {
      await page.getByLabel('Password or 6-digit code').fill(await freshCode());
      await page.getByRole('button', { name: 'Carry on' }).click();
    }
    await page.getByText('Invite link for Amy').waitFor();
    url = (await page.locator('.linkbox .grow').textContent()).trim();
    check('POST /api/users (re-auth) → invite link shown once', /\/invite\/[A-Za-z0-9_-]+$/.test(url), url.replace(/[A-Za-z0-9_-]{20,}$/, '…'));
    await page.waitForTimeout(300);
    await shot(page, 'real-12-settings-invite-1280');
  });

  // ------------------------------------------------------------ Amy sets her password on the phone and works on Today
  if (url) {
    const amy = await newCtx({ width: 390, height: 844 });
    await step('Amy invite + Today on the phone', amy.page, async () => {
      await amy.page.goto(url.replace(/^https?:\/\/[^/]+/, BASE));
      await amy.page.getByRole('heading', { name: 'Set your password' }).waitFor();
      await amy.page.getByLabel('New password').fill('password1234');
      await amy.page.getByRole('button', { name: 'Save and sign in' }).click();
      await amy.page.locator('.err').first().waitFor();
      check('a common password is refused (422 weak_password, server copy)', true, (await amy.page.locator('.err').first().textContent()).trim());
      await amy.page.getByLabel('New password').fill(AMY.password);
      await amy.page.getByRole('button', { name: 'Save and sign in' }).click();
      await amy.page.getByText('Before you start: our house rules').waitFor();
      await shot(amy.page, 'real-13-house-rules-390');
      await amy.page.getByRole('button', { name: "I've read these" }).click();
      await amy.page.locator('.ds-calls').waitFor();
      await amy.page.waitForTimeout(1500);
      await shot(amy.page, 'real-14-calls-390');
      check('reception lands on Calls', !(await amy.page.getByRole('heading', { name: 'Something went wrong' }).count()));
      await amy.page.goto(`${BASE}/#/settings/account`);
      await amy.page.getByRole('heading', { name: 'Change password' }).waitFor();
      check('reception sees My account only', (await amy.page.locator('.tabs').count()) === 0);
      await amy.page.goto(`${BASE}/#/audit`);
      await amy.page.getByText('Owner only').waitFor();
      check('reception: audit log is owner only', true);
    });
    await amy.ctx.close();
  }

  // ------------------------------------------------------------ no-password device links (CONTRACT §2.2, owner 16 Nov)
  const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
  const reauthIfAsked = async () => {
    if (await page.getByRole('dialog', { name: "Check it's you" }).waitFor({ timeout: 3000 }).then(() => true).catch(() => false)) {
      await page.getByLabel('Password or 6-digit code').fill(await freshCode());
      await page.getByRole('button', { name: 'Carry on' }).click();
    }
  };
  let beaUrl = '';
  await step('owner adds Bea with a one-tap link', page, async () => {
    await page.goto(`${BASE}/#/settings/team`);
    await page.getByRole('button', { name: 'Add a team member' }).click();
    await sheetReady(page);
    await page.getByLabel('First name').fill('Bea');
    await page.getByLabel('Email').fill('bea@example.test');
    check('Add a team member: One-tap link is the default for Reception', await page.getByRole('dialog', { name: 'Add a team member' }).getByLabel('One-tap link').isChecked());
    await page.getByRole('button', { name: 'Make sign-in link' }).click();
    await reauthIfAsked();
    await page.getByText('Sign-in link for Bea').waitFor();
    beaUrl = (await page.locator('.linkbox .grow').textContent()).trim().replace(/^https?:\/\/[^/]+/, BASE);
    check('POST /api/users {sign_in_method: link} → a one-tap /invite/ link', /\/invite\/[A-Za-z0-9_-]+$/.test(beaUrl));
    await shot(page, 'real-12b-settings-device-link-1280');
  });
  if (beaUrl) {
    const bea = await newCtx({ width: 390, height: 844 }, { userAgent: IPHONE, deviceScaleFactor: 2 });
    await step('Bea taps the link on her phone: no password, house rules, Today; never idle-locked', bea.page, async () => {
      await bea.page.goto(beaUrl);
      await bea.page.getByRole('heading', { name: 'Sign in on this device' }).waitFor();
      check('device screen: no password field', (await bea.page.locator('input[type="password"]').count()) === 0);
      await shot(bea.page, 'real-13b-device-link-390');
      await bea.page.getByRole('button', { name: 'Sign in on this device' }).click();
      await bea.page.getByText('Before you start: our house rules').waitFor();
      await bea.page.getByRole('button', { name: "I've read these" }).click();
      await bea.page.locator('.ds-calls').waitFor();
      check('one tap → house rules → Calls', true);
      const future = new Date(Date.now() + 31 * 60000).toISOString();
      await bea.ctx.route(`${BASE}/api/**`, (r) => r.continue({ headers: { ...r.request().headers(), 'x-kd-test-now': future } }));
      await bea.page.goto(`${BASE}/#/people`);
      await bea.page.waitForTimeout(1200);
      check('31 minutes later: no curtain on a link device', (await bea.page.getByText('Locked after 30 minutes').count()) === 0);
      await bea.ctx.unroute(`${BASE}/api/**`);
    });
    await step('the owner is told and signs the phone out from Devices', page, async () => {
      const f = await page.evaluate(async () => (await (await fetch('/api/flags?open=1&kind=new_device')).json()).flags.map((x) => x.text));
      check('the owner gets a new_device flag', f.some((t) => /^Bea signed in on a new device: Safari on iPhone/.test(t)), f.join(' | '));
      await page.goto(`${BASE}/#/settings/team`);
      await page.reload(); // fresh Team data (the hash didn't change)
      await page.getByRole('button', { name: 'Devices (1)' }).click();
      const dev = page.getByRole('dialog', { name: "Bea's devices" });
      await dev.getByText('Safari on iPhone').waitFor();
      await shot(page, 'real-13c-devices-1280');
      await dev.getByRole('button', { name: 'Sign out', exact: true }).click();
      await page.locator('.toast').getByText('Signed out Safari on iPhone').waitFor();
      await dev.getByRole('button', { name: 'Close' }).first().click();
      await bea.page.goto(`${BASE}/#/today`);
      await bea.page.reload();
      await bea.page.getByRole('heading', { name: 'Signed out on this device' }).waitFor();
      check("Bea's next action lands on \"Signed out on this device\"", true);
    });
    await step('the owner opening a second Bea link on his laptop uses nothing up', page, async () => {
      await page.getByRole('button', { name: 'Make sign-in link' }).first().click();
      await reauthIfAsked();
      await page.getByText('Sign-in link for Bea').waitFor();
      const second = (await page.locator('.linkbox .grow').textContent()).trim().replace(/^https?:\/\/[^/]+/, BASE);
      await page.goto(second);
      await page.getByRole('heading', { name: 'Someone is signed in here' }).waitFor();
      check('owner laptop: the refusal card, no sign-in button', (await page.getByRole('button', { name: 'Sign in on this device' }).count()) === 0);
      await page.getByRole('button', { name: 'Carry on' }).click();
      await page.locator('.ds-calls .ds-tabs').waitFor();
      await bea.page.goto(second);
      await bea.page.getByRole('button', { name: 'Sign in on this device' }).click();
      await bea.page.locator('.ds-calls').waitFor();
      check('…and the same link still signs her phone in (the dead cookie is replaced)', true);
    });
    await bea.ctx.close();
  }

  // ------------------------------------------------------------ owner: calling hours (narrow only), audit + verify
  await step('calling hours', page, async () => {
    await page.goto(`${BASE}/#/settings/calling`);
    // V1.2 C2: 24-hour pickers (the shared Pick, no native select) that only offer 08:00–21:00, so a wider window can't be chosen.
    const pickTime = async (label, v) => { await page.getByLabel(label, { exact: true }).click(); await page.getByRole('option', { name: v, exact: true }).click(); };
    await page.getByLabel('Texts until', { exact: true }).waitFor();
    await page.getByLabel('Texts until', { exact: true }).click();
    const last = (await page.getByRole('listbox').getByRole('option').allTextContents()).map((t) => t.trim()).pop();
    await page.keyboard.press('Escape');
    check('widening the window can\'t be chosen (the picker ends at 21:00, 24-hour)', last === '21:00', last);
    await pickTime('Texts until', '20:30');
    await pickTime('Last call-back that can be booked', '20:15');
    await page.getByRole('button', { name: 'Save' }).click();
    await page.locator('.toast').getByText('Texting hours saved').waitFor();
    check('narrowing the window saves', true);
    await shot(page, 'real-15-settings-calling-1280');
  });
  // "Owner 2FA required" (owner, 15 Nov): this install never finished step 2, so it is still ON (migration 0010);
  // Settings › My account turns it off (re-auth if the window has passed), and the server says so.
  await step('owner 2FA switch', page, async () => {
    await page.goto(`${BASE}/#/settings/account`);
    await page.getByText('Every owner needs the code to sign in.').waitFor();
    await page.getByRole('button', { name: 'Stop asking owners for it' }).click();
    const done = page.getByRole('button', { name: 'Ask every owner for the code' });
    const first = await Promise.race([page.getByRole('dialog', { name: "Check it's you" }).waitFor().then(() => 'reauth'), done.waitFor().then(() => 'done')]);
    if (first === 'reauth') { await page.getByLabel('Password or 6-digit code').fill(await freshCode()); await page.getByRole('button', { name: 'Carry on' }).click(); await done.waitFor(); }
    const s = await page.evaluate(async () => (await (await fetch('/api/settings', { headers: { Accept: 'application/json' } })).json()).settings.owner_2fa_required);
    check('Settings › My account: "owner 2FA required" turned off through PATCH /api/settings (re-auth), read back from the server', s === false && await page.locator('.card .row-wrap').getByText('For now an owner without the code signs in with just the password.').isVisible());
    await shot(page, 'real-15a-settings-owner-code-1280');
  });
  await step('meta connection', page, async () => {
    await page.goto(`${BASE}/#/settings/meta`);
    await page.getByRole('heading', { name: 'Keys' }).waitFor();
    const lights = await page.locator('ul[aria-label="Lights"] li').allTextContents();
    check('Settings › Meta connection renders from GET /api/meta/status: every light Not set up / Off / Coming later, the switches off',
      lights.length === 8 && lights.slice(1).every((t) => /Not set up|Off|Coming later/.test(t)) && await page.getByRole('group', { name: 'Share lead quality with Meta' }).getByLabel('Off').isChecked(), lights.map((t) => t.slice(0, 30)).join(' | '));
    await page.getByLabel('App secret', { exact: true }).fill('not-an-app-secret-at-all');
    await page.locator('.stack-sm').filter({ has: page.getByLabel('App secret', { exact: true }) }).getByRole('button', { name: 'Save' }).click();
    const refused = page.locator('.toast').getByText(/32 letters and numbers/);
    const first = await Promise.race([page.getByRole('dialog', { name: "Check it's you" }).waitFor().then(() => 'reauth'), refused.waitFor().then(() => 'refused')]);
    if (first === 'reauth') { await page.getByLabel('Password or 6-digit code').fill(await freshCode()); await page.getByRole('button', { name: 'Carry on' }).click(); await refused.waitFor(); }
    check('a malformed app secret is refused by the server, nothing saved', true);
    await shot(page, 'real-15b-settings-meta-1280');
  });
  await step('audit', page, async () => {
    await page.goto(`${BASE}/#/audit`);
    await page.locator('table.dt tbody tr').first().waitFor();
    const rows = await page.locator('table.dt tbody tr').count();
    await page.getByRole('button', { name: 'Verify the chain' }).click();
    await page.getByText(/Chain checked/).waitFor();
    check('audit viewer lists entries and the chain verifies', rows > 3, `${rows} rows`);
    const auditText = await page.locator('table.dt').textContent();
    check('audit shows the house-rules ack, 2FA and the Stop', /rules_ack/.test(auditText) && /totp_enable/.test(auditText) && /stop/i.test(auditText));
    await shot(page, 'real-16-audit-1280');
  });

  // ------------------------------------------------------------ idle curtain (31 minutes later, test env time travel)
  // The owner's own password session is never idle-locked (c80fc08, 7 Dec: Hamza runs Claude on his laptop); staff keep
  // the 30-minute curtain (PHP: test_96, test_99_hardening). Here: 31 minutes on, the owner's page simply carries on.
  await step('idle: the owner is never curtained', page, async () => {
    const future = new Date(Date.now() + 31 * 60000).toISOString();
    await ctx.route(`${BASE}/api/**`, (r) => r.continue({ headers: { ...r.request().headers(), 'x-kd-test-now': future } }));
    try {
      await page.goto(`${BASE}/#/settings/team`);
      await page.locator('table.dt').waitFor();
      check('after 31 minutes idle the owner still sees the page (no curtain, the request is answered)', await page.getByText('owner@example.test').isVisible()
        && (await page.getByText('Locked after 30 minutes. Enter your password to carry on.').count()) === 0);
    } finally {
      await ctx.unroute(`${BASE}/api/**`);
    }
  });

  // ------------------------------------------------------------ export and erase one person (B7, CONTRACT §9.30–9.32)
  await step('export and erase one person', page, async () => {
    const WHO = 'Testy Erasable';
    await page.goto(`${BASE}/#/people`);
    await page.locator('.topbar').getByRole('button', { name: 'Add someone' }).click();
    await sheetReady(page);
    await page.getByLabel('Full name').fill(WHO);
    await page.getByLabel('Mobile').fill('07700 900113');
    await page.getByLabel('Postcode').fill('KY1 1AA');
    await page.getByText('They asked to join the waiting list').click();
    await page.getByRole('button', { name: 'Add to the list' }).click();
    await page.getByRole('heading', { name: new RegExp(WHO) }).waitFor({ timeout: 8000 });
    const answers = ['EXPORT', 'She asked by email (test)'];
    let alertText = '';
    const onDialog = (d) => { if (d.type() === 'prompt') void d.accept(answers.shift() ?? ''); else { alertText = d.message(); void d.accept(); } };
    page.on('dialog', onDialog);
    try {
      const dl = page.waitForEvent('download', { timeout: 20000 });
      dl.catch(() => {}); // a failure before the click is reported by step(), never as an unhandled rejection
      await page.getByRole('button', { name: 'Export or erase' }).click();
      await reauthIfAsked();
      const data = JSON.parse(readFileSync(await (await dl).path(), 'utf8'));
      check('B7: the owner exports one person (re-auth): a file with everything, decrypted', data.contact?.name === WHO && data.contact?.phone === '+447700900113' && Array.isArray(data.history), JSON.stringify(data).slice(0, 120));
      answers.push(WHO);
      await page.getByRole('button', { name: 'Export or erase' }).click();
      await reauthIfAsked();
      await page.waitForURL(/#\/people/, { timeout: 8000 });
      check('B7: Erase with the name typed: the owner gets the checklist and the person is gone', alertText.startsWith('Erased.'), alertText.slice(0, 80));
      const gone = await page.evaluate(async (q) => (await fetch('/api/search', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': (await (await fetch('/api/me')).json()).session.csrf }, body: JSON.stringify({ q }) })).json(), '900113');
      check('B7: an erased person is never found again', Array.isArray(gone.rows) && gone.rows.length === 0, JSON.stringify(gone).slice(0, 100));
    } finally {
      page.off('dialog', onDialog);
    }
  });

  // ------------------------------------------------------------ sign out
  await step('sign out', page, async () => {
    await page.getByRole('button', { name: /menu with Settings and Sign out/ }).first().click();
    await page.getByRole('dialog').getByRole('button', { name: 'Sign out', exact: true }).click();
    await page.waitForURL(/\/login$/);
    const me = await page.evaluate(async () => (await fetch('/api/me')).status);
    check('sign-out: back to /login and the session is gone', me === 401, `GET /api/me → ${me}`);
  });
  await ctx.close();
} catch (e) {
  failed++;
  results.push(`FAIL  exception: ${e.message.split('\n')[0]}`);
  console.error(e);
  if (lastPage) await lastPage.screenshot({ path: join(SHOTS, '_failure-real.png') }).catch(() => {});
} finally {
  check('no console errors under the real CSP', consoleErrors.length === 0, consoleErrors.slice(0, 4).join(' || '));
  check('no request left 127.0.0.1', outbound.length === 0, outbound.slice(0, 4).join(', '));
  if (bad.length) console.log('4xx/5xx seen:\n  ' + bad.join('\n  '));
  await browser.close();
  php.kill();
  try { execFileSync('mariadb', [`-u${DB.user}`, `-p${DB.pass}`, `-h${DB.host}`, `-P${DB.port}`, '-e', `DROP DATABASE IF EXISTS ${DB.name};`]); } catch { /* fine */ }
  rmSync(root, { recursive: true, force: true });
  console.log(results.join('\n'));
  console.log(`\n${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
}
