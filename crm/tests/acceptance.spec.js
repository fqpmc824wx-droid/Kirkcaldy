#!/usr/bin/env node
// Monday acceptance check (DESIGN.md §14.1), end to end, on the REAL server layout.
//
//   cd crm/web && npm run build        (once; the run refuses a missing dist/)
//   node crm/tests/acceptance.spec.js  (about 6 minutes; needs the local MariaDB user kd_test, see api/README.md)
//
// What it does:
//   1. Stages the Hostinger layout (web/scripts/stage.mjs) into a temp dir:
//        <tmp>/team/public_html (built front end + api/index.php + d/ + install/ + .htaccess)
//        <tmp>/team/app  <tmp>/team/config  <tmp>/team/storage        (next to public_html)
//      and serves it with php -S + crm/tests/router.php, which mirrors .htaccess. No KD_CONFIG_DIR/KD_APP_DIR
//      overrides: the front controllers find ../app and ../config exactly as on Hostinger.
//   2. Runs the web installer (step 1 + the owner's 2FA step 2; Claude's token is shown once), then a
//      synthetic import of 30 households through POST /api/v1/import as Claude (crm/tests/lib/synthetic.js).
//   3. Drives the §14.1 acceptance items with Playwright at 1280px (laptop) and 390px (clinic mobile), plus
//      call-back, search, Board, Overview, the Claude outbox round trip, the heartbeats and the audit log.
//
// Time: the server clock is moved with X-KD-Test-Now (test env only, CONTRACT §1) on every API request,
// so the run is the same whenever it runs: Claude imports on Sunday 15 Nov 17:00, the team works on
// Monday 16 Nov from 08:20. The cron runs use KD_TEST_NOW (app/cron.php, test env only).
//
// Rules kept: synthetic data only; every request that isn't to 127.0.0.1 is aborted and reported (tel:,
// wa.me, mailto: never reach anything); no text leaves (Claude's Dentally side is played by the script); nothing is committed.
// Screenshots: crm/screenshots/ (390px and 1280px). Output: PASS/FAIL per check and per acceptance item.
'use strict';

const { spawn, execFileSync } = require('node:child_process');
const { createHmac, randomBytes } = require('node:crypto');
const { mkdirSync, mkdtempSync, rmSync, existsSync, readFileSync, readdirSync, writeFileSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const { build: buildImport, ROLE } = require('./lib/synthetic');
const HH = buildImport();
/** role → "First Last" of the synthetic household. */
const NAME = Object.fromEntries(Object.entries(ROLE).map(([k, i]) => [k, HH[i - 1].name]));
const FIRSTN = (role) => NAME[role].split(' ')[0];

const { chromium } = (() => { try { return require('playwright'); } catch { return require('/opt/node22/lib/node_modules/playwright'); } })();

const CRM = join(__dirname, '..');
const WEB = join(CRM, 'web');
const SHOTS = join(CRM, 'screenshots');
const PORT = Number(process.env.KD_ACCEPT_PORT || 8095);
const BASE = `http://127.0.0.1:${PORT}`;
const DB = { host: process.env.KD_TEST_DB_HOST || '127.0.0.1', port: process.env.KD_TEST_DB_PORT || '3306', user: process.env.KD_TEST_DB_USER || 'kd_test', pass: process.env.KD_TEST_DB_PASS || 'kd_test_pw', name: (process.env.KD_TEST_DB_PREFIX || 'kd_test_') + 'acceptance' };
const OWNER = { name: 'Hamza', email: 'hamza@example.test', password: 'tolbooth-lighthouse-kettle-29' };
const AMY = { name: 'Amy', email: 'amy@example.test', password: 'harbour-lantern-oats-71' };
mkdirSync(SHOTS, { recursive: true });

// ------------------------------------------------------------------ results
const results = [];
const items = {}; // acceptance item → { pass, notes[] }
let failed = 0;
let current = null;
function check(name, cond, extra = '') {
  results.push(`${cond ? 'PASS' : 'FAIL'}  ${current ? `[${current}] ` : ''}${name}${extra ? ` (${String(extra).slice(0, 220)})` : ''}`);
  if (!cond) failed++;
  if (current) { items[current] ??= { pass: true, n: 0 }; items[current].n++; if (!cond) items[current].pass = false; }
  return !!cond;
}
const ITEM_NAMES = {
  setup: 'Set-up: staged layout, installer (owner 2FA), synthetic import of 30 households via Claude',
  A1: '§14.1 #1 Amy logs in on the laptop and on the clinic mobile (both roles; owner with TOTP)',
  A2: '§14.1 #2 Ring next opens a person; Hamza\'s screen shows "Amy is on this call"',
  A3: '§14.1 #3 Each outcome moves the person as §5.1.4 says, and Undo reverses it',
  A4: '§14.1 #4 Got details refuses 31/02/1990, 120884 → "Sunday 12 August 1984 · age 42", with family',
  A5: '§14.1 #5 Stop removes the buttons; Hamza can undo it, Amy can\'t',
  A6: '§14.1 #6 Window narrowed to 08:31: at 08:32 the Call button reads "Calls open at 08:00"',
  A7: '§14.1 #7 Claude\'s 09:05 run reads the change feed and claims nothing it shouldn\'t (outbox round trip)',
  A8: '§14.1 #8 The audit log shows all of the above',
  callback: 'Call-back booked (phone outcome sheet) and shown in Today / T1 in the queue',
  search: 'Search: 4+ digits in any format, name, postcode',
  board: 'Board: 7 lanes, done lanes folded, guarded drop',
  overview: 'Overview v0 tiles, Needs you, Team today, Claude line',
  heartbeat: 'Heartbeats: lock renew every 30 s; Claude run heartbeat ok → late (cron) → back',
  lock: 'Lock: 10-minute dial lock, Finish these safety net, owner lock-break',
  messages: 'WhatsApp from an approved template (wa.me) with "Sent?", the house wording rule on every template and script line',
  texts: 'Staff text through the Dentally outbox: queued on the person page, claimed and completed by Claude with the Dentally SMS id; blocked in plain English',
  meta: 'Meta link (fake Graph server): a signed leadgen webhook → a person in the minute cron; Claude\'s sheet row with the same lead id → no duplicate, no second opener; lead quality to Meta carries only the lead id and the stage',
  security: 'Layout and headers: denies, CSP, no-store, no CSRF/Origin failures, nothing leaves 127.0.0.1',
};

// ------------------------------------------------------------------ the virtual server clock
let vBase = Date.parse('2026-11-15T17:00:00.000Z');
let rBase = Date.now();
const vnow = () => new Date(vBase + (Date.now() - rBase));
function setV(isoStr) { vBase = Date.parse(isoStr); rBase = Date.now(); }

// ------------------------------------------------------------------ TOTP (RFC 6238, SHA-1, 30 s)
const lastStep = {};
function totpCode(secret, step) {
  const alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const c of secret.replace(/[\s=]/g, '').toUpperCase()) bits += alpha.indexOf(c).toString(2).padStart(5, '0');
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const msg = Buffer.alloc(8);
  msg.writeBigUInt64BE(BigInt(step));
  const h = createHmac('sha1', key).update(msg).digest();
  const o = h[h.length - 1] & 15;
  return String((h.readUInt32BE(o) & 0x7fffffff) % 1000000).padStart(6, '0');
}
/** A code the server will accept now (it refuses a step it has already seen), at the given clock. */
async function freshTotp(secret, at = () => vnow()) {
  for (;;) {
    const now = Math.floor(at().getTime() / 30000);
    const prev = lastStep[secret] ?? -1;
    const step = prev < now ? now : prev + 1 <= now + 1 ? prev + 1 : null;
    if (step !== null) { lastStep[secret] = step; return totpCode(secret, step); }
    await sleep(2000);
  }
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// ------------------------------------------------------------------ server
const tmp = mkdtempSync(join(tmpdir(), 'kd-accept-'));
const STAGED = join(tmp, 'team');
let php = null;
const phpLog = join(tmp, 'php-server.log');

function mariadb(sql) {
  execFileSync('mariadb', [`-u${DB.user}`, `-p${DB.pass}`, `-h${DB.host}`, `-P${DB.port}`, '-e', sql]);
}
/** One value from the test database (read-only checks the API doesn't expose, e.g. lock expiry). */
function sqlVal(q) {
  return execFileSync('mariadb', [`-u${DB.user}`, `-p${DB.pass}`, `-h${DB.host}`, `-P${DB.port}`, '-N', '-B', DB.name, '-e', q]).toString().trim();
}
function cron(job) {
  const out = execFileSync('php', [join(STAGED, 'app', 'cron.php'), job, '--print'], { env: { ...process.env, KD_TEST_NOW: vnow().toISOString() } }).toString();
  return JSON.parse(out.trim() || '{}');
}

// ------------------------------------------------------------------ HTTP clients (node side)
/** A staff session from node (setup and server-side checks): cookie jar, CSRF, Origin, virtual clock. */
function staffClient() {
  let cookie = '';
  let csrf = '';
  const keep = (res) => {
    for (const c of res.headers.getSetCookie?.() || []) {
      const [kv] = c.split(';');
      const [k, v] = kv.split('=');
      if (k === 'kd_dev') cookie = v ? `kd_dev=${v}` : '';
    }
  };
  const call = async (method, path, body, extra = {}) => {
    const headers = { Accept: 'application/json', 'X-KD-Test-Now': vnow().toISOString(), Origin: BASE, ...extra };
    if (cookie) headers.Cookie = cookie;
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (csrf && method !== 'GET') headers['X-CSRF-Token'] = csrf;
    const res = await fetch(BASE + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body), redirect: 'manual' });
    keep(res);
    const text = await res.text();
    let json = null;
    try { json = text ? JSON.parse(text) : null; } catch { json = null; }
    if (res.status >= 400) bad.push(`[node] ${res.status} ${method} ${path} ${text.slice(0, 160)}`);
    if (json && json.csrf) csrf = json.csrf;
    if (json && json.session && json.session.csrf) csrf = json.session.csrf;
    return { status: res.status, json, headers: res.headers };
  };
  return {
    call,
    get: (p) => call('GET', p),
    post: (p, b = {}) => call('POST', p, b),
    put: (p, b) => call('PUT', p, b),
    patch: (p, b) => call('PATCH', p, b),
    async login(email, password, secret) {
      let r = await call('POST', '/api/auth/login', { email, password });
      if (r.json?.state === 'mfa_pending') r = await call('POST', '/api/auth/totp', { code: await freshTotp(secret) });
      return r;
    },
  };
}
let claudeToken = '';
let idem = 0;
async function claude(method, path, body) {
  const headers = { Accept: 'application/json', Authorization: `Bearer ${claudeToken}`, 'X-KD-Test-Now': vnow().toISOString() };
  if (body !== undefined) { headers['Content-Type'] = 'application/json'; headers['Idempotency-Key'] = `accept:${Date.now()}:${++idem}`; }
  const res = await fetch(BASE + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
  const text = await res.text();
  let json = null;
  try { json = text ? JSON.parse(text) : null; } catch { json = null; }
  return { status: res.status, json };
}

// ------------------------------------------------------------------ browser
let browser = null;
const outbound = [];
const consoleErrors = [];
const bad = [];
const csrfFailures = [];
const apiLog = [];
const pages = [];
async function newCtx(viewport, label) {
  const phone = viewport.width < 600;
  const ctx = await browser.newContext({ viewport, deviceScaleFactor: phone ? 2 : 1, isMobile: phone, hasTouch: phone, serviceWorkers: 'block', locale: 'en-GB', timezoneId: 'Europe/London' });
  await ctx.route('**/*', (r) => {
    const req = r.request();
    const u = req.url();
    if (!u.startsWith(BASE)) { outbound.push(u); return r.abort(); }
    if (u.startsWith(`${BASE}/api/`)) {
      apiLog.push({ who: label, method: req.method(), path: new URL(u).pathname, bg: !!req.headers()['x-kd-background'], at: Date.now() });
      return r.continue({ headers: { ...req.headers(), 'x-kd-test-now': vnow().toISOString() } });
    }
    return r.continue();
  });
  // Toast lifetimes (they must leave after their 5 s / 10 s), recorded in the page for the end-of-run check.
  await ctx.addInitScript(() => {
    window.__toastLog = [];
    const seen = new Map();
    new MutationObserver(() => {
      const now = Date.now();
      const cur = new Set(document.querySelectorAll('.toast'));
      for (const el of cur) if (!seen.has(el)) seen.set(el, { text: (el.textContent || '').slice(0, 60), at: now });
      for (const [el, v] of seen) if (!cur.has(el)) { window.__toastLog.push({ text: v.text, ms: now - v.at }); seen.delete(el); }
    }).observe(document, { childList: true, subtree: true });
    window.__toastOpen = () => [...seen.values()].map((v) => ({ text: v.text, ms: Date.now() - v.at }));
  });
  const page = await ctx.newPage();
  pages.push({ page, label });
  // wa.me opens in a new tab: its request is aborted by the route above (never reaches WhatsApp); close the tab.
  ctx.on('page', (p) => { if (p !== page) setTimeout(() => p.close().catch(() => {}), 300); });
  page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource: the server responded with a status of (40[01349]|409|422|501)/.test(m.text())) consoleErrors.push(`[${label}] ${m.text()}`); });
  page.on('pageerror', (e) => consoleErrors.push(`[${label}] pageerror ${e.message}`));
  page.on('response', async (r) => {
    const st = r.status();
    if (st === 400 || st >= 500 || st === 403) {
      let b = '';
      try { b = (await r.text()).slice(0, 220); } catch { /* */ }
      if (/csrf_failed|origin_failed/.test(b)) csrfFailures.push(`${label} ${r.request().method()} ${new URL(r.url()).pathname}`);
      bad.push(`[${label}] ${st} ${r.request().method()} ${new URL(r.url()).pathname} ${b}`);
    }
  });
  return { ctx, page, label };
}
/** Screenshot after sheets and toasts have finished their 150 ms entrance. */
const shot = async (page, name) => { await page.waitForTimeout(350); await page.screenshot({ path: join(SHOTS, `${name}.png`) }).catch(() => {}); };
const settle = (page, ms = 400) => page.waitForTimeout(ms);

/** One named step: a failure is recorded (with a screenshot) and the run carries on. */
async function step(name, page, fn) {
  try { await fn(); }
  catch (e) {
    check(`${name}: threw`, false, e.message.split('\n')[0]);
    if (page) await page.screenshot({ path: join(SHOTS, `_fail-${name.replace(/[^a-z0-9]+/gi, '-').slice(0, 50)}.png`) }).catch(() => {});
  }
}

async function signIn(page, who, secret) {
  await page.goto(`${BASE}/login`);
  await page.getByLabel('Email').fill(who.email);
  await page.getByLabel('Password', { exact: true }).fill(who.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  if (secret) {
    const code = page.getByLabel('Enter the 6-digit code from your authenticator app');
    await code.waitFor();
    await code.fill(await freshTotp(secret));
    await page.getByRole('button', { name: 'Continue' }).click();
  }
}
/** A password, a code, or a function giving one (asked only if the dialog shows: each 6-digit code works once). */
async function reauthIfAsked(page, secretOrPassword) {
  const dlg = page.getByRole('dialog', { name: "Check it's you" });
  if (await dlg.waitFor({ timeout: 3000 }).then(() => true).catch(() => false)) {
    await page.getByLabel('Password or 6-digit code').fill(typeof secretOrPassword === 'function' ? await secretOrPassword() : secretOrPassword);
    await page.getByRole('button', { name: 'Carry on' }).click();
    return true;
  }
  return false;
}
/** After a jump of more than 30 virtual minutes the idle lock is on: unlock the way staff would. */
async function unlockCurtain(page, password) {
  const c = page.getByText('Locked after 30 minutes. Enter your password to carry on.');
  if (await c.waitFor({ timeout: 1500 }).then(() => true).catch(() => false)) {
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Unlock' }).click();
    await c.waitFor({ state: 'detached', timeout: 8000 }).catch(() => {});
    return true;
  }
  return false;
}
/** Navigates (reloading when only the hash would change, so the screen asks the server again) and clears an idle curtain. */
async function visit(page, path, password) {
  const url = `${BASE}/#${path}`;
  if (page.url() === url) await page.reload(); else await page.goto(url);
  if (password) await unlockCurtain(page, password);
}
/** The visible toast region's text. */
const toasts = async (page) => ((await page.locator('.toasts').textContent().catch(() => '')) || '').trim();

// ==================================================================================================
(async () => {
  const ids = {};       // role → lead public id
  let ownerSecret = '';
  let owner = null;     // node staff client (owner)
  let amyApi = null;    // node staff client (Amy)
  let hz = null;        // Hamza's laptop (browser)
  let amy = null;       // Amy's laptop
  let mob = null;       // the clinic mobile (Amy)
  /** After a virtual jump, the node sessions unlock themselves the way staff would (idle lock after 30 min). */
  const wakeApis = async () => {
    if (owner) await owner.post('/api/auth/unlock', { password: OWNER.password });
    if (amyApi) await amyApi.post('/api/auth/unlock', { password: AMY.password });
  };
  const leadOf = async (role) => {
    const r = await owner.get(`/api/leads/${ids[role]}`);
    if (r.status !== 200) throw new Error(`GET /api/leads/${role} → ${r.status} ${r.json?.code || ''}`);
    return r.json;
  };
  const snap = (d) => d && ({
    stage: d.lead.stage, next: d.lead.next_step ? `${d.lead.next_step.type}@${d.lead.next_step.at}` : null,
    tries: JSON.stringify([d.lead.attempts.total, d.lead.attempts.today, d.lead.attempts.since_reached, d.lead.attempts.voicemail_left_at, d.lead.attempts.reached_at]),
    phone_status: d.lead.phone_status, tags: d.lead.tags.map((t) => t.key).sort().join(','),
    stop: JSON.stringify(d.lead.stop), will: d.lead.claude.will.map((w) => w.action + ':' + w.template_key).join(','),
    flags: d.flags.filter((f) => !f.resolved_at).map((f) => f.kind).sort().join(','), lost: d.lead.lost ? d.lead.lost.reason : null,
    preferred: d.lead.preferred_channel, persons: d.persons.length, last_contact: d.lead.contact.last_at,
  });

  try {
    // ============================================================ SET-UP
    current = 'setup';
    if (!existsSync(join(WEB, 'dist', 'index.html'))) throw new Error('Build the front end first: cd crm/web && npm run build');
    execFileSync('node', [join(WEB, 'scripts', 'stage.mjs'), STAGED], { stdio: 'pipe' });
    check('staged layout: public_html + app + config + storage side by side, no secret.php shipped',
      ['public_html', 'app', 'config', 'storage'].every((d) => existsSync(join(STAGED, d))) && existsSync(join(STAGED, 'public_html', 'api', 'index.php')) && existsSync(join(STAGED, 'public_html', 'index.html')) && !existsSync(join(STAGED, 'config', 'secret.php')));
    mariadb(`DROP DATABASE IF EXISTS ${DB.name}; CREATE DATABASE ${DB.name} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`);
    // OPcache stays on, as on the host, but rechecks file times on every request: the Meta step rewrites
    // config/secret.php mid-run and a 2-second revalidate window made that step flaky.
    php = spawn('php', ['-d', 'opcache.revalidate_freq=0', '-S', `127.0.0.1:${PORT}`, '-t', join(STAGED, 'public_html'), join(__dirname, 'router.php')], {
      env: { ...process.env, KD_INSTALL_ENV: 'test', KD_CONFIG_DIR: '', KD_STORAGE_DIR: '', KD_APP_DIR: '' }, stdio: ['ignore', 'ignore', require('node:fs').openSync(phpLog, 'a')],
    });
    for (let i = 0; i < 50; i++) { try { if ((await fetch(`${BASE}/api/health`)).ok) break; } catch { /* starting */ } await sleep(100); }

    // Layout and header checks through the .htaccess-mirroring router.
    current = 'security';
    {
      const probes = [['/.htaccess', 403], ['/.user.ini', 403], ['/app/bootstrap.php', 403], ['/config/secret.php', 403], ['/api/.htaccess', 403],
        ['/assets/', 403], ['/robots.txt', 200], ['/manifest.webmanifest', 200], ['/login', 200], ['/invite/abcDEF123', 200], ['/h', 404]]; // /h (never built) removed, V1.2 C9
      const got = [];
      for (const [p, want] of probes) { const r = await fetch(BASE + p); got.push(`${p}=${r.status}`); if (r.status !== want) check(`${p} answers ${want}`, false, r.status); }
      check('router mirrors .htaccess: dotfiles, PHP, code dirs and directory listings denied; SPA path routes served', true, got.join(' '));
      const idx = await fetch(`${BASE}/`);
      const csp = idx.headers.get('content-security-policy') || '';
      check('index.html: page CSP (script-src/style-src self), no-cache', csp.includes("script-src 'self'") && csp.includes("style-src 'self'") && /no-cache/.test(idx.headers.get('cache-control') || ''));
      const h = await fetch(`${BASE}/api/health`);
      check('API: JSON-only CSP and Cache-Control: no-store', (h.headers.get('content-security-policy') || '').startsWith("default-src 'none'") && h.headers.get('cache-control') === 'no-store');
      const js = readdirSync(join(STAGED, 'public_html', 'assets')).find((f) => f.endsWith('.js'));
      const a = await fetch(`${BASE}/assets/${js}`);
      check('hashed assets are immutable and served as JavaScript', /immutable/.test(a.headers.get('cache-control') || '') && /javascript/.test(a.headers.get('content-type') || ''));
    }

    current = 'setup';
    // Installer step 1 (real clock: the installer has no time travel) → step 2 (owner 2FA) → Claude's token once.
    {
      const jar = new Map();
      const keep = (res) => { for (const c of res.headers.getSetCookie?.() || []) { const [kv] = c.split(';'); const i = kv.indexOf('='); jar.set(kv.slice(0, i), kv.slice(i + 1)); } };
      const cookie = () => [...jar].filter(([, v]) => v !== '').map(([k, v]) => `${k}=${v}`).join('; ');
      const form = { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'text/html', Origin: BASE };
      const r1 = await fetch(`${BASE}/install/`, { headers: { Accept: 'text/html' } });
      keep(r1);
      const html = await r1.text();
      check('installer env checks all green (PHP, pdo_mysql, sodium, config writable next to public_html)', !html.includes('class="bad"'), (html.match(/<li class="bad">[^<]+/g) || []).join(' '));
      const token = html.match(/name="form_token" value="([^"]+)"/)?.[1];
      const body = new URLSearchParams({ action: 'setup', form_token: token, db_host: DB.host, db_port: DB.port, db_name: DB.name, db_user: DB.user, db_pass: DB.pass, app_url: BASE, owner_name: OWNER.name, owner_email: OWNER.email, owner_password: OWNER.password, owner_password2: OWNER.password });
      const r2 = await fetch(`${BASE}/install/`, { method: 'POST', body, redirect: 'manual', headers: { ...form, Cookie: cookie() } });
      keep(r2);
      check('installer step 1: secret.php written in ../config, migrations, owner, Practice Patient', r2.status === 303 && existsSync(join(STAGED, 'config', 'secret.php')), `status ${r2.status}`);
      const r3 = await fetch(`${BASE}/install/?step=2`, { headers: { Accept: 'text/html', Cookie: cookie() } });
      keep(r3);
      const h3 = await r3.text();
      ownerSecret = (h3.match(/Type this key instead: <code>([^<]+)<\/code>/)?.[1] || '').replace(/\s+/g, '');
      const t3 = h3.match(/name="form_token" value="([^"]+)"/)?.[1];
      check('installer step 2 shows the QR (drawn by our server) and the key', /data:image\/svg\+xml/.test(h3) && ownerSecret.length >= 16);
      check('installer step 2 also offers "Skip for now" (owner, 15 Nov: 2FA can be done later)', h3.includes('Skip for now') && h3.includes('value="skip_totp"'));
      const realNow = () => new Date();
      const r4 = await fetch(`${BASE}/install/`, { method: 'POST', body: new URLSearchParams({ action: 'totp', form_token: t3, code: await freshTotp(ownerSecret, realNow) }), headers: { ...form, Cookie: cookie() } });
      const h4 = await r4.text();
      claudeToken = h4.match(/<code class="token">([^<]+)<\/code>/)?.[1] || '';
      check('installer step 2: 2FA on, Claude\'s token shown once, installer locked', /^kd_/.test(claudeToken) && h4.includes('installer is now locked'), claudeToken ? '' : (h4.match(/class="error">[^<]+/) || [h4.slice(0, 200)])[0]);
      const again = await fetch(`${BASE}/install/`);
      check('installer refuses a second run', again.status === 403);
      const mode = (execFileSync('stat', ['-c', '%a', join(STAGED, 'config', 'secret.php')]).toString().trim());
      check('config/secret.php is chmod 600', mode === '600', mode);
      // The installer checks the code on the wall clock (it ignores test time). Forget that step, on the server and
      // here, so the virtual Sunday's codes aren't refused as replays once the wall clock is past Sun 15 Nov 17:00
      // (the same reset test_20_auth.php does). Test data only.
      mariadb(`UPDATE ${DB.name}.\`user\` SET totp_last_step = NULL WHERE role = 'owner'`);
      delete lastStep[ownerSecret];
    }

    // ------------------------------------------------------------ Sunday 17:00: Claude imports
    setV('2026-11-15T17:00:00.000Z');
    let run = await claude('POST', '/api/v1/runs', {});
    check('Claude run starts (heartbeat) over the token', run.status === 200 && !!run.json?.run_id, `${run.status}`);
    const households = HH;
    const persons = households.reduce((n, h) => n + Math.max(h.persons.length, h.form_people || 1), 0);
    const dry = await claude('POST', '/api/v1/import', { leads: households, dry_run: true });
    check('import dry run: 30 households would be created, nothing written', dry.status === 200 && dry.json?.dry_run === true && dry.json.results.filter((r) => r.result === 'created').length === 30, JSON.stringify(dry.json?.results?.find((r) => r.result !== 'created') || dry.json).slice(0, 200));
    const imp = await claude('POST', '/api/v1/import', { leads: households });
    const created = imp.json?.results?.filter((r) => r.result === 'created') || [];
    check(`import: 30 households (${persons} people on the forms) created as Claude`, imp.status === 200 && created.length === 30, `${imp.status} ${JSON.stringify(imp.json).slice(0, 200)}`);
    const warn = (imp.json?.results || []).flatMap((r) => r.warnings || []);
    check('import: no warnings on clean synthetic data', warn.length === 0, warn.join(','));
    for (const [role, i] of Object.entries(ROLE)) ids[role] = imp.json.results[i - 1].id;
    const rerun = await claude('POST', '/api/v1/import', { leads: households });
    check('import re-run is safe: every row skipped as already imported', rerun.json?.results?.every((r) => r.result === 'skipped' && r.warnings.includes('already_imported')));
    const ob1 = await claude('POST', '/api/v1/outbox/claim', { limit: 100, actions: ['send_email', 'send_text'] });
    check('"She already got the opener": the import queued no first email and no text', ob1.status === 200 && ob1.json.items.length === 0, JSON.stringify(ob1.json).slice(0, 200));
    const fin = await claude('POST', `/api/v1/runs/${run.json.run_id}/finish`, { counts: { imported: 30 }, errors: [], next_expected_at: '2026-11-15T18:00:00.000Z' });
    check('Claude run finishes', fin.status === 200 && fin.json?.run?.status === 'ok', JSON.stringify(fin.json).slice(0, 120));

    // ------------------------------------------------------------ Sunday 18:00: Hamza signs in, makes Amy's invite link
    setV('2026-11-15T18:00:00.000Z');
    browser = await chromium.launch();
    hz = await newCtx({ width: 1280, height: 860 }, 'hamza-laptop');
    let inviteUrl = '';
    current = 'A1';
    await step('owner sign-in Sunday', hz.page, async () => {
      await signIn(hz.page, OWNER, ownerSecret);
      await hz.page.getByText('Before you start: our house rules').waitFor();
      await shot(hz.page, 'a01-house-rules-1280');
      await hz.page.getByRole('button', { name: "I've read these" }).click();
      await hz.page.locator('.tiles').first().waitFor({ timeout: 10000 });
      check('owner: password + TOTP code (mfa_pending → active) → house rules → Overview', true);
    });
    await step('invite link', hz.page, async () => {
      await hz.page.goto(`${BASE}/#/settings/team`);
      await hz.page.getByRole('button', { name: 'Add a team member' }).click();
      // The sheet moves focus to First name on a 20 ms timer: wait for it, so it can't land mid-fill.
      await hz.page.waitForFunction(() => document.activeElement?.id === 'u-name');
      await hz.page.getByLabel('First name').fill(AMY.name);
      await hz.page.getByLabel('Email').fill(AMY.email);
      // Reception defaults to a one-tap link since 16 Nov (CONTRACT §2.2). Amy keeps a password here, because the
      // rest of this check unlocks her sessions with it; the one-tap path is the next step.
      await hz.page.getByRole('dialog', { name: 'Add a team member' }).getByLabel('Password', { exact: true }).check({ force: true });
      await hz.page.getByRole('button', { name: 'Make invite link' }).click();
      await reauthIfAsked(hz.page, () => freshTotp(ownerSecret)); // the code is on: a password alone never re-auths (B5, V36)
      await hz.page.getByText(`Invite link for ${AMY.name}`).waitFor();
      inviteUrl = (await hz.page.locator('.linkbox .grow').textContent()).trim();
      check('owner makes Amy\'s invite link (re-auth) and sees it once', /\/invite\/[A-Za-z0-9_-]{20,}$/.test(inviteUrl));
      await shot(hz.page, 'a02-invite-link-1280');
    });
    // The go-live path for the caller, IT person and cousin (owner 16 Nov): a one-tap link, no password ever.
    await step('one-tap sign-in link', hz.page, async () => {
      await hz.page.goto(`${BASE}/#/settings/team`);
      await hz.page.getByRole('button', { name: 'Add a team member' }).click();
      await hz.page.waitForFunction(() => document.activeElement?.id === 'u-name');
      await hz.page.getByLabel('First name').fill('Bea');
      await hz.page.getByLabel('Email').fill('bea@example.test');
      await hz.page.getByRole('button', { name: 'Make sign-in link' }).click();
      await reauthIfAsked(hz.page, () => freshTotp(ownerSecret)); // the code is on: a password alone never re-auths (B5, V36)
      await hz.page.getByText('Sign-in link for Bea').waitFor();
      const url = (await hz.page.locator('.linkbox .grow').textContent()).trim().replace(/^https?:\/\/[^/]+/, BASE);
      const bea = await newCtx({ width: 390, height: 844 }, 'bea-phone');
      try {
        await bea.page.goto(url);
        await bea.page.getByRole('heading', { name: 'Sign in on this device' }).waitFor();
        const noPw = (await bea.page.locator('input[type="password"]').count()) === 0;
        await bea.page.getByRole('button', { name: 'Sign in on this device' }).click();
        await bea.page.getByText('Before you start: our house rules').waitFor();
        await bea.page.getByRole('button', { name: "I've read these" }).click();
        await bea.page.locator('.tabbar').waitFor({ timeout: 10000 });
        const me = await bea.page.evaluate(async () => (await (await fetch('/api/me', { headers: { Accept: 'application/json' } })).json()));
        check('one-tap link (staged .htaccess): no password field, one tap → house rules → Today; a device session with Reception permissions only',
          noPw && me.session?.kind === 'device' && me.user?.sign_in_method === 'link' && !me.permissions.includes('audit.view') && !me.permissions.includes('users.manage'));
        await bea.page.goto(url);
        await bea.page.getByRole('heading', { name: /Link not working|Ring next/ }).first().waitFor({ timeout: 5000 }).catch(() => {});
        check('the used link opened again on her phone just opens the app (no bad-link screen)', (await bea.page.getByRole('heading', { name: 'Link not working' }).count()) === 0);
      } finally { await bea.ctx.close(); }
    });
    // Shifts (setup through the API): Amy Mon–Fri 09:00–17:00, Hamza Mon–Thu 18:00–20:00.
    owner = staffClient();
    const ol = await owner.login(OWNER.email, OWNER.password, ownerSecret);
    current = 'setup';
    check('owner API session (node) for set-up and server-side checks', ol.json?.state === 'active', JSON.stringify(ol.json).slice(0, 100));
    check('fresh install records "owner 2FA required" off for now (Settings › My account turns it on)', (await owner.get('/api/settings')).json?.settings?.owner_2fa_required === false);
    const users = (await owner.get('/api/users')).json.users;
    const amyUser = users.find((u) => u.email === AMY.email);
    const hamzaUser = users.find((u) => u.email === OWNER.email);
    await owner.put(`/api/shifts/${amyUser.id}`, { patterns: [1, 2, 3, 4, 5].map((w) => ({ weekday: w, start: '09:00', end: '17:00' })) });
    const sh = await owner.put(`/api/shifts/${hamzaUser.id}`, { patterns: [1, 2, 3, 4].map((w) => ({ weekday: w, start: '18:00', end: '20:00' })) });
    check('rota saved (Amy weekdays 09–17, Hamza Mon–Thu evenings)', sh.status === 200, sh.status);

    // ------------------------------------------------------------ Monday 08:05: Claude's hourly run (heartbeat only)
    setV('2026-11-16T08:05:00.000Z');
    run = await claude('POST', '/api/v1/runs', {});
    const feed0 = await claude('GET', '/api/v1/changes?since=0&limit=500');
    const feedHead0 = feed0.json?.next ?? feed0.json?.head ?? 0;
    await claude('POST', `/api/v1/runs/${run.json.run_id}/finish`, { counts: {}, errors: [], next_expected_at: '2026-11-16T09:05:00.000Z' });

    // ============================================================ #1 Amy logs in on the laptop and on the clinic mobile
    setV('2026-11-16T08:20:00.000Z');
    current = 'A1';
    amy = await newCtx({ width: 1280, height: 860 }, 'amy-laptop');
    await step('Amy sets her password from the invite (laptop)', amy.page, async () => {
      await amy.page.goto(inviteUrl.replace(/^https?:\/\/[^/]+/, BASE));
      await amy.page.getByRole('heading', { name: 'Set your password' }).waitFor();
      await amy.page.getByLabel('New password').fill(AMY.password);
      await amy.page.getByRole('button', { name: 'Save and sign in' }).click();
      await amy.page.getByText('Before you start: our house rules').waitFor();
      await amy.page.getByRole('button', { name: "I've read these" }).click();
      await amy.page.getByText(/Ring next/).first().waitFor();
      await settle(amy.page, 800);
      await shot(amy.page, 'a03-today-reception-1280');
      check('Amy (reception) on the laptop: invite → password → house rules (logged) → Today', await amy.page.locator('.ring-next-card').count() > 0);
    });
    mob = await newCtx({ width: 390, height: 844 }, 'amy-mobile');
    await step('Amy signs in on the clinic mobile', mob.page, async () => {
      await signIn(mob.page, AMY, null);
      await mob.page.locator('.tabbar').waitFor({ timeout: 10000 });
      await settle(mob.page, 800);
      await shot(mob.page, 'a04-today-reception-390');
      check('Amy on the clinic mobile: email + password (no code for reception), phone tabs', true);
      const me = await mob.page.evaluate(async () => (await (await fetch('/api/me', { headers: { Accept: 'application/json' } })).json()));
      check('reception role: no owner permissions (stop.undo, audit.view, users.manage)', me.user.role === 'reception' && !me.permissions.includes('stop.undo') && !me.permissions.includes('audit.view') && !me.permissions.includes('users.manage'));
    });
    amyApi = staffClient();
    await amyApi.login(AMY.email, AMY.password, null);
    // Monday: Hamza signs in again on the laptop (Sunday's session ended after 12 hours).
    await step('owner signs in again on Monday (TOTP)', hz.page, async () => {
      const me = await hz.page.evaluate(async () => (await fetch('/api/me')).status);
      check('Sunday\'s owner session has expired by Monday morning (12-hour limit)', me === 401, `GET /api/me → ${me}`);
      await signIn(hz.page, OWNER, ownerSecret);
      await hz.page.locator('.tiles').first().waitFor({ timeout: 10000 });
      check('owner signs in with password + a fresh TOTP code → Overview', true);
    });
    await owner.login(OWNER.email, OWNER.password, ownerSecret);

    // ============================================================ #6 the calling window narrowed to 08:30
    current = 'A6';
    setV('2026-11-16T08:28:00.000Z');
    await step('narrow the window', hz.page, async () => {
      await hz.page.goto(`${BASE}/#/settings/calling`);
      // V1.2 C2: 24-hour pickers (the shared Pick) offering 08:00–21:00 in 15-minute steps: a wider window can't be chosen.
      const pickTime = async (label, v) => { await hz.page.getByLabel(label, { exact: true }).click(); await hz.page.getByRole('option', { name: v, exact: true }).click(); };
      await hz.page.getByLabel('Texts until', { exact: true }).click();
      const last = (await hz.page.getByRole('listbox').getByRole('option').allTextContents()).map((t) => t.trim()).pop();
      await hz.page.keyboard.press('Escape');
      check('widening past 21:00 can\'t be chosen (narrow only)', last === '21:00', last);
      await pickTime('Last call-back that can be booked', '08:15');
      await pickTime('Texts until', '08:30');
      await hz.page.getByRole('button', { name: 'Save' }).click();
      await hz.page.locator('.toast').getByText('Texting hours saved').waitFor();
      check('owner narrows the window to end at 08:30', (await owner.get('/api/settings')).json.settings.calling_window_end === '08:30');
    });
    setV('2026-11-16T08:32:00.000Z');
    await step('08:32 Call button', amy.page, async () => {
      await amy.page.goto(`${BASE}/#/p/${ids.noAnswer}`);
      await amy.page.getByRole('heading', { name: new RegExp(NAME.noAnswer) }).waitFor();
      await amy.page.getByRole('button', { name: 'Calls open at 08:00' }).waitFor({ timeout: 8000 });
      check('at 08:32 the person page Call button reads "Calls open at 08:00"', true);
      await shot(amy.page, 'a05-calls-closed-0832-1280');
      await amy.page.goto(`${BASE}/#/next`);
      await amy.page.getByText('Calls open at 08:00.').first().waitFor({ timeout: 8000 });
      check('Ring next at 08:32: the claim is refused with "Calls open at 08:00."', true);
      await shot(amy.page, 'a06-ringnext-closed-0832-1280');
      const pill = await amy.page.getByText('Calls open at 08:00').first().isVisible();
      check('the calling-hours pill reads "Calls open at 08:00"', pill);
    });
    await step('08:32 server refuses', null, async () => {
      const c = await amyApi.post('/api/queue/claim', {});
      check('server: POST /api/queue/claim → 422 outside_window', c.status === 422 && c.json.code === 'outside_window', `${c.status} ${c.json?.code}`);
      const c2 = await amyApi.post('/api/queue/claim', { lead_id: ids.noAnswer });
      check('server: claiming a named person is refused too', c2.status === 422 && c2.json.code === 'outside_window', `${c2.status} ${c2.json?.code}`);
      const w = await amyApi.post(`/api/leads/${ids.noAnswer}/whatsapp`, { template_key: 'W1', number: 'main' });
      check('server: WhatsApp compose → 422 outside_window', w.status === 422 && w.json.code === 'outside_window', `${w.status} ${w.json?.code}`);
    });
    await step('08:33 owner restores 21:00', hz.page, async () => {
      setV('2026-11-16T08:33:00.000Z');
      await hz.page.goto(`${BASE}/#/settings/calling`);
      // V1.2 C2: 24-hour pickers (the shared Pick) offering 08:00–21:00 in 15-minute steps: a wider window can't be chosen.
      const pickTime = async (label, v) => { await hz.page.getByLabel(label, { exact: true }).click(); await hz.page.getByRole('option', { name: v, exact: true }).click(); };
      await pickTime('Texts until', '21:00');
      await pickTime('Last call-back that can be booked', '20:45');
      await hz.page.getByRole('button', { name: 'Save' }).click();
      await hz.page.locator('.toast').getByText('Texting hours saved').waitFor();
      const s = (await owner.get('/api/settings')).json.settings;
      check('window back to 08:00–21:00 (last call-back 20:45)', s.calling_window_end === '21:00' && s.last_callback_time === '20:45', JSON.stringify(s).slice(0, 160));
    });

    // ============================================================ #2 Ring next opens a person; Hamza sees "Amy is on this call"
    setV('2026-11-16T08:35:00.000Z');
    current = 'A2';
    let firstUp = null;
    await step('Amy starts ringing', amy.page, async () => {
      await amy.page.goto(`${BASE}/#/today`);
      await amy.page.locator('.ring-next-card').waitFor();
      await settle(amy.page, 600);
      await shot(amy.page, 'a07-today-0900-1280');
      await amy.page.keyboard.press('n');
      await amy.page.locator('.call-center .person-name').waitFor({ timeout: 10000 });
      firstUp = (await amy.page.locator('.call-center .person-name').textContent()).replace(/·.*$/, '').trim();
      await settle(amy.page, 600);
      await shot(amy.page, 'a08-ringnext-card-1280');
      check('Ring next (N) claims the next person and opens the call screen', !!firstUp, firstUp);
      check('the card shows Why now and Still needed', await amy.page.locator('.whynow .text').isVisible() && await amy.page.getByText('Still needed').first().isVisible());
      check('call mode folds the rail to 64px', (await amy.page.locator('.rail').boundingBox()).width <= 64);
    });
    let firstUpId = null;
    await step('Hamza sees Amy on the call', hz.page, async () => {
      const ppl = (await owner.post('/api/search', { q: firstUp })).json.rows;
      const row = ppl.find((r) => r.name === firstUp);
      firstUpId = row?.id;
      check('server: the lead carries Amy\'s lock', row?.lock?.user?.name === 'Amy', JSON.stringify(row?.lock));
      await hz.page.goto(`${BASE}/#/p/${firstUpId}`);
      await hz.page.getByText(/Amy is on (this call|a call with)/).first().waitFor({ timeout: 8000 });
      check('Hamza opens the person: "Amy is on a call with …" lock banner with Break lock', await hz.page.getByRole('button', { name: 'Break lock' }).isVisible());
      await shot(hz.page, 'a09-hamza-sees-lock-1280');
      await hz.page.goto(`${BASE}/#/next`);
      await hz.page.locator('.call-queue').waitFor({ timeout: 10000 });
      try {
        await hz.page.locator('.call-center .person-name').waitFor({ timeout: 10000 });
        const hzName = (await hz.page.locator('.call-center .person-name').textContent().catch(() => '')).replace(/·.*$/, '').trim();
        check('Hamza\'s own claim gets someone else (atomic claim)', hzName && hzName !== firstUp, `${hzName} vs ${firstUp}`);
        const pill = hz.page.locator('.call-queue .qrow.locked').filter({ hasText: firstUp });
        await pill.getByText('Amy is on this call').waitFor({ timeout: 10000 });
        check('Hamza\'s Ring next queue shows the charcoal pill "Amy is on this call" on that row', true);
        await shot(hz.page, 'a10-hamza-queue-pill-1280');
      } finally {
        // Hamza gives his own claim back, so it doesn't hold anyone Amy rings next.
        const pause = hz.page.getByRole('button', { name: 'Pause ringing' });
        if (await pause.count()) await pause.click();
      }
    });
    await step('Amy dials; Team now; I didn\'t ring after all', amy.page, async () => {
      await amy.page.getByRole('button', { name: /^Call 07700/ }).click();
      await amy.page.getByRole('button', { name: "I didn't ring after all" }).waitFor();
      const ov = (await owner.get('/api/overview')).json;
      check('after Call: Overview "Team now" shows Amy on a call', ov.team_now.some((t) => t.user.name === 'Amy' && t.status === 'on_call'), JSON.stringify(ov.team_now.map((t) => [t.user.name, t.status])));
      const secs = Number(sqlVal(`SELECT TIMESTAMPDIFF(SECOND, d.started_at, l.lock_expires_at) FROM dial d JOIN \`lead\` l ON l.id = d.lead_id WHERE l.public_id = '${String(firstUpId).replace(/[^0-9A-Z]/g, '')}' AND d.status = 'open' ORDER BY d.id DESC LIMIT 1`));
      check('the dial extends the lock to 10 minutes', secs >= 595 && secs <= 605, `${secs} s`);
      await amy.page.getByRole('button', { name: "I didn't ring after all" }).click();
      await amy.page.locator('.toast').getByText('Not logged. The pad is off again.').waitFor();
      check('"I didn\'t ring after all" abandons the dial (not counted); the pad is off again', true);
    });
    current = 'heartbeat';
    await step('lock heartbeat', amy.page, async () => {
      const t0 = Date.now();
      await amy.page.waitForTimeout(31500);
      const renews = apiLog.filter((e) => e.who === 'amy-laptop' && /\/api\/locks\/.+\/renew$/.test(e.path) && e.at >= t0);
      check('the call screen renews its lock every 30 s while visible (POST /api/locks/{id}/renew)', renews.length >= 1, `${renews.length} renewals`);
      check('the shell poll runs in the background (X-KD-Background: 1)', apiLog.some((e) => e.who === 'amy-laptop' && e.path === '/api/shell' && e.bg));
    });
    // Release Amy's first claim (no dial yet) by moving to the people we test outcomes on.

    // ============================================================ #3 each outcome, then Undo
    current = 'A3';
    /** Opens the person on Ring next (claim by id), presses Call, runs the outcome, checks, undoes, checks. */
    async function outcomeRound(role, run, expect, { undo = true, undoRefused = null } = {}) {
      const name = NAME[role];
      const before = snap(await leadOf(role));
      await amy.page.goto(`${BASE}/#/next?lead=${ids[role]}`);
      await amy.page.getByRole('heading', { name: new RegExp(name) }).waitFor({ timeout: 10000 });
      await amy.page.getByRole('button', { name: /^Call 07700/ }).click();
      await amy.page.getByText(/What happened\?/).first().waitFor();
      await settle(amy.page, 300);
      const t0 = Date.now();
      await run();
      // This round's toast, not the previous round's "Undone" (it stays 5 s).
      await amy.page.locator('.toast').filter({ hasNotText: /Undone/ }).first().waitFor({ timeout: 10000 });
      const toastText = await toasts(amy.page);
      const after = snap(await leadOf(role));
      const ok = expect(after, before);
      check(`${name}: ${ok === true ? 'moved as §5.1.4 says' : ok}`, ok === true, `toast "${toastText.slice(0, 90)}" · ${JSON.stringify({ stage: after.stage, next: after.next, tries: after.tries, will: after.will, flags: after.flags })}`);
      // Close a follow-on offer sheet, then Undo with U while the toast still shows (10 s).
      if (await amy.page.locator('.layer').count()) await amy.page.keyboard.press('Escape');
      await settle(amy.page, 200);
      if (await amy.page.locator('.layer').count()) await amy.page.keyboard.press('Escape');
      if (!undo) return after;
      check(`${name}: Undo pressed within 10 s`, Date.now() - t0 < 9000, `${Date.now() - t0} ms`);
      await amy.page.keyboard.press('u');
      await settle(amy.page, 900);
      const t2 = await toasts(amy.page);
      const back = snap(await leadOf(role));
      if (undoRefused) {
        check(`${name}: Undo is refused (${undoRefused})`, t2.includes(undoRefused) && back.stage === after.stage, t2.slice(-120));
        return back;
      }
      const diff = Object.keys(before).filter((k) => k !== 'last_contact' && JSON.stringify(before[k]) !== JSON.stringify(back[k]));
      check(`${name}: Undo reverses it (stage, next step, tries, flags, Claude's queue)`, /Undone/.test(t2) && diff.length === 0, diff.length ? `differs: ${diff.map((k) => `${k} ${before[k]} → ${back[k]}`).join('; ')}` : '');
      check(`${name}: Undo restores the cool-off clock`, before.last_contact === back.last_contact, `${before.last_contact} → ${back.last_contact}`);
      // The call screen is put back as it was before the tap: her card, the pad live, no "Next now" banner.
      await amy.page.waitForTimeout(1700); // longer than the 1.5 s auto-advance
      const screenBack = (await amy.page.getByRole('heading', { name: new RegExp(name) }).count()) > 0
        && (await amy.page.getByRole('button', { name: 'Next now' }).count()) === 0
        && await amy.page.locator('.outcomes button').first().isEnabled();
      check(`${name}: after Undo the call screen is back on ${name.split(' ')[0]} with the pad live`, screenBack);
      return back;
    }
    await step('1 No answer', amy.page, async () => {
      await outcomeRound('noAnswer', () => amy.page.keyboard.press('1'), (a, b) => {
        if (a.stage !== 'tocall') return `stage ${a.stage}`;
        const t = JSON.parse(a.tries);
        if (t[0] !== JSON.parse(b.tries)[0] + 1 || t[1] !== 1) return `tries ${a.tries}`;
        if (!a.next || !a.next.startsWith('ring@') || a.next === b.next) return `next ${a.next}`;
        if (!/send_email:E1/.test(a.will)) return `attempt 3 should queue E1 (never a text): ${a.will}`;
        if (/send_text/.test(a.will)) return 'a text was queued';
        if (!a.last_contact) return 'the cool-off clock (last contact) was not set';
        return true;
      });
    });
    await step('2 Voicemail', amy.page, async () => {
      await outcomeRound('voicemail', () => amy.page.keyboard.press('2'), (a) => {
        const t = JSON.parse(a.tries);
        if (a.stage !== 'tocall') return `stage ${a.stage}`;
        if (!t[3]) return 'voicemail_left_at not set';
        if (t[1] !== 1) return `tries today ${t[1]}`;
        return true;
      });
    });
    await step('3 Call back', amy.page, async () => {
      await outcomeRound('callback', async () => {
        await amy.page.keyboard.press('3');
        await amy.page.getByRole('dialog', { name: 'Call back…' }).waitFor();
        await amy.page.locator('input[name="cbq"]').first().check({ force: true });
        await amy.page.getByLabel('What they said (optional)').fill('after the school run');
        await amy.page.getByRole('button', { name: 'Book call-back' }).click();
      }, (a) => {
        if (a.stage !== 'callback') return `stage ${a.stage}`;
        if (!a.next?.startsWith('callback@')) return `next ${a.next}`;
        const t = JSON.parse(a.tries);
        if (t[2] !== 0 || !t[4]) return `reached not recorded ${a.tries}`;
        return true;
      });
    });
    await step('5 Wrong number', amy.page, async () => {
      await outcomeRound('wrong', async () => {
        await amy.page.keyboard.press('5');
        await amy.page.getByLabel('Who answered? (optional)').fill('a man called Bob');
        await amy.page.getByRole('button', { name: 'Log wrong number' }).click();
      }, (a) => {
        if (a.stage !== 'awaiting') return `stage ${a.stage}`;
        if (a.phone_status !== 'wrong') return `phone_status ${a.phone_status}`;
        if (!a.tags.includes('wrong_number')) return `tags ${a.tags}`;
        if (!a.next?.startsWith('check_reply@')) return `next ${a.next}`;
        if (!/send_email:E2/.test(a.will)) return `E2 not queued: ${a.will}`;
        return true;
      });
    });
    await step('6 Not interested', amy.page, async () => {
      await outcomeRound('notInterested', async () => {
        await amy.page.keyboard.press('6');
        await amy.page.getByText('Already has a dentist').click();
        await amy.page.getByText('No', { exact: true }).click();
        await amy.page.getByRole('button', { name: 'Not going ahead' }).click();
      }, (a) => (a.stage === 'lost' && a.lost === 'has_dentist' && !JSON.parse(a.stop).all ? true : `stage ${a.stage} lost ${a.lost} stop ${a.stop}`));
    });
    await step('M Prefers messages', amy.page, async () => {
      await outcomeRound('prefers', async () => {
        await amy.page.keyboard.press('m');
        await amy.page.getByRole('dialog', { name: 'Prefers messages' }).getByRole('button', { name: 'WhatsApp' }).click();
      }, (a) => (a.stage === 'awaiting' && a.preferred === 'whatsapp' && a.next?.startsWith('check_reply@') ? true : `stage ${a.stage} pref ${a.preferred} next ${a.next}`));
    });
    await step('→ Skip', amy.page, async () => {
      await outcomeRound('skip', async () => {
        await amy.page.keyboard.press('ArrowRight');
        await amy.page.getByText('Not now', { exact: true }).click();
        await amy.page.getByRole('button', { name: 'Skip', exact: true }).click();
      }, (a, b) => (a.stage === b.stage ? true : `stage ${a.stage}`));
    });
    await step('@ Ask Hamza', amy.page, async () => {
      await outcomeRound('askHamza', async () => {
        await amy.page.keyboard.press('@');
        await amy.page.getByLabel('What do you need Hamza to answer?').fill('Can her partner join the list too?');
        await amy.page.getByRole('button', { name: 'Send to Hamza' }).click();
      }, (a) => (a.flags.includes('ask_hamza') ? true : `flags ${a.flags}`));
    });
    await step('4 Got details (single) + Undo', amy.page, async () => {
      await outcomeRound('detailsUndo', async () => {
        await amy.page.keyboard.press('4');
        await amy.page.getByRole('dialog', { name: /Got details/ }).waitFor();
        await amy.page.locator('[id$="-dob-dd"]').first().fill('03041988');
        await amy.page.getByLabel('First line').fill('22 Test Avenue');
        await amy.page.getByRole('button', { name: /Read it back/ }).click();
        await amy.page.getByRole('button', { name: /They said yes: save/ }).click();
      }, (a) => (a.stage === 'complete' ? true : `stage ${a.stage}`));
    });
    await step('X They said stop (Undo refused)', amy.page, async () => {
      await outcomeRound('stop', async () => {
        await amy.page.keyboard.press('x');
        await amy.page.getByRole('button', { name: 'Next' }).click();
        await amy.page.getByRole('button', { name: /Yes, stop all calls/ }).click();
      }, (a) => (JSON.parse(a.stop).all && a.will === '' ? true : `stop ${a.stop} will ${a.will}`), { undoRefused: 'Only Hamza can undo a Stop.' });
    });
    await step('Rang from another phone? → Yes, log it', amy.page, async () => {
      const before = snap(await leadOf('otherPhone'));
      await amy.page.goto(`${BASE}/#/next?lead=${ids.otherPhone}`);
      await amy.page.getByRole('heading', { name: new RegExp(NAME.otherPhone) }).waitFor();
      await amy.page.keyboard.press('1');
      await amy.page.getByText('Rang from another phone?').waitFor();
      await amy.page.getByRole('button', { name: 'Yes, log it' }).click();
      await amy.page.locator('.toast').getByText(/No answer logged/).waitFor({ timeout: 8000 });
      const after = snap(await leadOf('otherPhone'));
      check('No answer from another phone is logged (dial_source other_phone)', JSON.parse(after.tries)[1] === 1, after.tries);
      await amy.page.getByRole('dialog', { name: /missed you/ }).waitFor({ timeout: 2000 }).catch(() => {});
      if (await amy.page.locator('.layer').count()) await amy.page.keyboard.press('Escape');
      await amy.page.keyboard.press('u');
      let back = null;
      for (let i = 0; i < 15; i++) { back = snap(await leadOf('otherPhone')); if (back.tries === before.tries) break; await sleep(200); }
      check('… and Undo reverses it', back.tries === before.tries, `${before.tries} → ${back.tries} · ${await toasts(amy.page)}`);
    });

    // ============================================================ #4 Got details with family
    current = 'A4';
    await step('Got details with family', amy.page, async () => {
      await amy.page.goto(`${BASE}/#/next?lead=${ids.family}`);
      await amy.page.getByRole('heading', { name: new RegExp(NAME.family) }).waitFor();
      await amy.page.getByRole('button', { name: /^Call 07700/ }).click();
      await settle(amy.page, 300);
      await amy.page.keyboard.press('4');
      await amy.page.getByRole('dialog', { name: /Got details/ }).waitFor();
      const dd = amy.page.locator('[id$="-dob-dd"]').first();
      await dd.click();
      await amy.page.keyboard.type('31021990');
      await settle(amy.page, 200);
      check('31/02/1990 is refused: "That date doesn\'t exist."', await amy.page.getByText("That date doesn't exist.").first().isVisible());
      await amy.page.locator('[id$="-dob-yyyy"]').first().fill('');
      await amy.page.locator('[id$="-dob-mm"]').first().fill('');
      await dd.fill('');
      await dd.click();
      await amy.page.keyboard.type('120884');
      await settle(amy.page, 200);
      const words = (await amy.page.locator('.dob-words').first().textContent()) || '';
      check('120884 → "Sunday 12 August 1984 · age 42"', words.includes('Sunday 12 August 1984 · age 42'), words);
      await amy.page.getByLabel('First line').fill('KY1 1AA');
      await amy.page.getByLabel('First line').blur();
      check('first-line check: a postcode alone is refused', await amy.page.getByText('Add a house number or house name.').isVisible());
      await amy.page.getByLabel('First line').fill('14 Example Road');
      await amy.page.getByLabel('First line').blur();
      // Family: the form said 3 → two rows wait; the surname is copied.
      const fam = amy.page.locator('.fam-first');
      check('family rows are waiting (the form said 3 people)', (await fam.count()) >= 2, `${await fam.count()} rows`);
      check('the surname is copied into family rows', (await amy.page.getByText('Surname copied').count()) >= 1);
      await fam.nth(0).fill('Rory');
      await amy.page.locator('[id$="-dob-dd"]').nth(1).fill('03052015');
      await fam.nth(1).fill('Alasdair');
      await amy.page.locator('[id$="-dob-dd"]').nth(2).fill('21111982');
      await settle(amy.page, 200);
      check('family rows marked child / adult from the DOB', (await amy.page.getByText(/Person 2 · child/).count()) === 1 && (await amy.page.getByText(/Person 3 · adult/).count()) === 1);
      await amy.page.getByRole('button', { name: "That's everyone" }).click();
      await shot(amy.page, 'a11-got-details-family-1280');
      await amy.page.getByRole('button', { name: /Read it back/ }).click();
      const rb = (await amy.page.locator('.answer-text').first().textContent()) || '';
      check('read-back sentence names everyone', /Morven Testwood, born the 12th of August 1984, at 14 Example Road/.test(rb) && /Rory Testwood/.test(rb) && /Alasdair Testwood/.test(rb), rb);
      await shot(amy.page, 'a12-read-back-1280');
      await amy.page.getByRole('button', { name: /They said yes: save/ }).click();
      await amy.page.locator('.toast').first().waitFor();
      const d = await leadOf('family');
      check('saved in one go: 3 people, household complete → On the list', d.lead.stage === 'complete' && d.persons.length === 3 && d.lead.household_complete === true, `${d.lead.stage} ${d.persons.length}`);
      check('each saved person is ◌ "Going into Dentally" (pending) with a push queued', d.persons.every((p) => p.dentally.status === 'pending' && p.confirmed_read_back === true), d.persons.map((p) => p.dentally.status).join(','));
      check('one-text meter: the text stays used (imported), no text queued', d.lead.claude.text_state === 'used' && !d.lead.claude.will.some((w) => w.action === 'send_text'), d.lead.claude.text_label);
      await amy.page.waitForTimeout(1800);
      await amy.page.goto(`${BASE}/#/today`);
      await amy.page.getByText('Call-backs today').first().waitFor();
      // Only the main person's DOB and first line, family still to name (the usual case): the keyboard starts in DD,
      // the copied surnames are nobody, so the read-back names one person and no nameless member is saved.
      await amy.page.goto(`${BASE}/#/next?lead=${ids.familyOwed}`);
      await amy.page.getByRole('heading', { name: new RegExp(NAME.familyOwed) }).waitFor();
      await amy.page.getByRole('button', { name: /^Call 07700/ }).click();
      await settle(amy.page, 300);
      await amy.page.keyboard.press('4');
      await amy.page.getByRole('dialog', { name: /Got details/ }).waitFor();
      await settle(amy.page, 200);
      const focused = await amy.page.evaluate(() => document.activeElement?.id || '');
      check('Got details opens with the keyboard in the DOB day box, not on Close', /-dob-dd$/.test(focused), focused);
      await amy.page.keyboard.type('120884');
      await amy.page.getByLabel('First line').fill('14 Example Road');
      await amy.page.getByRole('button', { name: /Read it back/ }).click();
      const rb2 = ((await amy.page.locator('.answer-text').first().textContent()) || '').trim();
      check('read-back names only the main person (no "and <surname>" for an empty family row)', new RegExp(`^"So that's ${NAME.familyOwed}, born the 12th of August 1984, at 14 Example Road(, KY\\d \\d[A-Z]{2})?\\. Is that all right\\?"$`).test(rb2), rb2);
      await amy.page.getByRole('button', { name: /They said yes: save/ }).click();
      await amy.page.locator('.toast').getByText(new RegExp(`${FIRSTN('familyOwed')} ·`)).first().waitFor({ timeout: 8000 });
      const fo = await leadOf('familyOwed');
      check('saved one person; no nameless family member was created', fo.persons.length === 1 && fo.persons[0].first_name === FIRSTN('familyOwed'), fo.persons.map((p) => `${p.first_name} ${p.last_name}`).join(','));
      if (await amy.page.locator('.layer').count()) await amy.page.keyboard.press('Escape');
      await amy.page.waitForTimeout(1800);
      await amy.page.goto(`${BASE}/#/p/${ids.family}`);
      await amy.page.getByRole('heading', { name: new RegExp(NAME.family) }).waitFor();
      await amy.page.getByText(/Going into Dentally/).first().waitFor();
      check('person page: household cards show ◌ Going into Dentally', true);
      check('person page: DOB masked by default', await amy.page.getByText(/••\/••\/1984/).first().isVisible());
      await amy.page.getByRole('button', { name: 'Show date of birth' }).first().click();
      await amy.page.getByText(/12\/08\/1984/).first().waitFor();
      check('Show reveals the DOB (logged view_sensitive)', true);
      await shot(amy.page, 'a13-person-family-1280');
    });

    // ============================================================ #5 Stop removes the buttons; Hamza can undo, Amy can't
    current = 'A5';
    await step('Stop on the person page', amy.page, async () => {
      await amy.page.goto(`${BASE}/#/p/${ids.stop}`);
      await amy.page.getByRole('heading', { name: new RegExp(NAME.stop) }).waitFor();
      await amy.page.getByText('STOP · DO NOT CONTACT').waitFor();
      const btns = await amy.page.getByRole('button', { name: /^(Call|WhatsApp|Email|What happened)$/ }).count();
      check('Stop removes Call, WhatsApp, Email and What happened', btns === 0, `${btns} left`);
      check('Amy has no Undo Stop', (await amy.page.getByRole('button', { name: 'Undo Stop' }).count()) === 0);
      const d = await leadOf('stop');
      check('server: allowed.* all false and the number masked', !d.lead.allowed.call && !d.lead.allowed.whatsapp && !d.lead.allowed.email && /•/.test(d.lead.phone || '') && !d.lead.phone_e164, d.lead.phone);
      await shot(amy.page, 'a14-person-stopped-1280');
      const u = await amyApi.post(`/api/leads/${ids.stop}/unstop`, { version: d.lead.version, channels: ['all'], reason: 'test' });
      check('server: Amy\'s POST /unstop → 403 forbidden', u.status === 403, `${u.status} ${u.json?.code}`);
      const c = await amyApi.post('/api/queue/claim', { lead_id: ids.stop });
      check('server: Ring next refuses a stopped person (422 stop_on)', c.status === 422 && c.json.code === 'stop_on', `${c.status} ${c.json?.code}`);
      const w = await amyApi.post(`/api/leads/${ids.stop}/whatsapp`, { template_key: 'W1', number: 'main' });
      check('server: WhatsApp to a stopped person → 422 stop_on', w.status === 422 && w.json.code === 'stop_on', `${w.status} ${w.json?.code}`);
    });
    await step('Hamza undoes Stop', hz.page, async () => {
      await hz.page.goto(`${BASE}/#/p/${ids.stop}`);
      await hz.page.getByText('STOP · DO NOT CONTACT').waitFor();
      await hz.page.getByRole('button', { name: 'Undo Stop' }).click();
      await hz.page.getByLabel('Why?').fill('Rang back and asked to stay on the list');
      await hz.page.getByRole('dialog', { name: 'Undo Stop' }).getByRole('button', { name: 'Undo Stop' }).click();
      check('undo Stop asks Hamza to check it\'s him (re-auth)', await reauthIfAsked(hz.page, await freshTotp(ownerSecret)));
      await hz.page.locator('.toast').getByText('Stop undone. Logged.').waitFor();
      const d = await leadOf('stop');
      check('Hamza\'s Undo Stop works: Stop off, buttons back', !d.lead.stop.all && d.lead.allowed.call, JSON.stringify(d.lead.stop));
      await hz.page.getByRole('button', { name: 'Call', exact: true }).waitFor();
      await shot(hz.page, 'a15-person-unstopped-1280');
    });

    // ============================================================ WhatsApp (approved template, wa.me, "Sent?") and the wording rule
    current = 'messages';
    await step('WhatsApp from the person page', amy.page, async () => {
      await amy.page.goto(`${BASE}/#/p/${ids.privateTag}`);
      await amy.page.getByRole('heading', { name: new RegExp(NAME.privateTag) }).waitFor();
      await amy.page.getByRole('button', { name: 'WhatsApp', exact: true }).click();
      await amy.page.getByRole('button', { name: 'This is a clinic device' }).click();
      await amy.page.getByRole('dialog', { name: `WhatsApp ${FIRSTN('privateTag')}` }).waitFor();
      await amy.page.locator('.tpl-body').first().waitFor();
      const preview = (await amy.page.locator('.tpl-body').first().textContent()) || '';
      check('first use asks "clinic device?"; the picker shows approved templates with the names filled in', preview.includes(FIRSTN('privateTag')) && preview.length > 40, preview.slice(0, 120));
      await shot(amy.page, 'a15b-whatsapp-picker-1280');
      const pop = amy.ctx.waitForEvent('page', { timeout: 8000 }).catch(() => null);
      await amy.page.getByRole('dialog', { name: `WhatsApp ${FIRSTN('privateTag')}` }).getByRole('button', { name: 'Open WhatsApp' }).click();
      const warn = amy.page.getByRole('dialog', { name: 'Before you send' });
      if (await warn.waitFor({ timeout: 1500 }).then(() => true).catch(() => false)) await warn.getByRole('button', { name: /Open WhatsApp|Send anyway/ }).first().click();
      const tab = await pop;
      const waUrl = tab ? tab.url() : '';
      check('wa.me opens in a new tab (aborted here: nothing reaches WhatsApp)', /^https:\/\/wa\.me\/447700900117\?text=/.test(waUrl) || outbound.some((u) => u.startsWith('https://wa.me/447700900117')), waUrl.slice(0, 60) || outbound.slice(-1)[0]);
      await amy.page.getByRole('dialog', { name: 'Sent?' }).waitFor();
      await amy.page.getByRole('button', { name: 'Yes, sent' }).click();
      await amy.page.locator('.toast').getByText('WhatsApp logged').waitFor();
      const d = await leadOf('privateTag');
      check('"Yes, sent" logs it: last contact WhatsApp (starts the cool-off), timeline entry with the template', d.lead.contact.last_channel === 'whatsapp' && d.history.some((h) => h.kind === 'whatsapp' && h.template_key), `${d.lead.contact.last_channel} · ${d.history.slice(0, 2).map((h) => `${h.kind}:${h.template_key}`).join(',')}`);
      check('no text button anywhere on the person page', (await amy.page.getByRole('button', { name: /\btext\b|SMS/i }).count()) === 0);
    });
    await step('the owner\'s wording rule on every template and script line', null, async () => {
      const bannedWords = /NHS patients welcome|taking on|accepting (new )?(NHS )?patients|registering (NHS )?patients|get you registered|limited places|first come,? first served|find an NHS dentist|NHS waiting list|£\s?\d|\bopening (on|in) \w+/i;
      // An opening date or month: month names are case-sensitive here ("we may ring" is fine; "May 2027" is not).
      const months = /\b(January|February|March|April|June|July|August|September|October|November|December)\b|\bMay( \d|,? 20\d\d)|\d(st|nd|rd|th)? May\b/;
      const banned = { test: (x) => bannedWords.test(x) || months.test(x) };
      const t = (await amyApi.get(`/api/templates?lead_id=${ids.privateTag}`)).json.templates;
      const sc = (await amyApi.get(`/api/script?lead_id=${ids.privateTag}`)).json;
      const texts = [...t.flatMap((x) => [x.body, x.subject, x.rendered?.body, x.rendered?.subject]), ...sc.sections.map((x) => x.text), sc.voicemail?.text, ...sc.answers.map((a) => a.text)].filter(Boolean);
      const hits = texts.filter((x) => banned.test(x));
      check(`${texts.length} template, script and answer texts: none breaks the 14 Nov wording rule`, texts.length > 20 && hits.length === 0, hits.slice(0, 2).join(' | '));
      const hello = sc.sections.find((x) => x.key === 'S1')?.text || '';
      check('the Hello line describes "a new NHS dental practice opening soon"', /new NHS dental practice,? opening soon/i.test(hello), hello.slice(0, 140));
      const privAnswer = (sc.answers.find((a) => a.key === 'Q_PRIVATE') || {}).text || '';
      const priv = texts.filter((x) => /private/i.test(x) && x !== privAnswer);
      check('no group named; private treatment only in the approved "Private?" answer', !texts.some((x) => /\bgroup\b/i.test(x)) && priv.length === 0, priv.map((x) => x.slice(0, 80)).join(' | '));
    });

    // ============================================================ call-back from the clinic mobile
    current = 'callback';
    await step('call-back on the phone', mob.page, async () => {
      await mob.page.goto(`${BASE}/#/next?lead=${ids.mobile}`);
      await mob.page.getByRole('heading', { name: /Ring next/ }).waitFor();
      await mob.page.getByRole('button', { name: /^Call 07700/ }).click();
      await mob.page.getByRole('dialog', { name: new RegExp(`How did it go with ${FIRSTN('mobile')}`) }).waitFor();
      await shot(mob.page, 'a16-outcome-sheet-390');
      check('phone: the outcome sheet rises after Call', true);
      await mob.page.getByRole('button', { name: /Call back…/ }).click();
      await mob.page.getByRole('dialog', { name: 'Call back…' }).waitFor();
      await mob.page.getByText(/^Later today 17:30/).click();
      await mob.page.getByLabel('What they said (optional)').fill('after work');
      await shot(mob.page, 'a17-callback-picker-390');
      await mob.page.getByRole('button', { name: 'Book call-back' }).click();
      await mob.page.locator('.toast').first().waitFor();
      const t = await toasts(mob.page);
      check('call-back booked from the phone outcome sheet; the toast says who gets it', /Call-back/i.test(t), t.slice(0, 120));
      const d = await leadOf('mobile');
      check('17:30 is after Amy\'s shift, so it goes to Hamza', d.lead.next_step?.type === 'callback' && d.lead.next_step.assigned_to?.name === 'Hamza', JSON.stringify(d.lead.next_step).slice(0, 160));
    });
    // ============================================================ search
    current = 'search';
    await step('search', amy.page, async () => {
      for (const q of ['900121', '0900 121', '+44 7700 900121', '07700900121', '0121']) {
        const r = (await amyApi.post('/api/search', { q: q })).json;
        check(`digits "${q}" find ${NAME.search}`, r.kind === 'digits' && r.rows.some((x) => x.id === ids.search), `${r.kind} ${r.rows.map((x) => x.name).join(',')}`);
      }
      const r2 = (await amyApi.post('/api/search', { q: 'KY26QQ' })).json;
      check('postcode without the space finds the household', r2.rows.some((x) => x.id === ids.search), r2.rows.map((x) => x.name).join(','));
      const r3 = (await amyApi.post('/api/search', { q: 'Rory Test' })).json;
      check('a family member\'s name finds their household', r3.rows.some((x) => x.id === ids.family), r3.rows.map((x) => x.name).join(','));
      check('search text never goes in an address: GET /api/search answers 405 (B4)', (await amyApi.get('/api/search?q=0121')).status === 405);
      await amy.page.keyboard.press('/');
      await amy.page.keyboard.type('0900 121');
      await amy.page.getByRole('option').first().waitFor({ timeout: 8000 });
      await shot(amy.page, 'a20-search-1280');
      check('top-bar search (/) shows the match', (await amy.page.getByRole('option').count()) >= 1);
      await amy.page.keyboard.press('Escape');
    });

    // ============================================================ Board
    current = 'board';
    await step('board', amy.page, async () => {
      await amy.page.goto(`${BASE}/#/board`);
      await amy.page.getByRole('heading', { name: 'Board' }).waitFor();
      await settle(amy.page, 800);
      await shot(amy.page, 'a21-board-1280');
      const b = (await amyApi.get('/api/board')).json;
      check('7 lanes; On the list, Booked in and Not going ahead folded', b.lanes.length === 7 && b.lanes.filter((l) => l.folded).map((l) => l.stage).sort().join(',') === 'booked,complete,lost');
      check('the 7 lanes fit 1280px without sideways scrolling', await amy.page.locator('.board').evaluate((el) => el.scrollWidth <= el.clientWidth + 1));
      const guardName = NAME.boardGuard;
      const mv = amy.page.getByRole('button', { name: `Move ${guardName} to another stage` });
      await mv.click();
      // V1.2 D1: the Move to… menu greys On the list out with the server's "Still missing …" words (the server refuses it too).
      const onList = amy.page.getByRole('dialog', { name: new RegExp(`Move ${guardName}`) }).getByRole('button', { name: /On the list/ });
      await amy.page.getByText(/Still missing/).first().waitFor();
      check('guarded drop: On the list refused while details are missing', await onList.isDisabled(), (await amy.page.getByText(/Still missing/).first().textContent()).trim());
      await amy.page.keyboard.press('Escape');
      await mob.page.goto(`${BASE}/#/board`);
      await mob.page.getByRole('heading', { name: 'Board' }).waitFor();
      await mob.page.locator('.acc summary').first().click();
      await settle(mob.page, 500);
      await shot(mob.page, 'a22-board-390');
      check('phone Board is an accordion of the 7 lanes', (await mob.page.locator('.acc details').count()) === 7);
    });

    // ============================================================ #7 Claude's 09:05 run: change feed + outbox
    current = 'A7';
    setV('2026-11-16T09:05:00.000Z');
    await wakeApis();
    let pushes = [];
    await step('Claude 09:05-style run', null, async () => {
      run = await claude('POST', '/api/v1/runs', {});
      check('run start (heartbeat): paused false, calling window open, templates', run.status === 200 && run.json.paused === false && run.json.calling_window?.open === true);
      const feed = await claude('GET', `/api/v1/changes?since=${feedHead0}&limit=500`);
      const ch = feed.json?.changes || [];
      check('change feed since the last run has the morning\'s changes', feed.status === 200 && ch.length > 0, `${ch.length} changes`);
      const blob = JSON.stringify(ch);
      check('change feed carries no personal values (no names, numbers, DOBs, addresses)', !/Morven|Testwood|07700|900\d{3}|1984-08-12|Example Road|@example\.test/.test(blob), blob.slice(0, 160));
      check('change feed has the Stop and the undo of Stop', ch.some((c) => c.entity === 'stop'), ch.filter((c) => c.entity === 'stop').map((c) => c.op).join(','));
      const practiceId = sqlVal('SELECT public_id FROM `lead` WHERE is_practice = 1');
      check('the Practice Patient never appears in the feed (it was rung, undone and reset this morning)', practiceId.length === 26 && !ch.some((c) => c.id === practiceId));
      // Two fresh sign-ups arrive in this run. "She already got the opener": the sign-up form's own script texted and
      // emailed them when they signed up, so R1 queues neither (the one-text slot is taken). One asks us to stop.
      const up = await claude('POST', '/api/v1/leads:upsert', { leads: [
        { ref: 'fb-9001', meta_lead_id: '940000000009001', signed_up_at: vnow().toISOString(), source: 'facebook', ad_name: 'Ad A', name: 'Nora Testfield', phone: '07700 900131', email: 'nora.testfield@example.test', postcode: 'KY1 1AA', form_people: 1, form_who_for: 'adult', consent: { source: 'meta_form', at: vnow().toISOString() } },
        { ref: 'fb-9002', meta_lead_id: '940000000009002', signed_up_at: vnow().toISOString(), source: 'facebook', ad_name: 'Ad B', name: 'Neil Sampleham', phone: '07700 900132', email: 'neil.sampleham@example.test', postcode: 'KY2 5DE', form_people: 2, form_who_for: 'family', consent: { source: 'meta_form', at: vnow().toISOString() } },
      ] });
      const [nora, neil] = (up.json?.results || []).map((r) => r.id);
      check('upsert: two new sign-ups created', up.status === 200 && up.json.results.every((r) => r.result === 'created'), JSON.stringify(up.json).slice(0, 160));
      const nd = (await owner.get(`/api/leads/${neil}`)).json;
      const stopped = await amyApi.post(`/api/leads/${neil}/stop`, { version: nd.lead.version, channels: ['all'], how: 'phone', note: 'synthetic: asked not to be contacted' });
      check('Amy sets Stop on one of them (nothing was queued to cancel: the form sent the opener)', stopped.status === 200 && stopped.json.cancelled_outbox === 0, `${stopped.status} cancelled ${stopped.json?.cancelled_outbox}`);
      // The same person signs up again (same mobile, a new Facebook lead id): a possible duplicate, and still no second opener.
      const again = await claude('POST', '/api/v1/leads:upsert', { leads: [
        { ref: 'fb-9003', meta_lead_id: '940000000009003', signed_up_at: vnow().toISOString(), source: 'facebook', name: 'Nora Testfield', phone: '07700 900131', email: 'nora.testfield@example.test', consent: { source: 'meta_form', at: vnow().toISOString() } },
      ] });
      const nora2 = again.json?.results?.[0]?.id;
      check('a second sign-up for the same person is a possible duplicate', again.status === 200 && again.json.results[0].result === 'duplicate_suspected', JSON.stringify(again.json).slice(0, 160));
      const q = (await amyApi.get('/api/queue')).json;
      check('the fresh sign-up is first in Ring next (T2, rung first while staffed)', q.rows.slice(0, 2).some((r) => r.lead?.id === nora && r.why_now.tier === 'T2'), JSON.stringify(q.rows.slice(0, 2).map((r) => r.why_now)));
      const texts = await claude('POST', '/api/v1/outbox/claim', { limit: 100, actions: ['send_email', 'send_text'] });
      const ti = texts.json?.items || [];
      const leadIdsWithMail = new Set(ti.map((i) => i.lead_id));
      const textItems = ti.filter((i) => i.action === 'send_text');
      check('outbox: no send_text for anyone ("she already got the opener"; no rule queues an opener text)', texts.status === 200 && textItems.length === 0, ti.map((i) => i.action + ':' + i.template_key).join(','));
      check('outbox: no C1 for the new sign-ups (the form already sent its confirmation email)', !ti.some((i) => i.template_key === 'C1'), ti.map((i) => i.template_key).join(','));
      check('outbox: nothing for her second sign-up either', !leadIdsWithMail.has(nora2));
      check('outbox: nothing at all for the stopped sign-up', !leadIdsWithMail.has(neil));
      check('outbox: nothing for the undone outcomes (E1 after No answer, E2 after Wrong number were cancelled by Undo)', !leadIdsWithMail.has(ids.noAnswer) && !leadIdsWithMail.has(ids.wrong), ti.map((i) => `${i.template_key}→${i.lead_id === ids.noAnswer ? 'noAnswer' : i.lead_id === ids.wrong ? 'wrong' : i.lead_id}`).join(','));
      check('outbox: no patient sends to claim at all this run', leadIdsWithMail.size === 0, [...leadIdsWithMail].join(','));
      for (const it of ti) {
        const c = await claude('POST', `/api/v1/outbox/${it.id}/complete`, { result: 'sent', sent_at: vnow().toISOString(), provider_ref: `synthetic-${it.id}` });
        check(`complete ${it.action} ${it.template_key} (Claude reports it sent)`, c.status === 200, c.status);
      }
      const nl = (await owner.get(`/api/leads/${nora}`)).json;
      check('the form\'s opener is on record: first email at sign-up; the one-text meter reads used, by the sign-up form', !!nl.lead.claude.first_email_sent_at && nl.lead.claude.text_state === 'used' && /sign-up form/.test(nl.lead.claude.text_label), `${nl.lead.claude.text_state} · ${nl.lead.claude.text_label}`);
      const dent = await claude('POST', '/api/v1/outbox/claim', { limit: 100, actions: ['push_dentally', 'dentally_note'] });
      pushes = (dent.json?.items || []).filter((i) => i.action === 'push_dentally');
      const famPushes = pushes.filter((i) => i.lead_id === ids.family);
      check('outbox: push_dentally for each of the 3 family members taken on the call (plus the imported pending one)', famPushes.length === 3, `${pushes.length} pushes, ${famPushes.length} for the family`);
      check('outbox: the undone Got details has no push left', !pushes.some((i) => i.lead_id === ids.detailsUndo));
      const main = famPushes.find((i) => i.payload?.person?.dob === '1984-08-12');
      check('push payload: DOB, first line, postcode, phone with the main person only, read-back note', !!main && main.payload.person.address_line1 === '14 Example Road' && !!main.payload.person.phone && famPushes.filter((i) => i.payload.person.phone).length === 1 && /read back/i.test(main.payload.note || ''), JSON.stringify(main?.payload || {}).slice(0, 200));
      check('claim re-run gives nothing twice (15-minute lease)', ((await claude('POST', '/api/v1/outbox/claim', { limit: 100, actions: ['push_dentally'] })).json.items || []).length === 0);
      // Complete them as Claude would after creating the patients in Dentally; one comes back with an error.
      let n = 900100;
      for (const it of famPushes) {
        const c = await claude('POST', `/api/v1/outbox/${it.id}/complete`, { result: 'done', sent_at: vnow().toISOString() });
        const isErr = it.payload.person.first_name === 'Alasdair';
        const dres = await claude('POST', `/api/v1/persons/${it.person_id}/dentally`, isErr ? { status: 'error', error: 'Dentally said: duplicate patient' } : { status: 'in_dentally', patient_id: String(++n) });
        check(`complete + Dentally result for ${it.payload.person.first_name}`, c.status === 200 && dres.status === 200, `${c.status} ${dres.status}`);
      }
      const d = await leadOf('family');
      const st = Object.fromEntries(d.persons.map((p) => [p.first_name, p.dentally.status]));
      check('pending → ✓ In Dentally (Morven, Rory) and ■ error (Alasdair)', st.Morven === 'in_dentally' && st.Rory === 'in_dentally' && st.Alasdair === 'error', JSON.stringify(st));
      check('a Dentally error raises a flag', d.flags.some((f) => f.kind === 'dentally_error'));
      const f2 = await claude('POST', `/api/v1/runs/${run.json.run_id}/finish`, { counts: { pushed: famPushes.length }, errors: [], next_expected_at: '2026-11-16T10:05:00.000Z' });
      check('run finish', f2.status === 200);
    });
    await step('UI shows the Dentally round trip', amy.page, async () => {
      await amy.page.goto(`${BASE}/#/p/${ids.family}`);
      await amy.page.getByText(/In Dentally/).first().waitFor({ timeout: 8000 });
      check('person page: ✓ In Dentally and ■ Dentally error', await amy.page.getByText(/Dentally error/).first().isVisible());
      await shot(amy.page, 'a23-person-dentally-1280');
    });

    // ============================================================ staff texts through the Dentally outbox (owner, 14 Nov)
    current = 'texts';
    await step('Send a text → Claude → Dentally → Sent', amy.page, async () => {
      await amy.page.goto(`${BASE}/#/p/${ids.family}`);
      const tx = amy.page.locator('section.texts');
      await tx.waitFor({ timeout: 8000 });
      check('the panel offers the six approved templates once the person is in Dentally', (await tx.locator('select option').count()) === 6);
      await tx.locator('select').selectOption({ label: 'Family names' });
      const body = await tx.locator('textarea').inputValue();
      check('the template is filled with her first name and fits one text', body.startsWith('Hi Morven, it\'s Kirkcaldy Dental') && /\/160 characters · 1 text/.test(await tx.locator('[aria-live]').textContent()), body.slice(0, 60));
      await tx.locator('textarea').fill(body + ' 😊');
      check('an emoji is refused before it costs double', /Plain letters only/.test(await tx.locator('[aria-live]').textContent()));
      await tx.locator('textarea').fill(body);
      await tx.getByRole('button', { name: 'Send text' }).click();
      await amy.page.locator('.toast').getByText(/Text queued/).waitFor({ timeout: 8000 });
      await tx.getByText('Waiting to send').first().waitFor({ timeout: 8000 });
      await shot(amy.page, 'a23b-person-text-waiting-1280');
      const cl = await claude('POST', '/api/v1/outbox/claim', { limit: 20, actions: ['staff_text'] });
      const items = (cl.json?.items || []).filter((i) => i.lead_id === ids.family);
      const it = items[0];
      check('Claude claims exactly one staff text, with the Dentally patient id and the exact words', items.length === 1 && /^\d+$/.test(String(it.payload.dentally_patient_id)) && it.payload.body === body && it.payload.chars <= 160, JSON.stringify(it?.payload || cl.json).slice(0, 200));
      const nope = await claude('POST', `/api/v1/outbox/${it.id}/complete`, { result: 'sent', sent_at: vnow().toISOString() });
      check('complete without Dentally\'s SMS id is refused (400)', nope.status === 400, nope.status);
      const done = await claude('POST', `/api/v1/outbox/${it.id}/complete`, { result: 'sent', sent_at: vnow().toISOString(), provider_ref: 'dentally-sms-synthetic-1' });
      check('complete with the Dentally SMS id', done.status === 200 && done.json.status === 'done', done.status);
      await amy.page.reload();
      await tx.getByText(/^Sent /).first().waitFor({ timeout: 8000 });
      check('the page shows Sent and the count', await tx.getByText(/Texts sent from here so far: 1 \(limit 3\)/).isVisible());
      check('the timeline has ◆ Claude "Text sent through Dentally"', await amy.page.getByText('Text sent through Dentally').first().isVisible());
      await shot(amy.page, 'a23c-person-text-sent-1280');
      // Opened later with a text still waiting: after Cancel the composer is filled again (review fix, 15 Nov).
      await tx.locator('select').selectOption({ label: 'Address only' });
      await tx.getByRole('button', { name: 'Send text' }).click();
      await tx.getByRole('button', { name: 'Cancel it' }).waitFor({ timeout: 8000 });
      await amy.page.reload();
      await tx.getByRole('button', { name: 'Cancel it' }).click();
      await amy.page.locator('.toast').getByText(/Text cancelled/).waitFor({ timeout: 8000 });
      await tx.locator('textarea').waitFor({ timeout: 8000 });
      check('after a reload and Cancel, the composer starts with "Hi Morven," again', (await tx.locator('textarea').inputValue()).startsWith('Hi Morven,'));
      await mob.page.goto(`${BASE}/#/p/${ids.family}`);
      await unlockCurtain(mob.page, AMY.password);
      await mob.page.getByText('Send a text').first().click();
      await settle(mob.page, 500);
      await shot(mob.page, 'a23d-person-text-390');
      check('phone: Send a text opens on the person page', await mob.page.locator('section.texts').isVisible());
      check('phone: no card in a card (the fold is the heading)', await mob.page.locator('section.texts > h2').evaluate((el) => getComputedStyle(el).display === 'none'));
      await amy.page.goto(`${BASE}/#/p/${ids.landline}`);
      await amy.page.getByText("That's a landline: it can't get texts.").waitFor({ timeout: 8000 });
      check('landline: blocked in plain English, no composer', (await amy.page.locator('section.texts textarea').count()) === 0);
      await amy.page.goto(`${BASE}/#/p/${ids.lost}`);
      await amy.page.getByText('Not going ahead, so no texts.').waitFor({ timeout: 8000 });
      check('Not going ahead: blocked in plain English', true);
      const noBody = sqlVal("SELECT COUNT(*) FROM audit WHERE action = 'text_queue' AND after_json LIKE '%Morven%'");
      check('the audit row hides the words', noBody === '0', noBody);
    });

    current = 'callback';
    await step('call-backs in Today and T1', amy.page, async () => {
      const today = (await owner.get('/api/today')).json;
      const names = today.callbacks_today.map((c) => c.lead.name);
      check('Today lists the call-backs today (imported 09:30 and 14:30, booked 17:30)', names.includes(NAME.cbDue) && names.includes(NAME.mobile), names.join(', '));
      setV('2026-11-16T09:25:00.000Z');
      await wakeApis();
      const q = (await owner.get('/api/queue')).json;
      check('at 09:25 the 09:30 call-back is first in the queue (T1, "Call-back Eilidh asked for, 09:30")', q.rows[0]?.why_now?.tier === 'T1' && /09:30/.test(q.rows[0].why_now.text), JSON.stringify(q.rows[0]?.why_now));
      await amy.page.goto(`${BASE}/#/today`);
      await amy.page.getByText('Call-backs today').first().waitFor();
      await settle(amy.page, 800);
      await shot(amy.page, 'a18-today-callbacks-1280');
      await mob.page.goto(`${BASE}/#/today`);
      await unlockCurtain(mob.page, AMY.password);
      await mob.page.locator('.ring-next-card').waitFor();
      await settle(mob.page, 800);
      await shot(mob.page, 'a19-today-callbacks-390');
    });

    // ============================================================ Finish these (lock safety net) + owner lock break
    current = 'lock';
    await step('finish these', amy.page, async () => {
      await amy.page.goto(`${BASE}/#/next?lead=${ids.finishThese}`);
      await amy.page.getByRole('heading', { name: new RegExp(NAME.finishThese) }).waitFor();
      await amy.page.getByRole('button', { name: /^Call 07700/ }).click();
      await settle(amy.page, 500);
      const d0 = await leadOf('finishThese');
      check('a dial holds the lock for 10 minutes', d0.lead.lock && d0.lead.lock.user.name === 'Amy');
      await amy.page.goto(`${BASE}/#/today`);
      setV('2026-11-16T09:37:00.000Z');
      await wakeApis();
      const r = cron('minute');
      check('minute cron at +11 min: the dial has no outcome → Finish these, lock released', (r.dials_no_outcome >= 1 || r.locks_expired >= 1), JSON.stringify(r));
      const t = (await amyApi.get('/api/finish-these')).json;
      check('Amy\'s Finish these lists the person', t.rows.some((x) => x.lead.id === ids.finishThese), t.rows.map((x) => x.lead.name).join(','));
      const d1 = await leadOf('finishThese');
      check('the lock is released after 10 minutes', !d1.lead.lock);
      await amy.page.goto(`${BASE}/#/today`);
      await amy.page.getByText(/Finish these/).first().waitFor({ timeout: 8000 });
      await settle(amy.page, 600);
      await shot(amy.page, 'a24-today-finish-these-1280');
      // Log it: the call opens on that dial (no "press Call first", no second ring) and the outcome clears it.
      await amy.page.locator('.prow', { hasText: NAME.finishThese }).getByRole('link', { name: 'Log it' }).first().click();
      await amy.page.getByRole('heading', { name: new RegExp(NAME.finishThese) }).waitFor();
      await amy.page.getByText(/log what happened/).first().waitFor({ timeout: 8000 });
      check('Log it opens the call on its dial: "rang 09:26, log what happened", the pad is live', (await amy.page.getByText(/Press Call first/).count()) === 0);
      await amy.page.keyboard.press('1');
      await amy.page.locator('.toast').getByText(new RegExp(`${FIRSTN('finishThese')} · No answer logged`)).waitFor({ timeout: 8000 });
      if (await amy.page.locator('.layer').count()) await amy.page.keyboard.press('Escape');
      const ft = (await amyApi.get('/api/finish-these')).json;
      check('… and Finish these is cleared (the same dial, not a new one)', !ft.rows.some((x) => x.lead.id === ids.finishThese), ft.rows.map((x) => x.lead.name).join(','));
      const dl = sqlVal(`SELECT CONCAT(COUNT(*), ':', SUM(status = 'logged')) FROM dial WHERE lead_id = (SELECT id FROM \`lead\` WHERE public_id = '${ids.finishThese}')`);
      check('one dial for that call, now logged', dl === '1:1', dl);
    });
    await step('owner breaks a lock', hz.page, async () => {
      await amy.page.goto(`${BASE}/#/next?lead=${ids.cbLater}`);
      await amy.page.getByRole('heading', { name: new RegExp(NAME.cbLater) }).waitFor();
      await hz.page.goto(`${BASE}/#/p/${ids.cbLater}`);
      check('Hamza\'s laptop idle for 30+ minutes shows the curtain; his password unlocks it', await unlockCurtain(hz.page, OWNER.password));
      await hz.page.getByRole('button', { name: 'Break lock' }).click();
      await hz.page.locator('.toast').getByText('Lock broken. Logged.').waitFor();
      const d = await leadOf('cbLater');
      check('owner lock-break releases Amy\'s hold (logged)', !d.lead.lock);
      // Hamza takes the call himself; Amy's screen finds out on her next write.
      await hz.page.getByRole('button', { name: 'Call', exact: true }).click();
      await hz.page.getByRole('heading', { name: new RegExp(NAME.cbLater) }).waitFor();
      await amy.page.keyboard.press('1');
      await amy.page.getByText('Rang from another phone?').waitFor();
      await amy.page.getByRole('button', { name: 'Yes, log it' }).click();
      await amy.page.getByText(/Your hold on .* ran out/).first().waitFor({ timeout: 8000 });
      check('Amy\'s next write is refused (409 lock_held): "Your hold on … ran out", nothing logged twice', true);
      await shot(amy.page, 'a24b-lock-broken-1280');
      await amy.page.goto(`${BASE}/#/today`);
      await hz.page.goto(`${BASE}/#/today`);
    });

    // ============================================================ Overview + Claude heartbeat late → back
    current = 'overview';
    await step('overview', hz.page, async () => {
      await visit(hz.page, '/overview', OWNER.password);
      await hz.page.locator('.tiles.four').waitFor();
      await settle(hz.page, 800);
      await shot(hz.page, 'a25-overview-1280');
      const ov = await owner.get('/api/overview');
      const size = JSON.stringify(ov.json).length;
      check('Overview payload under 4 KB', size < 4096, `${size} bytes`);
      check('4 tiles; tile 2 "Waiting for ad data"', ov.json.tiles.length === 4 && ov.json.tiles[1].value === null && /Waiting for ad data/.test(ov.json.tiles[1].sub || ''));
      check('the UI shows 4 tiles and "Waiting for ad data"', (await hz.page.locator('.tiles.four .tile').count()) === 4 && await hz.page.getByText('Waiting for ad data').isVisible());
      check('Needs you has Ask Hamza (Ailsa\'s was undone) and the Dentally error', ov.json.needs_you.some((f) => f.kind === 'dentally_error'), ov.json.needs_you.map((f) => f.kind).join(','));
      const shownTotal = ((await hz.page.locator('#ny-h + .tnum').textContent().catch(() => '')) || '').trim();
      check('the Needs you count shown is needs_you_total (not the shortened list)', shownTotal === String(ov.json.needs_you_total), `shown ${shownTotal}, total ${ov.json.needs_you_total}, list ${ov.json.needs_you.length}`);
      check('Team today table lists Amy with dials', ov.json.team_now.some((t) => t.user.name === 'Amy' && t.dialled >= 1), JSON.stringify(ov.json.team_now).slice(0, 200));
      check('Claude line: checked at the last run', /Claude/.test(JSON.stringify(ov.json.claude)), JSON.stringify(ov.json.claude).slice(0, 140));
      const hzMob = await newCtx({ width: 390, height: 844 }, 'hamza-mobile');
      await signIn(hzMob.page, OWNER, ownerSecret);
      await hzMob.page.locator('.tiles').first().waitFor({ timeout: 10000 });
      await settle(hzMob.page, 800);
      await shot(hzMob.page, 'a26-overview-390');
      await hzMob.ctx.close();
    });
    current = 'heartbeat';
    await step('Claude heartbeat late → flag → back', hz.page, async () => {
      setV('2026-11-16T10:25:00.000Z'); // 80 minutes after the 09:05 run started
      const r = cron('minute');
      const idle = await owner.get('/api/shell');
      const ul = await owner.post('/api/auth/unlock', { password: OWNER.password });
      await amyApi.post('/api/auth/unlock', { password: AMY.password });
      check('after 30+ idle minutes the session answers 401 idle_locked, and the password unlocks it', idle.status === 401 && idle.json?.code === 'idle_locked' && ul.status === 200, `${idle.status} ${idle.json?.code} → ${ul.status}`);
      const sh = (await owner.get('/api/shell')).json;
      check('no run for 75+ minutes: the minute cron raises "Claude down"', String(r.claude_down) !== 'ok' && sh.claude.heartbeat === 'late', `${JSON.stringify(r.claude_down)} · ${JSON.stringify(sh.claude)}`);
      const ov = (await owner.get('/api/overview')).json;
      check('Overview Needs you leads with Claude down', ov.needs_you[0]?.kind === 'claude_down', ov.needs_you.map((f) => f.kind).join(','));
      await visit(hz.page, '/overview', OWNER.password);
      await hz.page.getByText(/Claude hasn't checked in|Claude down|hasn.t checked/i).first().waitFor({ timeout: 8000 });
      await shot(hz.page, 'a27-overview-claude-down-1280');
      const run2 = await claude('POST', '/api/v1/runs', {});
      const ov2 = (await owner.get('/api/overview')).json;
      check('the next run start closes the Claude down flag', run2.status === 200 && !ov2.needs_you.some((f) => f.kind === 'claude_down'), ov2.needs_you.map((f) => f.kind).join(','));
      await claude('POST', `/api/v1/runs/${run2.json.run_id}/finish`, { counts: {}, errors: [], next_expected_at: '2026-11-16T12:00:00.000Z' });
    });

    // ============================================================ the direct Meta link (META_INTEGRATION Phase A + lead quality)
    // Everything against the fake Graph server (api/tests/fake_graph): nothing reaches Meta. The staged instance
    // (env test) gets meta.graph_base pointing at it; the owner sets the connection up through the API.
    current = 'meta';
    let fakeGraph = null;
    await step('meta link', hz.page, async () => {
      setV('2026-11-16T10:40:00.000Z');
      await wakeApis();
      const FAKE_DIR = join(tmp, 'fake-graph');
      mkdirSync(FAKE_DIR, { recursive: true });
      const FAKE_PORT = PORT + 1;
      const fakeEnv = { ...process.env, KD_FAKE_GRAPH_DIR: FAKE_DIR };
      execFileSync('php', ['-r', `require '${join(CRM, 'api', 'tests', 'fake_graph', 'FakeGraph.php')}'; KDTest\\FakeGraph::reset();`], { env: fakeEnv });
      fakeGraph = spawn('php', ['-S', `127.0.0.1:${FAKE_PORT}`, join(CRM, 'api', 'tests', 'fake_graph', 'router.php')], { env: fakeEnv, stdio: 'ignore' });
      for (let i = 0; i < 50; i++) { try { await fetch(`http://127.0.0.1:${FAKE_PORT}/v27.0/me`); break; } catch { /* starting */ } await sleep(100); }
      const stateFile = join(FAKE_DIR, 'fake-graph-state.json');
      // PHP writes an empty map as [] : make the maps objects, or JSON.stringify drops string keys set on an array.
      const fg = () => { const o = JSON.parse(readFileSync(stateFile, 'utf8')); for (const k of ['tokens', 'leads', 'subscribed', 'fail']) if (Array.isArray(o[k])) o[k] = {}; return o; };
      const fgSave = (x) => writeFileSync(stateFile, JSON.stringify(x));
      const fgLog = () => readFileSync(join(FAKE_DIR, 'fake-graph.log'), 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l));
      const fgToken = (type) => {
        const t = `TEST_${type.toLowerCase()}_${randomBytes(12).toString('hex')}`;
        const x = fg();
        x.tokens[t] = { type, valid: true, scopes: type === 'CAPI' ? [] : ['leads_retrieval', 'pages_show_list', 'pages_read_engagement', 'pages_manage_metadata', 'pages_manage_ads', 'ads_read', 'ads_management', 'business_management'], expires_at: 0 };
        x.handed_out.push(t);
        fgSave(x);
        return t;
      };
      const secretFile = join(STAGED, 'config', 'secret.php');
      execFileSync('php', ['-r', `$f=$argv[1]; $c=require $f; $c['meta']=['graph_base'=>$argv[2],'signup_lock_wait'=>2]; file_put_contents($f,'<?php return '.var_export($c,true).';'); chmod($f,0600);`, secretFile, `http://127.0.0.1:${FAKE_PORT}`]);
      await sleep(2200); // file times: OPcache must see a newer mtime than the cached secret.php (revalidate_freq is 0 here)
      const st0 = fg();
      const PAGE = '900000000000101';
      const FORM = '3049644222050365';
      const TEST_FORM = '900000000000201';
      // The owner's set-up (CONTRACT §17.3), each change behind a re-auth.
      await owner.post('/api/auth/reauth', { code: await freshTotp(ownerSecret) });
      const s1 = await owner.put('/api/meta/secrets/app_secret', { value: st0.app.secret });
      const s2 = await owner.put('/api/meta/secrets/system_user_token', { value: fgToken('SYSTEM_USER') });
      const disc = await owner.post('/api/meta/discover', {});
      check('owner: app secret and system user token saved (hint only), Find my Page and forms keeps only the Kirkcaldy Page',
        s1.status === 200 && s2.status === 200 && !JSON.stringify(s1.json).includes(st0.app.secret) && disc.json?.page?.id === PAGE && disc.json?.hidden?.pages === 1, `${s1.status} ${s2.status} ${JSON.stringify(disc.json).slice(0, 160)}`);
      let ver = (await owner.get('/api/meta/status')).json.version;
      const as = await owner.put('/api/meta/assets', { app_id: '900000000000001', page_id: PAGE, forms: [{ id: FORM, mode: 'live' }, { id: TEST_FORM, mode: 'test' }], version: ver });
      const vt = (await owner.post('/api/meta/verify-token', {})).json?.verify_token;
      const hs = await fetch(`${BASE}/api/meta/webhook?hub.mode=subscribe&hub.verify_token=${vt}&hub.challenge=2718281828`, { headers: { 'X-KD-Test-Now': vnow().toISOString() } });
      const hsBody = await hs.text();
      const sub = await owner.post('/api/meta/subscribe', {});
      ver = (await owner.get('/api/meta/status')).json.version;
      const on = await owner.patch('/api/meta/settings', { meta_leads_live: true, version: ver });
      await owner.put('/api/meta/secrets/capi_token', { value: fgToken('CAPI') });
      ver = (await owner.get('/api/meta/status')).json.version;
      const capiOn = await owner.patch('/api/meta/settings', { meta_capi_enabled: true, version: ver });
      check('owner: forms Live/Test, verify handshake, Page subscribed (leadgen), instant sign-ups on, lead quality on',
        as.status === 200 && hs.status === 200 && hsBody === '2718281828' && sub.json?.subscribed_fields?.join() === 'leadgen' && on.status === 200 && capiOn.status === 200,
        `${as.status} ${hs.status} ${sub.status} ${on.status} ${capiOn.status}`);
      cron('minute'); // the health check and the (empty) lead-quality backfill: the import carried no Meta lead ids
      // A Facebook form sign-up: Meta's webhook carries ids only; the minute cron reads the lead from Graph.
      const LID = '7310000000004242';
      const createdIso = vnow().toISOString().replace(/\.\d{3}Z$/, '+0000');
      const x = fg();
      x.leads[LID] = { id: LID, created_time: createdIso, ad_id: '120200000000001', ad_name: 'Ad A', form_id: FORM, platform: 'fb', is_organic: false,
        field_data: [{ name: 'full_name', values: ['Morven Tulloch'] }, { name: 'phone_number', values: ['+447700900290'] }, { name: 'email', values: ['morven.accept@example.test'] }, { name: 'post_code', values: ['KY1 2XX'] }],
        custom_disclaimer_responses: [] };
      fgSave(x);
      const t = Math.floor(vnow().getTime() / 1000);
      const raw = `{"object":"page","entry":[{"id":"${PAGE}","time":${t},"changes":[{"field":"leadgen","value":{"ad_id":120200000000001,"form_id":${FORM},"leadgen_id":${LID},"created_time":${t},"page_id":${PAGE},"adgroup_id":120200000000001}}]}]}`;
      const sig = createHmac('sha256', st0.app.secret).update(raw).digest('hex');
      const post = (body, signature) => fetch(`${BASE}/api/meta/webhook`, { method: 'POST', body, headers: { 'Content-Type': 'application/json', 'X-Hub-Signature-256': `sha256=${signature}`, 'X-KD-Test-Now': vnow().toISOString() } });
      const badSig = await post(raw, '0'.repeat(64));
      const wh = await post(raw, sig);
      const whBody = await wh.text();
      check('a badly signed webhook is refused (403); the signed one answers 200 EVENT_RECEIVED; nothing is created by the request itself',
        badSig.status === 403 && wh.status === 200 && whBody === 'EVENT_RECEIVED' && sqlVal(`SELECT COUNT(*) FROM \`lead\` WHERE meta_lead_id = '${LID}'`) === '0', `${badSig.status} ${wh.status} ${whBody}`);
      setV('2026-11-16T10:41:00.000Z');
      const rep = cron('minute');
      const leadId = sqlVal(`SELECT public_id FROM \`lead\` WHERE meta_lead_id = '${LID}'`);
      check('within the minute cron she is in Lead Desk: Facebook, meta_form consent, the form id, the ad', rep.meta_leads_upserted === 1 && /^[0-9A-Z]{26}$/.test(leadId)
        && sqlVal(`SELECT CONCAT(source, '|', consent_source, '|', consent_text_version, '|', ad_name) FROM \`lead\` WHERE meta_lead_id = '${LID}'`) === `facebook|meta_form|${FORM}|Ad A`, JSON.stringify(rep).slice(0, 220));
      const ob = sqlVal(`SELECT GROUP_CONCAT(CONCAT(action, ':', status, ':', COALESCE(cancel_reason, '')) ORDER BY id) FROM outbox WHERE lead_id = (SELECT id FROM \`lead\` WHERE meta_lead_id = '${LID}')`);
      check('no opener from Lead Desk: the sheet sends it (the one-text slot taken as opener_sent_by_sheet, no C1)', ob === 'send_text:cancelled:opener_sent_by_sheet', ob);
      // Claude's sheet row for the same sign-up, about 15 minutes later.
      setV('2026-11-16T10:55:00.000Z');
      await wakeApis();
      const up = await claude('POST', '/api/v1/leads:upsert', { leads: [{ ref: 'sheet:901', meta_lead_id: LID, sheet_row: 901, signed_up_at: vnow().toISOString().replace(/T.*/, 'T10:40:00Z'), source: 'facebook', ad_name: 'Ad A',
        name: 'Morven Tulloch', phone: '07700 900290', email: 'morven.accept@example.test', postcode: 'KY1 2XX', consent: { source: 'meta_form', at: '2026-11-16T10:40:00Z' } }] });
      const res = up.json?.results?.[0] || {};
      check('Claude\'s sheet row with the same meta_lead_id matches her: no duplicate person', up.status === 200 && res.id === leadId && ['updated', 'unchanged'].includes(res.result)
        && sqlVal(`SELECT COUNT(*) FROM \`lead\` WHERE meta_lead_id = '${LID}' OR sheet_row = 901`) === '1', JSON.stringify(up.json).slice(0, 200));
      const claim = await claude('POST', '/api/v1/outbox/claim', { limit: 100, actions: ['send_email', 'send_text'] });
      check('no second opener: Claude\'s claim has no first email or text for her', claim.status === 200 && !claim.json.items.some((i) => i.lead_id === leadId), JSON.stringify(claim.json).slice(0, 160));
      // Lead quality to Meta: "Signed up" went in that cron run; details taken now → "Details complete" in the next.
      const p = (await amyApi.get(`/api/leads/${leadId}`)).json;
      const ds = await amyApi.post(`/api/leads/${leadId}/details`, { version: p.lead.version, confirmed_read_back: true, source: 'staff_form',
        persons: [{ id: p.persons[0].id, role: 'main', first_name: 'Morven', last_name: 'Tulloch', dob: '1986-03-14', address_line1: '9 Example Brae', postcode: 'KY1 2XX' }] });
      setV('2026-11-16T10:56:00.000Z');
      cron('minute');
      const events = fgLog().filter((e) => e.method === 'POST' && /\/events$/.test(e.path)).flatMap((e) => e.body.data);
      const mine = events.filter((e) => String(e.user_data?.lead_id) === LID);
      check('lead quality: "Signed up" and then "Details complete" reached the fake Graph server for her', ds.status === 200 && mine.map((e) => e.event_name).join(',') === 'Signed up,Details complete', `${ds.status} ${mine.map((e) => e.event_name).join(',')}`);
      const shapeOk = events.every((e) => Object.keys(e).sort().join() === 'action_source,custom_data,event_id,event_name,event_time,user_data'
        && Object.keys(e.user_data).join() === 'lead_id' && Number.isInteger(e.user_data.lead_id) && e.action_source === 'system_generated'
        && e.custom_data.event_source === 'crm' && e.custom_data.lead_event_source === 'Kirkcaldy Lead Desk');
      const wire = readFileSync(join(FAKE_DIR, 'fake-graph.log'), 'utf8');
      check('ONLY the lead id and the stage go to Meta: no name, number, email, date of birth or address on the wire',
        events.length >= 2 && shapeOk && !/Morven|Tulloch|7700|morven\.accept|1986|Example Brae|KY1/.test(wire.split('\n').filter((l) => l.includes('/events')).join('\n')), `${events.length} events`);
      const calls = fgLog();
      check('everything went to the fake Graph server on 127.0.0.1 (v27.0 paths only), and never a message send', calls.length > 0 && calls.every((c) => c.path.startsWith('/v27.0/')) && !calls.some((c) => /\/messages$/.test(c.path)), `${calls.length} calls`);
      // The owner's screen.
      await visit(hz.page, '/settings/meta', OWNER.password);
      await hz.page.getByRole('heading', { name: 'Keys' }).waitFor();
      await settle(hz.page, 600);
      const lights = await hz.page.locator('ul[aria-label="Lights"] li').allTextContents();
      check('Settings › Meta connection: instant sign-ups, keys and lead quality all Working', ['Instant sign-ups', 'Keys', 'Lead quality to Meta'].every((l) => lights.some((t) => t.startsWith(l) && /Working/.test(t))), lights.map((t) => t.slice(0, 40)).join(' | '));
      await shot(hz.page, 'a33-settings-meta-1280');
      await visit(hz.page, `/p/${leadId}`, OWNER.password);
      await hz.page.getByRole('heading', { name: /Morven Tulloch/ }).waitFor();
      check('her person page: a normal Facebook sign-up', true);
    });
    if (fakeGraph) fakeGraph.kill();

    // ============================================================ #8 the audit log shows all of the above
    current = 'A8';
    await step('audit log', hz.page, async () => {
      const all = [];
      let before = '';
      for (let i = 0; i < 40; i++) {
        const r = (await owner.get(`/api/audit?limit=50${before ? `&before=${before}` : ''}`)).json;
        all.push(...r.items);
        if (!r.next_before) break;
        before = r.next_before;
      }
      const acts = new Set(all.map((a) => a.action));
      const need = {
        'install + owner + 2FA': ['install', 'user_create', 'totp_enable'],
        'sign-ins': [/login/],
        'house rules ack': [/rules_ack/],
        'invite link': [/invite|link_create/],
        'import as Claude': [/import/],
        'calling window change': [/setting/],
        'claim + lock': ['lock_claim'],
        'dials': [/dial/],
        'outcomes': [/outcome/],
        'undo': [/undo/],
        'details taken': [/details|person/],
        'DOB Show': ['view_sensitive'],
        'Stop set and undone': [/stop/, /unstop|stop_undo/],
        'lock break': ['lock_break'],
        'Dentally results (Claude)': [/dentally/],
      };
      const missing = [];
      for (const [label, pats] of Object.entries(need)) {
        for (const p of pats) if (![...acts].some((a) => (p instanceof RegExp ? p.test(a) : a === p))) missing.push(`${label} (${p})`);
      }
      check(`audit has every acceptance write (${all.length} entries, ${acts.size} kinds)`, missing.length === 0, missing.length ? `missing: ${missing.join('; ')} · have: ${[...acts].sort().join(',')}` : [...acts].sort().join(','));
      const claudeRows = all.filter((a) => a.actor_type === 'claude');
      check('Claude\'s writes are audited as actor_type claude', claudeRows.length > 30, `${claudeRows.length}`);
      const pii = JSON.stringify(all);
      check('audit entries never show personal values (hidden fields)', !/1984-08-12|14 Example Road|07700 900/.test(pii));
      const lockTok = all.flatMap((a) => a.changes || []).filter((c) => c.field === 'lock_token');
      check('lock tokens are hidden in the audit viewer too', lockTok.length > 0 && lockTok.every((c) => c.hidden === true), `${lockTok.length} lock_token changes`);
      const v = (await owner.get('/api/audit/verify')).json;
      check('the hash chain verifies end to end', v.ok === true && v.checked === all.length, JSON.stringify(v));
      await visit(hz.page, '/audit', OWNER.password);
      await hz.page.locator('table.dt tbody tr').first().waitFor();
      await hz.page.getByRole('button', { name: 'Verify the chain' }).click();
      await hz.page.getByText(/Chain checked/).waitFor();
      await shot(hz.page, 'a28-audit-1280');
      check('owner audit viewer lists entries and Verify passes', true);
      const ra = (await amyApi.get('/api/audit')).status;
      check('reception cannot read the audit log (403)', ra === 403, ra);
    });

    // A last round of screenshots of the key screens.
    current = null;
    await step('screens', amy.page, async () => {
      await amy.page.goto(`${BASE}/#/people`);
      await unlockCurtain(amy.page, AMY.password);
      await amy.page.locator('table.dt').waitFor();
      await settle(amy.page, 600);
      await shot(amy.page, 'a29-people-1280');
      // No sideways page scroll on People at laptop widths (the Lists rail only from 1440px).
      const sideways = [];
      for (const w of [1024, 1280, 1366]) {
        await amy.page.setViewportSize({ width: w, height: 720 });
        await settle(amy.page, 300);
        const over = await amy.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        if (over > 0) sideways.push(`${w}px: ${over}px`);
      }
      await amy.page.setViewportSize({ width: 1280, height: 800 });
      check('People fits 1024, 1280 and 1366px without sideways scrolling', sideways.length === 0, sideways.join(', '));
      await mob.page.goto(`${BASE}/#/people`);
      await unlockCurtain(mob.page, AMY.password);
      await settle(mob.page, 900);
      const mOver = await mob.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      check('People fits 390px (the header wraps)', mOver <= 0, `${mOver}px`);
      const rowTimes = await mob.page.locator('.prow .meta.tnum').allTextContents();
      check('phone rows show the next step\'s words ("Ring now"), never a bare clock time', rowTimes.length > 0 && !rowTimes.some((t) => /^\d\d:\d\d$/.test(t.trim())), rowTimes.slice(0, 4).join(' | '));
      await shot(mob.page, 'a30-people-390');
      await mob.page.goto(`${BASE}/#/p/${ids.family}`);
      await unlockCurtain(mob.page, AMY.password);
      await mob.page.getByRole('heading', { name: new RegExp(NAME.family) }).waitFor();
      await settle(mob.page, 600);
      await shot(mob.page, 'a31-person-390');
      await mob.page.goto(`${BASE}/#/next`);
      await mob.page.getByRole('heading', { name: /Ring next/ }).waitFor();
      await settle(mob.page, 800);
      await shot(mob.page, 'a32-ringnext-390');
    });
  } catch (e) {
    failed++;
    results.push(`FAIL  exception: ${e.stack || e.message}`);
  } finally {
    current = 'security';
    const lives = [];
    for (const { page, label } of pages) {
      const r = await page.evaluate(() => [...(window.__toastLog || []), ...((window.__toastOpen && window.__toastOpen()) || [])]).catch(() => []);
      for (const t of r) lives.push({ ...t, label });
    }
    const stuck = lives.filter((t) => t.ms > 12000);
    check('every toast leaves after its time (5 s, or 10 s with Undo)', lives.length > 0 && stuck.length === 0, `${lives.length} toasts; stuck: ${stuck.slice(0, 4).map((t) => `[${t.label}] ${t.text} ${Math.round(t.ms / 1000)}s`).join(' | ')}`);
    check('no console errors under the real CSP', consoleErrors.length === 0, consoleErrors.slice(0, 5).join(' || '));
    const other = outbound.filter((u) => !/^https:\/\/wa\.me\//.test(u));
    check('no request left 127.0.0.1: the one wa.me tab was aborted, nothing else was even tried', other.length === 0 && outbound.length <= 1, [...new Set(outbound)].slice(0, 5).join(', '));
    check('no CSRF or Origin failures from the front end', csrfFailures.length === 0, csrfFailures.slice(0, 5).join(', '));
    const phpErr = existsSync(phpLog) ? readFileSync(phpLog, 'utf8').split('\n').filter((l) => /PHP (Warning|Fatal|Notice|Deprecated)/.test(l)) : [];
    check('no PHP warnings in the server log', phpErr.length === 0, phpErr.slice(0, 3).join(' | '));
    const appLogDir = join(STAGED, 'storage', 'logs');
    const appErr = existsSync(appLogDir) ? readdirSync(appLogDir).flatMap((f) => readFileSync(join(appLogDir, f), 'utf8').split('\n')).filter((l) => /"level":"(error|critical)"/.test(l)) : [];
    check('no errors in storage/logs', appErr.length === 0, appErr.slice(0, 2).join(' | '));
    if (bad.length) console.log('4xx/5xx seen (some are expected refusals):\n  ' + bad.slice(0, 60).join('\n  '));
    if (browser) await browser.close().catch(() => {});
    if (php) php.kill();
    if (!process.env.KD_ACCEPT_KEEP) {
      try { mariadb(`DROP DATABASE IF EXISTS ${DB.name};`); } catch { /* fine */ }
      rmSync(tmp, { recursive: true, force: true });
    } else console.log(`kept: ${tmp} and database ${DB.name}`);
    console.log(results.join('\n'));
    console.log('\nAcceptance items:');
    for (const [k, label] of Object.entries(ITEM_NAMES)) {
      const it = items[k];
      console.log(`  ${it ? (it.pass ? 'PASS' : 'FAIL') : 'NOT RUN'}  ${label}${it ? ` (${it.n} checks)` : ''}`);
    }
    console.log(`\n${results.length - failed} passed, ${failed} failed`);
    process.exit(failed ? 1 : 0);
  }
})();
