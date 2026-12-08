// Playwright smoke run of the Monday front end against the contract-shaped mock API (tests/mock-api.mjs).
// - Static files come from the real PHP dev router (api/dev/router.php), so the page CSP is the real one:
//   any inline script/style or eval would show up as a console error and fail the run.
// - Every request that isn't to 127.0.0.1 is aborted and recorded (no real services, ever: wa.me, tel:, Google…).
// - Screenshots at 390px and 1280px go to web/screenshots/.
// Run: npm run build && node tests/smoke.mjs
import { createRequire } from 'node:module';
import { spawn } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { createServer } from 'node:net';
import { join } from 'node:path';
import { createMock } from './mock-api.mjs';

// 7 Dec: newer Playwright evaluates waitForFunction as a string, which the CRM's CSP blocks; poll with evaluate instead.
async function waitFn(page, fn, arg, opts = {}) {
  const end = Date.now() + (opts.timeout ?? 30000);
  for (;;) {
    if (await page.evaluate(fn, arg).catch(() => false)) return true;
    if (Date.now() > end) throw new Error('waitFn timed out');
    await new Promise((r) => setTimeout(r, 100));
  }
}


// Playwright is preinstalled globally in this container (never reinstalled here); resolve it via require.
const require = createRequire(import.meta.url);
const { chromium } = (() => { try { return require('playwright'); } catch { return require('/opt/node22/lib/node_modules/playwright'); } })();

const WEB = new URL('..', import.meta.url).pathname;
const API = join(WEB, '..', 'api');
const SHOTS = join(WEB, 'screenshots');
const PORT = Number(process.env.KD_SMOKE_PORT || 8093);
const BASE = `http://127.0.0.1:${PORT}`;
mkdirSync(SHOTS, { recursive: true });

const results = [];
let failed = 0;
const check = (name, cond, extra = '') => { results.push(`${cond ? 'PASS' : 'FAIL'}  ${name}${extra ? ` (${extra})` : ''}`); if (!cond) failed++; };
// Pick (ui/kit.tsx) stands in for <select> (the iPhone picker is white): list its options, or choose one by value / { label }.
const pickOpts = async (ctl) => { await ctl.click(); const lb = ctl.page().locator('.pick-pop'); const t = await lb.getByRole('option').allTextContents(); await ctl.page().keyboard.press('Escape'); await lb.waitFor({ state: 'detached' }); return t; };
const choose = async (ctl, v) => { await ctl.click(); const lb = ctl.page().locator('.pick-pop'); await (typeof v === 'string' ? lb.locator(`[data-v="${v}"]`) : lb.getByRole('option', { name: v.label, exact: true })).click(); };

// Another checkout's server on this port would be tested instead of this one (silently: php -S just fails to bind).
await new Promise((ok) => { const s = createServer(); s.once('error', () => { console.error(`Port ${PORT} is already in use (another checkout's test server?). Set KD_SMOKE_PORT to a free port.`); process.exit(2); }); s.listen(PORT, '127.0.0.1', () => s.close(ok)); });
const cfg = mkdtempSync(join(tmpdir(), 'kd-fe-'));
const php = spawn('php', ['-S', `127.0.0.1:${PORT}`, join(API, 'dev/router.php')], { env: { ...process.env, KD_CONFIG_DIR: cfg, KD_WEB_DIST: join(WEB, 'dist') }, stdio: 'ignore' });
await new Promise((r) => setTimeout(r, 700));

const browser = await chromium.launch();
const outbound = [];
let lastPage = null;
const consoleErrors = [];

/** V1.2 C4 (verifier): every visible control in `scope` shorter than `min` px: "label 22px". */
async function shortTargets(page, scope, min) {
  return page.evaluate(([sel, m]) => [...document.querySelectorAll(`${sel} button, ${sel} [role=button], ${sel} .pick, ${sel} a.ds-btn, ${sel} select`)]
    .map((e) => (e.matches('.ds-fchip>.pick') ? e.parentElement : e)) // the chip is the tap target round its invisible picker
    .filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).visibility !== 'hidden' && r.height < m - 0.5; })
    .map((e) => `${(e.getAttribute('aria-label') || e.textContent || e.className).trim().slice(0, 30)} ${Math.round(e.getBoundingClientRect().height)}px`), [scope, min]);
}

async function newPage(viewport, mock, { sw = 'block' } = {}) {
  const phone = viewport.width < 600;
  const ctx = await browser.newContext({
    viewport, deviceScaleFactor: phone ? 2 : 1, isMobile: phone, hasTouch: phone, serviceWorkers: sw, locale: 'en-GB', timezoneId: 'Europe/London',
  });
  await ctx.route('**/*', (r) => {
    const u = r.request().url();
    if (u.startsWith(BASE)) return r.fallback();
    outbound.push(u);
    return r.abort();
  });
  if (mock) await ctx.route(`${BASE}/api/**`, (r) => mock.handle(r));
  openCtx.add(ctx);
  const page = await ctx.newPage();
  lastPage = page;
  page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource: the server responded with a status of (40[01349]|409|422|501)/.test(m.text())) consoleErrors.push(`[${viewport.width}] ${m.text()}`); });
  page.on('pageerror', (e) => consoleErrors.push(`[${viewport.width}] pageerror ${e.message}`));
  return { ctx, page };
}
/** Visible elements whose background (own, ::before or ::after) is a gold: a fill shade or an accent value.
 *  §11.1 / GOLD.md: at most one per screen, and it is the main action (accents are lines, markers, numerals). */
const golds = (page) => page.evaluate(() => {
  const g = new Set(['rgb(138, 106, 44)', 'rgb(118, 90, 36)', 'rgb(96, 73, 32)', 'rgb(145, 113, 48)', 'rgb(122, 93, 38)', // light fill
    'rgb(201, 164, 92)', 'rgb(214, 184, 122)', 'rgb(179, 143, 72)', 'rgb(184, 147, 76)', // dark fill
    'rgb(128, 98, 40)', 'rgb(155, 118, 41)', 'rgb(184, 150, 79)', 'rgb(195, 163, 99)', 'rgb(211, 176, 106)', // accents
    'rgb(132, 102, 41)', 'rgb(101, 76, 26)', 'rgb(201, 169, 98)', // the approved palette (design-mocks/style.css, Dec 2026)
    'rgb(106, 81, 32)', 'rgb(97, 74, 29)', 'rgb(94, 72, 28)', 'rgb(80, 61, 24)', 'rgb(101, 77, 27)']); // sage palette: gold darkened for contrast
  return [...document.querySelectorAll('body *')].filter((e) => {
    const s = getComputedStyle(e);
    // A gold fill is a gold background colour, or a gradient between golds (the approved primary button).
    const gold = (x) => g.has(x.backgroundColor) || [...(x.backgroundImage || '').matchAll(/rgb\([^)]*\)/g)].some((m) => g.has(m[0]));
    if (s.visibility === 'hidden' || ![s, getComputedStyle(e, '::before'), getComputedStyle(e, '::after')].some(gold)) return false;
    // The signed-in person's initial in the navy menu is a gold disc in the approved design (identity, not an action).
    if (e.matches('.ds-avatar.on-navy')) return false;
    const r = e.getBoundingClientRect();
    return r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < innerHeight;
  }).map((e) => (e.textContent || '').trim().slice(0, 40));
});
// Gold accents (GOLD.md), as computed rgb(): [light, dark]. The line and on-chrome golds are the same in both themes.
// Since the approved redesign (design-mocks/style.css, Dec 2026) the light values are --gold-ink #76591F, --gold #846629 and
// --gold-line #C9A962; the old values stay listed for the screens that still use them.
const GOLD = { ink: ['rgb(128, 98, 40)', 'rgb(211, 176, 106)', 'rgb(118, 89, 31)', 'rgb(101, 77, 27)'], num: ['rgb(155, 118, 41)', 'rgb(211, 176, 106)', 'rgb(132, 102, 41)', 'rgb(106, 81, 32)'], line: ['rgb(184, 150, 79)', 'rgb(201, 169, 98)'], chrome: ['rgb(195, 163, 99)', 'rgb(201, 169, 98)'] };
const isGold = (kind, c) => GOLD[kind].includes(c);
/** A pseudo-element read with css(…, ['content', 'display', …], '::before') is actually drawn. */
const drawn = (p) => !!p.content && p.content !== 'none' && p.content !== 'normal' && p.display !== 'none';
/** Chosen computed properties of the first match, or of its ::before / ::after. */
const css = (page, sel, props, pseudo = null) => page.evaluate(([s, p, ps]) => {
  const e = document.querySelector(s); if (!e) return {};
  const c = getComputedStyle(e, ps); return Object.fromEntries(p.map((k) => [k, c[k]]));
}, [sel, props, pseudo]);
/** WCAG contrast of an element's text against the first opaque background behind it, with its computed size and weight. */
const goldText = (page, sel) => page.evaluate((s) => {
  const e = document.querySelector(s); if (!e) return { r: 0, px: 0, w: 0 };
  const rgb = (c) => c.match(/[\d.]+/g).map(Number);
  const lum = (c) => rgb(c).slice(0, 3).map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }).reduce((a, v, i) => a + v * [0.2126, 0.7152, 0.0722][i], 0);
  let b = e; while (b.parentElement && rgb(getComputedStyle(b).backgroundColor)[3] === 0) b = b.parentElement;
  const cs = getComputedStyle(e), x = lum(cs.color), y = lum(getComputedStyle(b).backgroundColor);
  return { r: +((Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05)).toFixed(2), px: parseFloat(cs.fontSize), w: +cs.fontWeight };
}, sel);
/** WCAG 2.2 AA for text: 4.5:1, or 3:1 when it is large (24px+ regular, 18.66px+ bold). */
const textOk = (t) => t.r >= 4.5 || (t.r >= 3 && (t.px >= 24 || (t.px >= 18.66 && t.w >= 700)));
const goldSmall = async (page, sel, name) => { const t = await goldText(page, sel); check(`gold text readable (4.5:1 or more): ${name}`, t.r >= 4.5, `${t.r}:1 at ${t.px}px`); };
const goldLarge = async (page, sel, name) => { const t = await goldText(page, sel); check(`gold numeral is large text and readable (24px+ and 3:1+, WCAG AA): ${name}`, t.px >= 24 && textOk(t), `${t.r}:1 at ${t.px}px/${t.w}`); };
/** One part of the run: an exception fails that part (with its message and a picture) and the next part still runs. */
const openCtx = new Set();
async function section(name, fn) {
  try { await fn(); } catch (e) {
    failed++;
    results.push(`FAIL  exception in part ${name}: ${e.message.split('\n')[0]}`);
    console.error(e);
    if (lastPage) await lastPage.screenshot({ path: join(SHOTS, `_failure-${name}.png`) }).catch(() => {});
  } finally {
    for (const c of openCtx) await c.close().catch(() => {});
    openCtx.clear();
  }
}
const shot = (page, name) => page.screenshot({ path: join(SHOTS, `${name}.png`), fullPage: false });
const settle = (page, ms = 350) => page.waitForTimeout(ms);
const oneGold = async (page, where) => { const g = await golds(page); check(`one gold: ${where}`, g.length <= 1, g.join(' | ')); };
/** Strips inside the page that scroll sideways (a hidden sideways scroll on a phone, PREMIUM.md §1.2). */
const innerStrips = (page) => page.evaluate(() => [...document.querySelectorAll('#main *')]
  .filter((e) => /(auto|scroll)/.test(getComputedStyle(e).overflowX) && e.scrollWidth > e.clientWidth + 1 && e.tagName !== 'TEXTAREA')
  .map((e) => `${e.tagName.toLowerCase()}.${e.className}`));

try {
  // ------------------------------------------------------------ static checks: headers, manifest, no inline scripts
  {
    const res = await fetch(`${BASE}/`);
    const html = await res.text();
    check('index.html served with the page CSP', (res.headers.get('content-security-policy') || '').includes("script-src 'self'"));
    check('index.html has no inline script', !/<script(?![^>]*src=)/.test(html));
    const man = await fetch(`${BASE}/manifest.webmanifest`);
    const mj = await man.json();
    check('manifest.webmanifest served', man.status === 200 && mj.short_name === 'KD Team' && mj.start_url === '/#/today' && mj.display === 'standalone', `${man.status} ${mj.short_name}`);
    check('manifest has maskable 192 + 512 icons', mj.icons.filter((i) => i.purpose === 'maskable').length === 2);
    const sw = await fetch(`${BASE}/sw.js`);
    const swText = await sw.text();
    check('sw.js never caches /api/', sw.status === 200 && /\(api\|install\|d\)/.test(swText) && !swText.includes('"/api'));
  }

  // ------------------------------------------------------------ A. reception on the laptop (1280)
  await section('A', async () => {
    const mock = createMock();
    const { ctx, page } = await newPage({ width: 1280, height: 800 }, mock);
    await page.goto(BASE + '/');
    await page.waitForURL(/\/login$/);
    await page.getByLabel('Email').waitFor();
    await shot(page, '01-login-1280');
    await oneGold(page, 'login 1280');
    await page.getByLabel('Email').fill('amy@example.test');
    await page.getByLabel('Password', { exact: true }).fill('wrong-password-123');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.getByText('Email or password not right.').waitFor();
    check('wrong password shows the server copy', true);
    await page.getByLabel('Password', { exact: true }).fill('harbour-lantern-oats-71');
    // Keyboard focus shows on the gold main action (a component box-shadow must never cancel the ring).
    const ring = () => page.evaluate(() => { const a = document.activeElement, s = getComputedStyle(a); return `${a.textContent.trim().slice(0, 20)}|${a.matches(':focus-visible')}|${s.outlineStyle} ${s.outlineWidth} ${s.outlineColor}`; });
    const ringOk = (r) => /\|true\|solid 2px rgb\(/.test(r);
    for (let i = 0; i < 4 && !/^Sign in/.test(await page.evaluate(() => document.activeElement?.textContent?.trim() || '')); i++) await page.keyboard.press('Tab');
    const signInRing = await ring();
    check('focus ring: the gold Sign in shows a 2px ink outline when tabbed to', /^Sign in/.test(signInRing) && ringOk(signInRing), signInRing);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.getByText('Before you start: our house rules').waitFor();
    await shot(page, '02-house-rules-1280');
    await page.getByRole('button', { name: "I've read these" }).click();
    // Home is Calls (approved redesign, design-mocks/01-calls): tabs by need, queue, person, script, outcome bar.
    await page.locator('.ds-calls .ds-tabs').waitFor();
    await settle(page, 600);
    check('Calls: six tabs, one per person (All · Date of birth · Address · Family names · Anyone else? · Never asked about family) with counts',
      (await page.locator('.ds-calls .ds-tab').allTextContents()).map((t) => t.replace(/\d+/g, '').trim()).join('|') === 'All|Date of birth|Address|Family names|Anyone else?|Never asked about family'
      && (await page.locator('.ds-calls .ds-tab .c').count()) === 6);
    await page.locator('.ds-hero').waitFor();
    check('Calls: the first person opens by themselves', await page.locator('.ds-hero h2').isVisible());
    { const nm = (await page.locator('.ds-hero h2').textContent()) || ''; const l = mock.leads.find((x) => nm.startsWith(x.name));
      check('Calls: the script asks "best time to call?" only when none is known (E6)', !!l && ((await page.locator('.ds-script').getByText('Ask: best time to call?').count()) > 0) === !(l.best_time || l.next_step?.said), nm); }
    await page.locator('.ds-qrow', { hasText: 'Ewan Keddie' }).click();
    await page.locator('.ds-hero h2', { hasText: 'Ewan Keddie' }).waitFor();
    check('Calls: no best time known: the script says "Ask: best time to call?" (E6)', await page.locator('.ds-script').getByText('Ask: best time to call?').isVisible());
    await page.locator('.ds-qrow', { hasText: 'Morag Baird' }).click();
    await page.locator('.ds-hero h2', { hasText: 'Morag Baird' }).waitFor();
    check('Calls: the staff-only line shows when it is set', (await page.locator('.ds-staff-strip').textContent()).includes('Staff only · Also a patient at Example Dental House'));
    // V1.2 A1 (verifier): with a told-us note, a tracker check, an open question and the staff-only line, the outcome
    // bar is on screen at 1280×800 before any scrolling, right under the Call row.
    { const ob = await page.evaluate(() => { const d = document.querySelector('.ds-detail'); if (d) d.scrollTop = 0; scrollTo(0, 0);
        const o = document.querySelector('.ds-outcome').getBoundingClientRect(), c = document.querySelector('.ds-hero .acts').getBoundingClientRect();
        return { top: Math.round(o.top), bottom: Math.round(o.bottom), h: innerHeight, gap: Math.round(o.top - c.bottom), told: !!document.querySelector('.toldus .tu-checks') && !!document.querySelector('.pf-box[aria-label="Open questions"]') }; });
      check('Calls 1280×800: the outcome bar is on screen before any scroll, right under the Call row (A1)', ob.told && ob.top >= 0 && ob.bottom <= ob.h && ob.gap >= 0 && ob.gap <= 40, JSON.stringify(ob)); }
    // V1.2 F1–F3: "What they've told us" at the top of the card, the inbox line while it is old, the old tracker's check.
    const tu = page.locator('.ds-detail .toldus');
    check('Calls: "Ringing to" says why she is ringing before Call (call-back + what to get + the question they wait on)', await page.locator('.ds-detail .ring-for').isVisible() && /Get their date of birth \+ first line of address/.test(await page.locator('.ds-detail .ring-for').textContent()) && /waiting for an answer/.test(await page.locator('.ds-detail .ring-for').textContent()));
    check('Calls: "What they\'ve told us" shows one card per app (label + rows), no automatic "Updated" line', (await tu.locator('.tu-card', { hasText: 'Sent her address' }).locator('.tu-app.tu-whatsapp').count()) === 1 && !/Updated .* automatically/.test(await tu.textContent()) && !/Claude/.test(await tu.textContent()));
    check('Calls: no "check WhatsApp/Messenger" warning line (Hamza 7 Dec: history only)', !/before ringing/.test(await tu.textContent()));
    check('Calls: the old tracker\'s check shows (F3)', /CONFIRM NAME \(could be Morag Bairdson\)/.test(await tu.locator('.tu-checks').textContent()));
    await tu.getByRole('button', { name: 'Edit' }).click();
    await tu.locator('.tu-row', { hasText: 'Messenger' }).locator('textarea').fill('Asked about NHS');
    await tu.getByRole('button', { name: 'Save' }).click();
    await tu.locator('.tu-err').waitFor();
    check('Calls: a refused line shows the reason in place and keeps the editor open', /wording we never use/.test(await tu.locator('.tu-err').textContent()) && await tu.locator('.tu-form').isVisible());
    await tu.locator('.tu-row', { hasText: 'Messenger' }).locator('textarea').fill('Will ring back after 5');
    await tu.getByRole('button', { name: 'Save' }).click();
    await tu.locator('.tu-card', { hasText: 'Messenger' }).waitFor();
    check('Calls: saving inline adds the Messenger line, keeps WhatsApp', (await tu.locator('.tu-card').count()) === 2);
    await tu.getByRole('button', { name: /Done: CONFIRM NAME/ }).click();
    await waitFn(page, () => !document.querySelector('.ds-detail .toldus .tu-checks'));
    check('Calls: Done clears the old tracker\'s check', !(await tu.locator('.tu-checks').count()));
    // V1.2 E2, E3, E5, E6: open questions with Answered, what they typed on the form, a family slot hint, no best-time prompt (she has one).
    const oq = page.locator('.ds-detail .pf-box[aria-label="Open questions"]');
    check('Calls: Open questions at the top of the card (E2)', /Can my mum join too\?.*Reply by email/.test(await oq.textContent()));
    check('Calls: Form answers show what they typed (E3)', /Morag, Rory and Ella/.test(await page.locator('.pf-box[aria-label="Form answers"]').textContent()));
    check('Calls: an empty family slot shows its hint (E5)', (await page.locator('.ds-fam').textContent()).includes('Daughter, 6'));
    check('Calls: no best-time prompt when a best time is known (E6)', !(await page.getByText('Ask: best time to call?').count()));
    await oq.getByRole('button', { name: /Answered: Can my mum/ }).click();
    await waitFn(page, () => !document.querySelector('.ds-detail .pf-box[aria-label="Open questions"]'));
    check('Calls: Answered closes the question (E2)', !(await oq.count()));
    await waitFn(page, () => !document.querySelector('.toasts .toast'), null, { timeout: 20000 }).catch(() => {}); // later checks measure the toast stack
    check('Calls (reception): the big number copies for CallSwitch, WhatsApp, the OK-to-call pill; no Call/Copy/Text buttons', await page.locator('.ds-hero .dialnum').isVisible() && /07700 900123/.test(await page.locator('.ds-hero .dialnum').textContent())
      && await page.locator('.ds-pill.ok').isVisible() && (await page.getByRole('button', { name: /^(Copy for CallSwitch|Text)$/ }).count()) === 0);
    check('Calls: needs chips, sign-up grid and family table', (await page.locator('.ds-need').count()) >= 1 && (await page.locator('.ds-kv.kv3 > div').count()) === 5 && await page.locator('.ds-fam .ds-table').isVisible()); // V1.2 A9: no "Has a dentist"
    const famFit = await page.locator('.ds-fam').evaluate((e) => [e.scrollWidth, e.clientWidth]);
    check('Calls 1280: the family table fits its card (no cut-off Dentally column)', famFit[0] <= famFit[1] + 1, JSON.stringify(famFit));
    // A long name (QA: "Alexandra Montgomery-Fotheringham") never wraps the Next button or pushes the page sideways,
    // and never hides a queue row's sign-up date.
    const longNext = await page.locator('.ds-outcome .next').evaluate((e) => { e.querySelector('b').textContent = 'Alexandra Montgomery-Fotheringham'; const r = e.getBoundingClientRect(); return [Math.round(r.height), document.documentElement.scrollWidth - innerWidth]; });
    check('Calls 1280: a long name in Next stays on one line, no sideways scroll', longNext[0] <= 40 && longNext[1] <= 1, JSON.stringify(longNext));
    const longRow = await page.locator('.ds-qrow .nm').last().evaluate((e) => { e.firstElementChild.textContent = 'Alexandra Montgomery-Fotheringham'; const d = e.querySelector('.d').getBoundingClientRect(); return d.width > 0 && d.right <= e.getBoundingClientRect().right + 1; });
    check('Calls 1280: a long name in the list keeps the sign-up date in view', longRow);
    const stepPx = await page.locator('.ds-step.now .p').evaluate((e) => parseFloat(getComputedStyle(e).fontSize));
    check('Calls: the current script step is big (20px or more)', stepPx >= 20, String(stepPx));
    // Read back: every {placeholder} the server leaves is shown as "…", {line1} included (it has a digit).
    await page.locator('.ds-rail .ds-step button.h', { hasText: 'Read back' }).click();
    const readBack = await page.locator('.ds-rail .ds-step.now .p').innerText();
    check('Calls: the Read back step never shows a raw {placeholder} ({line1} too)', readBack.includes("So that's") && !/[{}]/.test(readBack), readBack);
    await page.locator('.ds-rail .ds-step button.h', { hasText: 'Hello' }).click();
    check('Calls (reception): outcome bar without shortcut letters, with "of"', (await page.locator('.ds-outcome .ds-kbd').count()) === 0 && /of/.test(await page.locator('.ds-outcome .pos').textContent()));
    const banned = await page.locator('.ds-calls').evaluate((e) => /\b(AI|Claude|NHS)\b|Waiting for Dentally|Happy to be added/.test(e.innerText));
    check('Calls: no AI / Claude / NHS / "Waiting for Dentally" / consent-tick wording', !banned);
    await page.keyboard.press('b');
    await page.getByRole('dialog', { name: /Call back/ }).waitFor();
    check('Calls: B opens Call back', true);
    // Wait for the focus to move in (20 ms after opening), then Esc must close it.
    await waitFn(page, () => !!document.activeElement?.closest('.ds-drawer'), null, { timeout: 5000 }).catch(() => {});
    await page.keyboard.press('Escape');
    await page.getByRole('dialog', { name: /Call back/ }).waitFor({ state: 'hidden', timeout: 5000 });
    // The drawers (design-mocks 02–06): Take details, More, Not interested, Stop, Add family, Send a text.
    await settle(page, 300);
    const noBanned = async (sel) => !(await page.locator(sel).evaluate((e) => /\b(AI|Claude|NHS)\b|Waiting for Dentally|Happy to be added/.test(e.innerText)));
    await page.keyboard.press('d');
    await page.getByRole('dialog', { name: 'Take details' }).waitFor();
    await settle(page, 200);
    check('Take details: a right-hand drawer with the keyboard in the DOB day box', /td-dob-dd/.test(await page.evaluate(() => document.activeElement?.id || '')));
    await page.keyboard.type('03051984');
    check('Take details: the age shows as you type', /3 May 1984 · age \d+/.test(await page.locator('.ds-age').textContent()));
    await page.locator('#td-l1').fill('12 High Street');
    check('Take details: read it back names the new details', /Morag Baird.*3 May 1984.*12 High Street/.test(await page.locator('.ds-readback q').textContent()));
    // V1.2 A4: with the family question unanswered, Save goes to the family step first (never skipped).
    await page.getByRole('button', { name: /Save & next|Next: family/ }).click();
    const famStep = await page.locator('#td-fam .ds-help.warn').isVisible();
    if (famStep) await page.locator('label[for="td-noone"]').click();
    check('Take details: Save goes to the family step first when it is unanswered', famStep || (await page.locator('#td-noone').count()) === 0);
    check('Take details: an editable name (fix the spelling at read-back) and family rows in the same panel',
      await page.getByRole('button', { name: /Fix spelling/ }).isVisible() && await page.getByRole('button', { name: 'Add a family member' }).isVisible());
    await page.getByRole('button', { name: /Save & next/ }).click();
    check('Take details: Save & next waits for They confirmed', await page.getByText(/tick They confirmed/).isVisible());
    check('Take details: no consent tick, no banned words', (await page.locator('.ds-drawer').getByText(/Happy to be added/).count()) === 0 && await noBanned('.ds-drawer'));
    // V1.2 A4: Cancel (or Esc) with anything typed asks first.
    await page.keyboard.press('Escape');
    await page.getByText('Discard what you typed?').waitFor();
    check('Take details: Esc with typing asks "Discard what you typed?"', await page.getByRole('dialog', { name: 'Take details' }).isVisible());
    await page.getByRole('button', { name: 'Discard', exact: true }).click();
    await page.getByRole('dialog', { name: 'Take details' }).waitFor({ state: 'hidden', timeout: 5000 });
    await settle(page, 300);
    await page.keyboard.press('m');
    await page.locator('.ds-menu').waitFor();
    check('More: voicemail, skip for now, wrong number, prefers messages, Ask Hamza, staff-only note, delete my details, They said stop',
      (await page.locator('.ds-menu .mi').count()) === 8 && /Skip for now/.test(await page.locator('.ds-menu').textContent()) && /Delete my details/.test(await page.locator('.ds-menu').textContent()));
    check('More: nothing pre-highlighted, so Enter logs nothing', (await page.locator('.ds-menu .mi.hover').count()) === 0);
    // V1.2 A3: no single-key shortcut for stop.
    await page.keyboard.press('s');
    await settle(page, 200);
    check('More: S does not stop anyone', (await page.getByRole('alertdialog').count()) === 0);
    await page.locator('.ds-menu .mi', { hasText: 'They said stop' }).click();
    await page.getByRole('alertdialog', { name: /Stop all contact with Morag Baird/ }).waitFor();
    check('They said stop: a centred confirm that names them, says what happens and that it is permanent', /every call list/.test(await page.locator('.ds-confirm').textContent()) && /permanent/.test(await page.locator('.ds-confirm').textContent()));
    // A toast still showing moves clear of the confirm (QA: toasts covered Go back / Stop all contact).
    const tOver = await page.evaluate(() => {
      const t = document.querySelector('.toasts'); const c = document.querySelector('.ds-confirm');
      if (!t || !c) return 'none';
      const fake = document.createElement('div'); fake.className = 'toast'; fake.textContent = 'Test toast'; t.appendChild(fake);
      const a = fake.getBoundingClientRect(), b = c.getBoundingClientRect(); fake.remove();
      return a.bottom <= b.top || a.top >= b.bottom || a.right <= b.left || a.left >= b.right;
    });
    check('Toasts: never over the They said stop confirm', tOver === true, String(tOver));
    await page.getByRole('button', { name: 'Go back' }).click();
    await settle(page, 300);
    await page.keyboard.press('x');
    await page.getByRole('dialog', { name: 'Not interested' }).waitFor();
    await page.getByRole('button', { name: /Save & next/ }).click();
    check('Not interested: a reason is needed', await page.getByText('Pick a reason.').isVisible());
    await page.keyboard.press('Escape');
    await settle(page, 300);
    await page.getByRole('button', { name: /Add family member/ }).first().click();
    await page.getByRole('dialog', { name: 'Add family member' }).waitFor();
    check('Add family member: no consent tick, surname filled', (await page.locator('#af-last').inputValue()) === 'Baird' && await noBanned('.ds-drawer'));
    // design-mocks/03: Relationship (optional, five choices) and a Same phone switch that opens a number box when off.
    check('Add family member: Relationship choices Partner, Child, Parent, Sibling, Other (none picked yet)',
      (await page.locator('.ds-drawer [role="radiogroup"] [role="radio"]').allTextContents()).join('|') === 'Partner|Child|Parent|Sibling|Other'
      && (await page.locator('.ds-drawer [role="radio"][aria-checked="true"]').count()) === 0);
    await page.locator('.ds-drawer [role="radio"]', { hasText: 'Child' }).click();
    check('Add family member: picking Child marks it', (await page.locator('.ds-drawer [role="radio"][aria-checked="true"]').textContent()) === 'Child');
    await page.getByRole('switch', { name: /Same phone as/ }).click();
    check('Add family member: Same phone off shows their own number box', await page.getByLabel("Their own phone, optional").isVisible());
    await page.keyboard.press('Escape');
    await settle(page, 300);
    // Sort and filters on the queue: the six orders, sent to the server; Filter opens the chips.
    check('Calls: Sort by with the six orders', (await pickOpts(page.locator('#calls-sort'))).length === 6);
    const qSort = page.waitForRequest((r) => /\/api\/queue\?.*sort=oldest/.test(r.url()));
    await choose(page.locator('#calls-sort'), 'oldest');
    await qSort;
    check('Calls: the sort asks the server (sort=oldest)', true);
    await page.getByRole('button', { name: /^Filter/ }).click();
    check('Calls: Filter shows Source, Signed up and Not rung yet', await page.locator('.ds-qfilters').getByLabel('Source').count() === 1 && await page.locator('.ds-qfilters').getByRole('button', { name: 'Not rung yet' }).isVisible());
    const qNr = page.waitForRequest((r) => /\/api\/queue\?.*not_rung=1/.test(r.url()));
    await page.locator('.ds-qfilters').getByRole('button', { name: 'Not rung yet' }).click();
    await qNr;
    check('Calls: Not rung yet asks the server (not_rung=1)', true);
    const remembered = await page.evaluate(() => Object.entries(localStorage).find(([k]) => k.startsWith('kd.find.') && k.endsWith('.calls'))?.[1] || '');
    check('Calls: the sort and filters are remembered in this browser', /"sort":"oldest"/.test(remembered) && /"not_rung":"1"/.test(remembered), remembered);
    await page.locator('.ds-qfilters').getByRole('button', { name: 'Not rung yet' }).click();
    await choose(page.locator('#calls-sort'), 'best');
    await page.getByRole('button', { name: /^Filter/ }).click();
    await settle(page, 300);
    // V1.2 A5: a They asked chip only shows the answer (a pop-over by the chip) and writes nothing; Log that they asked writes.
    const qBefore = mock.state.log.filter((e) => /\/questions$/.test(e.path)).length;
    await page.locator('.ds-asked .chips .ds-btn').first().click();
    await page.locator('.ds-answer-pop').waitFor();
    check('They asked: tapping a chip shows the answer by the chip and writes nothing', mock.state.log.filter((e) => /\/questions$/.test(e.path)).length === qBefore
      && await page.locator('.ds-answer-pop').getByRole('button', { name: /Log that they asked|Ask Hamza about it/ }).isVisible());
    const popBox = await page.locator('.ds-answer-pop').boundingBox();
    check('They asked: the answer is on screen at 1280×800 (not below the fold)', !!popBox && popBox.y >= 0 && popBox.y + popBox.height <= 800, JSON.stringify(popBox));
    await page.locator('.ds-answer-pop').getByRole('button', { name: 'Close' }).click();
    check('They asked: Delete my details is not a chip any more (it is in More)', (await page.locator('.ds-asked').getByRole('button', { name: 'Delete my details' }).count()) === 0);
    check('They asked: no NHS chip for the front desk', (await page.locator('.ds-asked').getByRole('button', { name: /NHS/ }).count()) === 0);
    await page.keyboard.press('m');
    await page.locator('.ds-menu').waitFor();
    await page.locator('.ds-menu .mi', { hasText: 'Delete my details' }).click();
    await page.getByRole('alertdialog', { name: /Delete Morag Baird's details/ }).waitFor();
    check('More › Delete my details: a red confirm that names the person', await noBanned('.ds-confirm'));
    await page.getByRole('button', { name: 'Go back' }).click();
    await settle(page, 300);
    const txt = page.getByRole('button', { name: /^Text$/ });
    if (await txt.count() && await txt.isEnabled()) {
      await txt.click();
      await page.getByRole('dialog', { name: 'Send a text' }).waitFor();
      check('Send a text: templates, x of 3, 160 counter and the 08:00–21:00 line', (await page.locator('.ds-drawer .ds-radio-card').count()) >= 1 && /of 3/.test(await page.locator('.ds-sent').textContent())
        && /\/ 160/.test(await page.locator('.ds-drawer .ds-counter').textContent()) && /08:00–21:00/.test(await page.locator('.ds-deliver').textContent()) && await noBanned('.ds-drawer'));
      await page.keyboard.press('Escape');
    await settle(page, 300);
    }
    // Save & next for real: the got_details outcome with the read-back ticked, then the next person opens.
    await page.keyboard.press('d');
    await page.getByRole('dialog', { name: 'Take details' }).waitFor();
    await settle(page, 200);
    await page.keyboard.type('03051984');
    await page.locator('#td-l1').fill('12 High Street');
    await page.keyboard.press('Alt+c');
    if (await page.locator('#td-noone').count()) await page.locator('label[for="td-noone"]').click();
    const outReq = page.waitForRequest((q) => /\/outcome$/.test(q.url()));
    await page.getByRole('button', { name: /Save & next/ }).click();
    const ob = JSON.parse((await outReq).postData() || '{}');
    await page.locator('.toast').getByText(/Saved: details sent|Saved: some details/).first().waitFor();
    const btw = await page.locator('.ds-between').isVisible();
    check('Calls: after an outcome a short "Next:" step shows before the next card (no outcome buttons to double-tap)', btw && (await page.locator('.ds-outcome').count()) === 0);
    check('Take details: Save & next logs Got details (read back) and moves on', ob.outcome === 'got_details' && ob.extra?.details?.confirmed_read_back === true && ob.extra.details.persons?.[0]?.dob === '1984-05-03');
    await settle(page, 400);
    check('toasts are in an aria-live region', (await page.locator('.toasts').getAttribute('aria-live')) === 'polite');
    const gotSaved = mock.state.log.filter((e) => e.path.endsWith('/outcome')).pop();
    check('got_details outcome posted with CSRF header', !!gotSaved && gotSaved.csrf === mock.state.csrf);
    await page.locator('.ds-hero h2').filter({ hasNotText: 'Morag Baird' }).waitFor();
    await page.locator('.ds-outcome').getByRole('button', { name: /Take details/ }).and(page.locator(':enabled')).waitFor();
    await settle(page, 300);
    await shot(page, '03a-calls-1280');
    check('Calls: the next person opens by themselves after Save & next', !/Morag Baird/.test(await page.locator('.ds-hero h2').textContent()));
    // Take details checks the dates and the first line as you type (the server checks again).
    await page.keyboard.press('d');
    await page.getByRole('dialog', { name: 'Take details' }).waitFor();
    await settle(page, 200);
    await page.keyboard.type('31021990');
    await settle(page, 200);
    check('Take details: 31/02/1990 refused inline', await page.getByText("That date doesn't exist.").first().isVisible());
    await page.locator('#td-l1').fill('KY1 2XX');
    await page.locator('#td-l1').blur();
    check('Take details: a first line that is only a postcode is refused', await page.getByText('Add a house number or house name.').isVisible());
    await page.locator('#td-l1').fill('Rose Cottage');
    await page.locator('#td-l1').blur();
    check('Take details: a two-word house name is accepted', !(await page.getByText('Add a house number or house name.').isVisible()));
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Discard', exact: true }).click();
    await settle(page, 300);
    // No answer, then U undoes it within the 10 seconds.
    const noAns = page.locator('.ds-outcome').getByRole('button', { name: /No answer/ });
    if (await noAns.isEnabled()) {
      await page.keyboard.press('n');
      await page.locator('.toast').first().waitFor();
      await settle(page, 300);
      await page.keyboard.press('u');
      await page.locator('.toast').getByText('Undone').waitFor();
      check('U undoes within 10 s (POST /api/activity/{id}/undo)', mock.state.log.some((e) => /\/api\/activity\/.+\/undo/.test(e.path)));
    } else check('No answer is off when calls are not allowed for this person', true);
    // Old addresses still work: they move to the new screens.
    await page.goto(`${BASE}/#/today`);
    await page.waitForURL(/#\/calls/);
    check('old address /today moves to Calls', true);
    // The Board is still there (stage lanes and moves), linked from People (review: regressions 1).
    await page.goto(`${BASE}/#/board`);
    await page.getByRole('heading', { name: /Board/ }).first().waitFor();
    check('Board: still reachable at /board (stage lanes)', /Board/.test(await page.locator('main').innerText()));
    { const hit = await page.locator('main').evaluate((e) => (e.innerText.split('\n').find((l) => /\b(AI|Claude)\b/.test(l)) || '')); check('Board: no AI / Claude wording for the front desk', !hit, hit); }
    await page.goto(`${BASE}/#/people`);

    // Person page: masked DOB, logged Show, history with ◆ Claude
    await page.goto(`${BASE}/#/p/${mock.ids.morag}`);
    await page.getByRole('heading', { name: /Morag Baird/ }).waitFor();
    await settle(page);
    await shot(page, '08-person-1280');
    { const short = [...await shortTargets(page, '.toldus', 36), ...await shortTargets(page, '.pf-box', 36)];
      check('C4: person page 1280: told-us Edit, tracker Done and Answered are 36px+', short.length === 0, short.join(', ')); }
    const pcBorder = await css(page, '.person-header', ['borderTopColor', 'borderTopWidth']);
    check('gold: the person card has a fine gold border', isGold('line', pcBorder.borderTopColor) && pcBorder.borderTopWidth === '1px', JSON.stringify(pcBorder));
    await oneGold(page, 'Person 1280');
    check('automatic messages marked in history (plain word, no tool name)', (await page.locator('.claude-badge').first().innerText()).includes('Automatic'));
    { const hit = await page.locator('main').evaluate((e) => (e.innerText.split('\n').find((l) => /\b(AI|Claude)\b/.test(l)) || '')); check('person page: no AI / Claude wording for the front desk', !hit, hit); }
    check('one-text meter', await page.getByText('Text: used Fri 4 Dec, 09:13').first().isVisible());
    check('V1.2 B7: no empty pill next to "Text: used"', (await page.locator('.meter .slot').count()) === 0);
    // V1.2 B3: one status, who the form was for, people on the form, family given vs missing, sign-up source and ad.
    { const t = await page.locator('.signup-line').innerText();
      check('V1.2 B3: the header shows one status, the form (who for, people) and the family line', !(/Missing/.test(t) && /Complete/.test(t)) && /Missing: |✓ Saved|✓ Complete/.test(t) && /For: Family, 3 people on the form/.test(t) && /Family: \d+ given/.test(t) && /Signed up .+ · Facebook · Ad: Ad B/.test(t), t.replace(/\n/g, ' | ')); }
    // V1.2 B9: the Hold switch: on asks for a reason (required), shows the pill and banner; off takes it off.
    { const sw = page.getByRole('switch', { name: "Hold – don't call" });
      check('V1.2 B9: a Hold switch, off', await sw.getAttribute('aria-checked') === 'false');
      await sw.click();
      const dlg = page.getByRole('dialog', { name: "Hold – don't call" });
      await dlg.waitFor();
      await dlg.getByRole('textbox').fill('Hamza to decide');
      await dlg.getByRole('button', { name: 'Put on hold' }).click();
      await dlg.waitFor({ state: 'detached' });
      await page.locator('.person-header .ds-status.hold').waitFor();
      check('V1.2 B9: on hold: the switch is on, the pill and the reason show', await sw.getAttribute('aria-checked') === 'true' && await page.getByText('Hamza to decide').first().isVisible());
      check('V1.2 B9: on hold: no Call button, the reason instead', (await page.locator('.person-header').getByRole('button', { name: /^Call$/ }).count()) === 0);
      await sw.click();
      await page.locator('.person-header .ds-status.hold').waitFor({ state: 'detached' });
      check('V1.2 B9: switched off: back to normal', await sw.getAttribute('aria-checked') === 'false'); }
    check('person page: reception never gets the old tracker toggle (E1)', !(await page.getByText(/old tracker notes/).count()) && !(await page.getByText('wording reception never sees').count()));
    check('person page: household counts what they typed, with the form answers box (E3)', /Household \(3 on form\)/.test(await page.locator('#hh-h').textContent()) && /Morag, Rory and Ella/.test(await page.locator('.pf-box[aria-label="Form answers"]').textContent()));
    check('DOB masked by default', await page.getByText('Born ••/••/2015').isVisible());
    // Morag's own date of birth was taken on Calls above: open her child's (masked ••/••/2015).
    await page.getByText('Born ••/••/2015').evaluate((el) => { let n = el; while (n && !n.querySelector('button[aria-label="Show date of birth"], button')) n = n.parentElement; [...n.querySelectorAll('button')].find((b) => /Show date of birth/.test(b.getAttribute('aria-label') || b.textContent)).click(); });
    await page.getByText('Born 03/05/2015').waitFor();
    check('Show reveals and writes one reveal per view', mock.state.reveals.length === 1);

    // Send a text (§9.22): templates, live counter, plain-English problems, Waiting to send → cancel
    const tx = page.locator('section.texts');
    check('reception: no Send a text on the person page (texts are off for the front desk, 7 Dec)', (await page.getByRole('heading', { name: 'Send a text' }).count()) === 0 && (await page.getByText(/Any other text goes from Send a text/).count()) === 0);
    if (await tx.locator('textarea').count()) { // owner-only now; kept for when a reception login is given texts again
    check('Send a text panel with the six templates', (await pickOpts(tx.locator('.pick'))).length === 6);
    check('texts cost money note (V1.2 B5: texts before the Lead Desk count too)', await tx.getByText(/Texts cost money\. Most people only need one\. Texts sent so far: 0\. From here: 0 of \d/).isVisible());
    check('live counter: one text', /\d+\/160 characters · 1 text/.test(await tx.locator('[aria-live]').textContent()));
    await tx.locator('textarea').fill('Hi Morag 😊 see you soon');
    check('emoji: plain-English problem and Send off', /Plain letters only/.test(await tx.locator('[aria-live]').textContent()) && await tx.getByRole('button', { name: 'Send text' }).isDisabled());
    await tx.locator('textarea').fill('x'.repeat(161));
    check('161 characters: too long (two texts)', /Too long: 161 of 160/.test(await tx.locator('[aria-live]').textContent()));
    await tx.locator('textarea').fill('Hi Łukasz and Zoë, see you soon.');
    check('accented names are made plain, not refused', /^\d+\/160 characters · 1 text$/.test(await tx.locator('[aria-live]').textContent()));
    await tx.locator('textarea').fill('Hi Morag ☺ see you');
    check('the refused character is named', /take out ☺/.test(await tx.locator('[aria-live]').textContent()));
    await choose(tx.locator('.pick'), { label: 'Write my own' });
    check("'Write my own' untouched can't be sent", /Write your message after the greeting/.test(await tx.locator('[aria-live]').textContent()) && await tx.getByRole('button', { name: 'Send text' }).isDisabled());
    await choose(tx.locator('.pick'), { label: 'Reminder' });
    check('template fills the first name', (await tx.locator('textarea').inputValue()).startsWith('Hi Morag, reminder from Kirkcaldy Dental'));
    await settle(page);
    await shot(page, '08b-person-send-text-1280');
    await tx.getByRole('button', { name: 'Send text' }).click();
    await page.locator('.toast').getByText(/Text queued\. It goes out through Dentally/).waitFor();
    await tx.getByText('Waiting to send').first().waitFor();
    const posted = mock.state.log.filter((e) => e.path.endsWith('/texts')).pop();
    check('POST /api/leads/{id}/texts with CSRF', !!posted && posted.csrf === mock.state.csrf);
    check('one waiting at a time: the panel says so', await tx.getByText(/A text is already waiting/).isVisible());
    await oneGold(page, 'Person with a text waiting 1280');
    // Opened later with the text still waiting: after Cancel the composer starts with the first template again.
    await page.reload();
    await page.locator('section.texts').getByText('Waiting to send').first().waitFor();
    await tx.getByRole('button', { name: 'Cancel it' }).click();
    await page.locator('.toast').getByText(/Text cancelled/).waitFor();
    await tx.getByText('Cancelled before it went.').waitFor();
    check('cancel while waiting → Not sent + reason', true);
    await tx.locator('textarea').waitFor();
    check('after a reload and Cancel, the composer is filled again', (await tx.locator('textarea').inputValue()).startsWith('Hi Morag,') && (await tx.locator('.pick').getAttribute('data-value')) === 'X1');
    }

    // Stop: buttons removed, banner, Amy can't undo
    await page.getByRole('button', { name: 'They said stop' }).first().click();
    await page.getByRole('button', { name: 'Next' }).click();
    await page.getByRole('button', { name: /Yes, stop all calls/ }).click();
    await page.getByText('STOP · DO NOT CONTACT').waitFor();
    await settle(page);
    await shot(page, '09-person-stopped-1280');
    const callBtns = await page.getByRole('button', { name: /^(Call|WhatsApp|Email)$/ }).count();
    check('Stop removes Call, WhatsApp and Email', callBtns === 0, `${callBtns} left`);
    check('Stop: no gold fill on the page', (await golds(page)).length === 0);
    check('reception has no Undo Stop', (await page.getByRole('button', { name: 'Undo Stop' }).count()) === 0);
    check('reception has no Export or erase (B7: owner only)', (await page.getByRole('button', { name: 'Export or erase' }).count()) === 0);

    // Search any 4+ digits. B4: the text goes in a POST body, never in a request address, the hash or history.
    const seen = [];
    const onReq = (r) => { if (r.url().includes('/api/')) seen.push(`${r.method()} ${r.url()}`); };
    page.on('request', onReq);
    await page.keyboard.press('/');
    await page.keyboard.type('0900 789');
    await page.getByRole('option', { name: /Fiona Lumsden/ }).waitFor();
    await shot(page, '10-search-1280');
    check('search matches any 4+ digits in any format', true);
    check('B4: search is a POST', seen.some((s) => /^POST .*\/api\/search$/.test(s)), seen.join(' | '));
    await page.keyboard.press('Escape');
    await page.waitForTimeout(300); // the box's blur timer closes the list after 150 ms
    await page.keyboard.press('/');
    await page.keyboard.type('0770');
    await page.getByRole('option').first().waitFor();
    await page.keyboard.press('Enter');
    await page.getByRole('heading', { name: 'People' }).waitFor();
    await page.locator('#people-q').waitFor();
    await page.waitForTimeout(400);
    check('B4: Enter opens People with the text in the box', (await page.locator('#people-q').inputValue()) === '0770');
    check('B4: the address has no search text', !/q=|0770/.test(await page.evaluate(() => location.href)), await page.evaluate(() => location.href));
    check('B4: People search is a POST', seen.some((s) => /^POST .*\/api\/people$/.test(s)), seen.join(' | '));
    check('B4: no request address carries the search text', !seen.some((s) => /[?&]q=|0900|0770/.test(s)), seen.filter((s) => /[?&]q=|0900|0770/.test(s)).join(' | '));
    await page.locator('#people-q').fill('');
    await page.waitForTimeout(450);
    page.off('request', onReq);
    await page.goto(`${BASE}/#/people`);
    await page.getByRole('heading', { name: 'People' }).waitFor();
    await page.locator('table.ds-people-table').waitFor();
    await settle(page);
    await shot(page, '11-people-list-1280');
    const ptab = page.locator('table.ds-people-table');
    check('People list shows ages, never a DOB', !(await ptab.textContent()).match(/\d{2}\/\d{2}\/\d{4}/));
    const spill = await page.locator('table.ds-people-table td').evaluateAll((tds) => tds.filter((td) => [...td.children].some((c) => c.getBoundingClientRect().right > td.getBoundingClientRect().right + 1)).length);
    check('People 1280: no pill or status spills out of its cell', spill === 0, `${spill} cells`);
    check('People (design-mocks/07): search, filter chips (Category, Source, Signed up, Not rung yet, Contact, Missing), sort, table columns', await page.locator('#people-q').isVisible() && (await page.locator('.ds-fchip').count()) >= 6
      && await page.getByLabel('Sort by').isVisible() && (await ptab.locator('th').allTextContents()).join('|').includes('Still needed|Contact|Family'));
    check('People: the record reads only "Missing: …", "✓ Complete" or "✓ Saved"', (await ptab.locator('.ds-status').allTextContents()).every((t) => /^Missing: \S/.test(t.trim()) || ['✓ Complete', '✓ Saved'].includes(t.trim())));
    check('People: no Export button (no People export exists on the server)', (await page.getByRole('button', { name: /Export/ }).count()) === 0);
    check('People: no AI / Claude / NHS wording', !(await page.locator('.ds-people').evaluate((e) => /\b(AI|Claude|NHS)\b|Waiting for Dentally|Happy to be added/.test(e.innerText))));
    check('People: Sort offers the six orders, Best order first', (await pickOpts(page.getByLabel('Sort by'))).join('|') === 'Best order|Oldest sign-up|Newest sign-up|A–Z by surname|Most people on the form|Best time to call now');
    const sortReq = page.waitForRequest((r) => /\/api\/people\?.*sort=newest/.test(r.url()));
    await choose(page.getByLabel('Sort by'), 'newest');
    await sortReq;
    check('People: Sort asks the server (sort=newest)', true);
    const srcReq = page.waitForRequest((r) => /\/api\/people\?.*source=facebook/.test(r.url()));
    await choose(page.getByLabel('Source', { exact: true }), 'facebook');
    await srcReq;
    await page.locator('.ds-fchip.on').waitFor();
    check('People: a filter chip turns on and shows what it filters', /Source: Facebook/.test(await page.locator('.ds-fchip.on').textContent()));
    check('V1.2 B8: a "Filtered: x … · Clear" line while a filter is on', /^Filtered: \d+/.test((await page.locator('.ds-filtered').textContent()).trim()) && await page.locator('.ds-filtered').getByRole('button', { name: 'Clear' }).isVisible());
    await page.getByRole('button', { name: 'Clear all' }).click();
    await page.waitForURL((u) => !/source=/.test(u.toString()));
    check('V1.2 B8: no Filtered line once cleared', (await page.locator('.ds-filtered').count()) === 0);
    // V1.2 B1 + C1: "They rang us" on People used to do nothing; on a computer it is now in the top bar (every page) and
    // focuses the one search box with the caller-ID hint.
    await page.locator('.topbar').getByRole('button', { name: 'They rang us' }).click();
    check('V1.2 B1: People › They rang us focuses the search box', await waitFn(page, () => document.activeElement?.id === 'top-search', null, { timeout: 2000 }).then(() => true, () => false));
    check('V1.2 B7: the caller-ID placeholder is short enough to fit', (await page.locator('#top-search').getAttribute('placeholder')) === 'Last digits on caller ID');
    await page.keyboard.press('Escape');
    await page.locator('h1').first().click();
    // V1.2 B2: the same "Add someone" label everywhere; the date of birth and address are open from the start.
    check('V1.2 B2: People says "Add someone" (not "Add person")', await page.locator('.topbar').getByRole('button', { name: 'Add someone' }).isVisible() && (await page.getByRole('button', { name: 'Add person' }).count()) === 0);
    await page.locator('.topbar').getByRole('button', { name: 'Add someone' }).click();
    await page.getByRole('dialog', { name: 'Add someone' }).waitFor();
    check('V1.2 B2: Add someone shows the date of birth and first line without opening anything', await page.getByText('Their details now (if they give them)').isVisible() && await page.locator('#add-line1').isVisible());
    {
      const dlg = page.getByRole('dialog', { name: 'Add someone' });
      const dupOf = mock.leads.find((l) => l.phone_e164 && !l.is_practice && !l.stop.all);
      await dlg.locator('#add-phone').fill(dupOf.phone_e164.replace(/^\+44/, '0'));
      await dlg.getByText(/Already on the list:/).waitFor({ timeout: 4000 }).catch(() => {});
      check('V1.2 B2: the live duplicate check shows the existing person with a link before saving', await dlg.getByText(/Already on the list:/).isVisible() && await dlg.getByRole('link', { name: dupOf.name }).isVisible(), dupOf.name);
    }
    await page.getByRole('dialog', { name: 'Add someone' }).getByRole('button', { name: 'Cancel' }).click();
    await page.getByRole('dialog', { name: 'Add someone' }).waitFor({ state: 'detached' });
    // Select, then the bulk bar: Add to calls goes person by person; Text is one person at a time.
    await page.locator('table.ds-people-table tbody tr').first().waitFor();
    await page.locator('tbody .ds-check').nth(0).click();
    await page.locator('.ds-bulk').waitFor();
    check('People: selecting shows the bulk bar with Add to calls', /1 selected/.test(await page.locator('.ds-bulk').textContent()) && await page.locator('.ds-bulk').getByRole('button', { name: 'Add to calls' }).isVisible());
    await page.locator('tbody .ds-check').nth(1).click();
    check('People (reception): no Text in the bulk bar (texts are off for the front desk, 7 Dec)', (await page.locator('.ds-bulk').getByRole('button', { name: 'Text' }).count()) === 0);
    check('People: Add to calls for several at once is off for the front desk (bulk is owner only)', await page.locator('.ds-bulk').getByRole('button', { name: 'Add to calls' }).isDisabled());
    await page.locator('tbody .ds-check').nth(1).click();
    const before = mock.state.log.filter((e) => e.path.endsWith('/next-step')).length;
    await page.locator('.ds-bulk').getByRole('button', { name: 'Add to calls' }).click();
    await page.locator('.toast').getByText(/added to Calls/).waitFor();
    const ns = mock.state.log.filter((e) => e.path.endsWith('/next-step')).slice(before);
    check('People: Add to calls for one person sets "ring" (PUT /next-step, CSRF)', ns.length === 1 && ns.every((e) => e.csrf === mock.state.csrf), `${ns.length}`);
    await page.keyboard.press('j');
    await page.keyboard.press('Enter');
    await page.waitForURL(/#\/p\//);
    check('People: J then Enter opens the person', true);
    await page.goto(`${BASE}/#/people?list=stopped`);
    await page.getByRole('heading', { name: 'Stopped' }).waitFor();
    await page.locator('tr.stopped').first().waitFor();
    const stopRow = await page.locator('tr.stopped').first().textContent();
    check('Stopped list: greyed rows with Stop and the number hidden', /Stop/.test(stopRow) && !stopRow.includes('900123'));
    check('Stopped list: no Call button for a stopped person', await page.locator('tr.stopped').first().getByRole('button', { name: /said stop, no calls/ }).isDisabled());
    await page.goto(`${BASE}/#/numbers`);
    await page.getByRole('heading', { name: 'Numbers' }).waitFor();
    await page.locator('.ds-tile').first().waitFor();
    await settle(page);
    await shot(page, '11b-numbers-1280');
    check('Numbers (design-mocks/08): four waiting-list cards, the calls block, the 14-day chart, ads and drop-outs',
      (await page.locator('.ds-tile').count()) === 4 && (await page.locator('.ds-caller > div').count()) === 4 && (await page.locator('.ds-chart polyline').count()) === 1
      && (await page.locator('.ds-chart circle').count()) === 14 && (await page.locator('.ds-drops li').count()) === 4);
    check('Numbers: targets show with their status (On target / Close / No target)', await page.locator('.ds-tile .ds-st', { hasText: 'On target' }).first().isVisible() && await page.locator('.ds-tile .ds-st', { hasText: 'No target' }).first().isVisible());
    check('Numbers: reception sees no money and no Set targets', (await page.locator('.ds-ads th', { hasText: 'Spend' }).count()) === 0 && (await page.getByRole('button', { name: 'Set targets' }).count()) === 0 && !(await page.locator('.ds-ads').count())); // V1.2 D2: no Ads card at all
    check('Numbers: "Example figures" shows off the live server', await page.getByText('Example figures').isVisible());
    const wk = page.waitForRequest((r) => /\/api\/numbers\?range=week/.test(r.url()));
    await page.getByRole('tab', { name: 'This week' }).click();
    await wk;
    await page.locator('.ds-scope.range', { hasText: 'This week' }).first().waitFor();
    check('Numbers: the range tabs ask the server and mark the cards they change', (await page.locator('.ds-caller .v b').first().textContent()) === '310');
    check('Numbers: no AI / Claude / NHS wording', !(await page.locator('.ds-numbers').evaluate((e) => /\b(AI|Claude|NHS)\b|Waiting for Dentally/.test(e.innerText))));
    await oneGold(page, 'Numbers 1280');
    await page.getByRole('link', { name: /Open on Calls/ }).click();
    await page.waitForURL(/#\/calls\/dob/);
    check('Numbers: "No date of birth" opens that tab on Calls', true);

    // Calling window: closed → "Calls open at 08:00"
    mock.state.calling = { open: false, start: '08:00', end: '08:31', closes_at: null, opens_at: '2026-11-17T08:00:00.000Z', minutes_left: null, warn: false };
    await page.goto(`${BASE}/#/p/${mock.ids.derek}`);
    await page.getByRole('heading', { name: /Derek Moffat/ }).waitFor();
    await settle(page, 600);
    check('closed window: the Call button reads "Calls open at 08:00"', await page.getByRole('button', { name: 'Calls open at 08:00' }).isVisible());
    check('landline: WhatsApp says why', await page.getByRole('button', { name: 'Landline: no WhatsApp' }).isVisible());
    check('landline (reception): no text panel at all, so no composer', (await page.locator('section.texts textarea').count()) === 0);
    await shot(page, '13-person-closed-landline-1280');
    await page.goto(`${BASE}/#/calls`);
    await page.getByText('Calls open at 08:00.').first().waitFor();
    check('Calls refuses to open anyone outside the window (claim: 422 outside_window)', true);
    mock.state.calling = { open: true, start: '08:00', end: '21:00', closes_at: '2026-11-16T21:00:00.000Z', opens_at: null, minutes_left: 700, warn: false };

    // Idle lock curtain
    await page.goto(`${BASE}/#/calls`);
    await page.locator('.ds-calls').waitFor();
    mock.state.idle = true;
    await page.goto(`${BASE}/#/people`);
    await page.getByText('Locked after 30 minutes. Enter your password to carry on.').waitFor();
    check('behind the curtain the screens are unmounted: no patient data in the DOM (V26)',
      (await page.locator('.ds-calls, .ds-people, .ds-sidebar, nav, table').count()) === 0 && (await page.getByText('Morag').count()) === 0);
    await shot(page, '14-idle-curtain-1280');
    await page.getByLabel('Password', { exact: true }).fill('harbour-lantern-oats-71');
    await page.getByRole('button', { name: 'Unlock' }).click();
    await page.getByRole('heading', { name: 'People' }).waitFor();
    check('idle curtain unlocks and the request is retried', !mock.state.idle);

    check('polls send X-KD-Background: 1', mock.state.log.some((e) => e.path === '/api/shell' && e.background));
    check('every unsafe request carried the CSRF token', mock.state.csrfFailures === 0, `${mock.state.csrfFailures} failures`);
    await ctx.close();
  });

  // ------------------------------------------------------------ B. owner (1280): code step, Overview, undo Stop with re-auth, settings, audit
  await section('B', async () => {
    const mock = createMock();
    const { ctx, page } = await newPage({ width: 1280, height: 800 }, mock);
    await page.goto(BASE + '/login');
    await page.getByLabel('Email').fill('hamza@example.test');
    await page.getByLabel('Password', { exact: true }).fill('tolbooth-lighthouse-kettle-29');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.getByLabel('Enter the 6-digit code from your authenticator app').fill('123456');
    await shot(page, '15-code-1280');
    await page.getByRole('button', { name: 'Continue' }).click();
    // The owner lands on Calls too, with "Calls by caller" in the name menu; then the Overview report.
    await page.locator('.ds-calls .ds-tabs').waitFor();
    check('owner lands on Calls', true);
    // The owner's Overview (Team now, Queue, Today by source) is still there, linked from Numbers (review: regressions 2).
    await page.goto(`${BASE}/#/overview`);
    await page.getByRole('heading', { name: 'Team now' }).waitFor();
    check('owner Overview: Team now and Queue still reachable', await page.getByRole('heading', { name: 'Queue' }).isVisible());
    // V1.2 E1: the owner keeps old tracker notes behind a toggle; E7: the Dentally ID opens the patient in Dentally.
    await page.goto(`${BASE}/#/p/${mock.ids.morag}`);
    await page.getByRole('heading', { name: /Morag Baird/ }).waitFor();
    check('owner person page: old tracker notes hidden until asked for (E1)', !(await page.getByText('Old tracker: wording reception never sees').count()));
    await page.getByRole('button', { name: /Show old tracker notes \(1, owner only\)/ }).click();
    check('owner person page: the toggle shows them, marked (E1)', await page.locator('.timeline .pf-old', { hasText: 'Old tracker: wording reception never sees' }).isVisible());
    await page.goto(`${BASE}/#/p/${mock.ids.fiona}`);
    await page.getByRole('heading', { name: /Fiona Lumsden/ }).waitFor();
    { const a = page.locator('a.pf-dl').first(); check('person page: the Dentally ID is a link to Dentally in a new tab (E7)', (await a.textContent()) === '#51234' && (await a.getAttribute('href')) === 'https://app.dentally.co/patients/51234' && (await a.getAttribute('target')) === '_blank'); }
    // Numbers (design-mocks/08): targets, money, and the owner's Needs you.
    await page.goto(`${BASE}/#/numbers`);
    await page.locator('.ds-tile').first().waitFor();
    check('owner Numbers: a link to Team now and queue', await page.getByRole('link', { name: 'Team now and queue' }).isVisible());
    await settle(page, 500);
    await shot(page, '16-numbers-owner-1280');
    check('owner Numbers: "Good morning, Hamza" with the date', /Good (morning|afternoon|evening), Hamza/.test(await page.locator('.ds-numbers h1').textContent()) && await page.getByText('Monday 16 November').isVisible());
    check('owner Numbers: money in the ads table (spend, £ per sign-up, £ per complete patient) and a total', await page.locator('.ds-ads th', { hasText: 'Spend' }).isVisible() && /£52\b/.test(await page.locator('.ds-ads').innerText()) && await page.locator('.ds-ads tr.total').isVisible());
    if (!(await page.locator('.ds-needs-you').evaluate((e) => e.open))) await page.locator('.ds-needs-you > summary').click();
    check('owner Numbers: Needs you lists the flags (initials only)', await page.locator('.ds-needs-you').isVisible() && await page.getByText('Missed call-back · C.R. 08:45 · Amy').isVisible());
    await oneGold(page, 'owner Numbers 1280');
    await page.getByRole('button', { name: 'Set targets' }).click();
    const tg = page.getByRole('dialog', { name: 'Set targets' });
    await tg.waitFor();
    check('Set targets: a drawer with the six targets, filled from the settings', (await tg.getByLabel('Calls a day (whole desk)').inputValue()) === '50' && (await tg.getByLabel('Goal date').inputValue()) === '2027-01-31');
    await tg.getByLabel('Calls a day (whole desk)').fill('0');
    await tg.getByRole('button', { name: 'Save targets' }).click();
    check('Set targets: a bad number is refused before saving', await tg.getByText('A whole number, 1 or more.').isVisible() && mock.state.targetPatches.length === 0);
    await tg.getByLabel('Calls a day (whole desk)').fill('60');
    await tg.getByLabel('Details got a day').fill('');
    await tg.getByRole('button', { name: 'Save targets' }).click();
    await page.locator('.toast').getByText('Targets saved').waitFor();
    const tp = mock.state.targetPatches.pop() || {};
    check('Set targets: PATCH /api/settings with the targets (empty = no target)', tp.target_calls_day === 60 && tp.target_details_day === null && tp.goal_date === '2027-01-31', JSON.stringify(tp));
    await page.locator('.ds-caller .v span', { hasText: 'of 60' }).first().waitFor();
    check('Set targets: Numbers measures against the new target at once', true);
    await page.locator('.toast button[aria-label]').first().click().catch(() => {});
    await page.setViewportSize({ width: 1440, height: 900 });
    await settle(page, 300);
    await shot(page, 'numbers-1440');
    await page.goto(`${BASE}/#/people`);
    await page.locator('table.ds-people-table tbody tr').first().waitFor();
    await settle(page, 300);
    await shot(page, 'people-1440');
    await page.locator('tbody .ds-check').nth(0).click();
    await page.locator('tbody .ds-check').nth(1).click();
    check('owner People: Add to calls works for several at once (bulk)', await page.locator('.ds-bulk').getByRole('button', { name: 'Add to calls' }).isEnabled());
    await settle(page, 200);
    await shot(page, 'people-1440-selected');
    await page.locator('.ds-bulk').getByRole('button', { name: 'Clear' }).click();
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.goto(`${BASE}/#/p/${mock.ids.shona}`);
    await page.getByText('STOP · DO NOT CONTACT').waitFor();
    await page.getByRole('button', { name: 'Undo Stop' }).click();
    await page.getByLabel('Why?').fill('Rang back and asked to be contacted again');
    await page.getByRole('dialog', { name: 'Undo Stop' }).getByRole('button', { name: 'Undo Stop' }).click();
    await page.getByRole('dialog', { name: "Check it's you" }).waitFor();
    await settle(page, 300); // let the dialog finish rising before the picture
    await shot(page, '17-reauth-1280');
    await page.getByLabel('Password or 6-digit code').fill('123456'); // the owner's code is on: a code, never the password (V36)
    await page.getByRole('button', { name: 'Carry on' }).click();
    await page.locator('.toast').getByText('Stop undone. Logged.').waitFor();
    check('owner undo Stop: reauth_required → re-auth → retried', true);
    await page.goto(`${BASE}/#/settings/team`);
    await page.getByRole('heading', { name: 'Settings' }).waitFor();
    await settle(page);
    await shot(page, '18-settings-team-1280');
    mock.state.reauthUntil = 0; // the undo-Stop re-auth window has passed
    await page.getByRole('button', { name: 'Make password reset link' }).first().click();
    await page.getByLabel('Password or 6-digit code').fill('123456');
    await page.getByRole('button', { name: 'Carry on' }).click();
    await page.getByText(/link for/).waitFor();
    await settle(page);
    await shot(page, '18b-settings-link-1280');
    check('reset link shown once with Copy (owner sends it himself)', await page.getByRole('button', { name: 'Copy' }).isVisible());
    // Settings › My account: the switch "owner 2FA required" (off after a fresh install; owner, 15 Nov), behind a re-auth.
    await page.goto(`${BASE}/#/settings/account`);
    await page.getByText('For now an owner without the code signs in with just the password.').waitFor();
    mock.state.reauthUntil = 0;
    await page.getByRole('button', { name: 'Ask every owner for the code' }).click();
    await page.getByLabel('Password or 6-digit code').fill('123456');
    await page.getByRole('button', { name: 'Carry on' }).click();
    await page.getByText('Every owner needs the code to sign in.', { exact: true }).first().waitFor();
    await page.getByRole('button', { name: 'Stop asking owners for it' }).waitFor();
    check('owner 2FA switch: off at first, turned on after a re-auth', mock.state.owner2fa === true);
    await settle(page);
    await shot(page, '18c-settings-owner-code-1280');
    await page.getByRole('button', { name: 'Stop asking owners for it' }).click();
    await page.getByRole('button', { name: 'Ask every owner for the code' }).waitFor();
    check('owner 2FA switch: turned off again (inside the re-auth window, no second prompt)', mock.state.owner2fa === false);
    // B5 (V35): moving the code to a new phone needs a re-auth first; turning it on shows ten recovery codes, once.
    mock.state.reauthUntil = 0;
    await page.getByRole('button', { name: 'Move to a new phone' }).click();
    await page.getByRole('dialog', { name: "Check it's you" }).waitFor();
    await page.getByLabel('Password or 6-digit code').fill('tolbooth-lighthouse-kettle-29');
    await page.getByRole('button', { name: 'Carry on' }).click();
    await page.getByText(/not your password/).waitFor();
    check('B5 (V36): with the code on, a password alone is refused at re-auth, in plain words', true);
    await page.getByLabel('Password or 6-digit code').fill('123456');
    await page.getByRole('button', { name: 'Carry on' }).click();
    await page.locator('.secret').waitFor();
    let codes = '';
    page.once('dialog', (d) => { codes = d.message(); void d.accept(); });
    await page.getByLabel('6-digit code', { exact: true }).fill('123456');
    await page.getByRole('button', { name: 'Turn on the code' }).click();
    await page.locator('.toast').getByText('Code turned on').waitFor();
    check('B5: turning the code on shows ten recovery codes in a box to close', (codes.match(/\d{4} \d{4} \d{4}/g) || []).length === 10 && /shown only once/i.test(codes), codes.slice(0, 60));
    // B7: Export or erase (owner, re-auth): EXPORT gives a file, the name typed erases.
    await page.goto(`${BASE}/#/p/${mock.ids.shona}`);
    await page.getByRole('button', { name: 'Export or erase' }).waitFor();
    mock.state.reauthUntil = 0;
    const answers = ['EXPORT', 'She asked by email'];
    let alerted = '';
    const onDlg = (d) => { if (d.type() === 'prompt') void d.accept(answers.shift() ?? ''); else { alerted = d.message(); void d.accept(); } };
    page.on('dialog', onDlg);
    const dl = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Export or erase' }).click();
    await page.getByRole('dialog', { name: "Check it's you" }).waitFor();
    await page.getByLabel('Password or 6-digit code').fill('123456');
    await page.getByRole('button', { name: 'Carry on' }).click();
    const file = await dl;
    check('B7: Export (after a re-auth) downloads one person\'s file', mock.state.exported === mock.ids.shona && /\.json$/.test(file.suggestedFilename()), file.suggestedFilename());
    answers.push('Shona Wrongname');
    await page.getByRole('button', { name: 'Export or erase' }).click();
    await page.locator('.toast').getByText(/exactly as shown/).waitFor();
    check('B7: Erase refuses a name that does not match', !mock.state.erased);
    answers.push('shona  reid'); // case and spaces don't matter
    await page.getByRole('button', { name: 'Export or erase' }).click();
    await page.waitForURL(/#\/people/);
    page.off('dialog', onDlg);
    check('B7: Erase with the name typed: the owner\'s checklist, then People', mock.state.erased === mock.ids.shona && alerted.startsWith('Erased. Still to do:'), alerted.slice(0, 60));
    check('B7: Erase sends only the typed name (the server picks the reason, and a family member\'s first name erases only them)', JSON.stringify(Object.keys(mock.state.eraseBody || {})) === '["confirm"]', JSON.stringify(mock.state.eraseBody));
    await page.goto(`${BASE}/#/audit`);
    await page.getByRole('heading', { name: 'Audit log' }).waitFor();
    await page.getByRole('button', { name: 'Verify the chain' }).click();
    await page.getByText(/Chain checked: 1042 entries/).waitFor();
    await shot(page, '19-audit-1280');
    check('audit viewer + verify', true);
    await page.goto(`${BASE}/#/settings/calling`);
    await page.getByLabel('Texts from').waitFor();
    await shot(page, '20-settings-calling-1280');

    // Settings › Meta connection (owner; CONTRACT §17.3): lights, write-only keys behind a re-auth, the forms,
    // the switches (all off at first) and "Share lead quality with Meta" with Send test event.
    await page.goto(`${BASE}/#/settings/meta`);
    await page.getByRole('heading', { name: 'Keys' }).waitFor();
    await settle(page);
    await shot(page, '33-settings-meta-1280');
    await oneGold(page, 'Settings › Meta connection');
    const lights = await page.locator('ul[aria-label="Lights"] li').allTextContents();
    check('Meta: 8 lights; everything but the server Not set up / Off / Coming later at first', lights.length === 8 && /^Server\s*Working/.test(lights[0]) && !lights.slice(1).some((t) => /Working|Needs a look|Not working/.test(t)) && lights.filter((t) => /Coming later/.test(t)).length === 3, lights.join(' | '));
    check('Meta: the switches start off', mock.state.meta.settings.meta_leads_live === false && mock.state.meta.settings.meta_capi_enabled === false
      && await page.getByRole('group', { name: 'Share lead quality with Meta' }).getByLabel('Off').isChecked());
    check('Meta: the opener stays with the sheet, in plain words', await page.getByText('Welcome text and email: sent by the sign-up sheet (not by Lead Desk).').isVisible());
    mock.state.reauthUntil = 0;
    const appSecret = 'abcdef0123456789abcdef0123459f2a';
    const row = (label) => page.locator('.stack-sm').filter({ has: page.getByLabel(label, { exact: true }) });
    await page.getByLabel('App secret', { exact: true }).fill(appSecret);
    check('Meta: key fields are password fields', (await page.getByLabel('App secret', { exact: true }).getAttribute('type')) === 'password');
    await row('App secret').getByRole('button', { name: 'Save' }).click();
    await page.getByRole('dialog', { name: "Check it's you" }).waitFor();
    await page.getByLabel('Password or 6-digit code').fill('123456');
    await page.getByRole('button', { name: 'Carry on' }).click();
    await page.locator('.toast').getByText('App secret saved').waitFor();
    await settle(page);
    check('Meta: a saved key is never shown again (field empty, value nowhere on the page)', (await page.getByLabel('App secret', { exact: true }).inputValue()) === '' && !(await page.content()).includes(appSecret));
    check('Meta: saved shows the hint only', await page.getByText(/Saved · ends …9f2a/).isVisible());
    check('Meta: no "show" button for a key', (await page.getByRole('button', { name: /show/i }).count()) === 0);
    await page.getByLabel('System user token', { exact: true }).fill('TEST_system_user_token_value_0001');
    await row('System user token').getByRole('button', { name: 'Save' }).click();
    await page.locator('.toast').getByText('System user token saved').waitFor();
    await page.getByRole('button', { name: 'Find my Page and forms' }).click();
    await page.getByText('Waiting list form', { exact: true }).waitFor();
    check('Meta: other Pages and ad accounts are hidden, with a count', await page.getByText(/2 other Meta items hidden/).isVisible());
    check('Meta: a new form asks Live, Test or Ignore', await page.getByText(/New form: Live, Test or Ignore\?/).first().isVisible());
    await page.getByLabel('App id').fill('900000000000001');
    await choose(page.getByLabel('Mode for Waiting list form'), 'live');
    await choose(page.getByLabel('Mode for TEST – Lead Desk (do not use)'), 'test');
    await page.locator('section', { has: page.getByRole('heading', { name: 'Page and forms' }) }).getByRole('button', { name: 'Save' }).click();
    await page.locator('.toast').getByText('Page and forms saved').waitFor();
    check('Meta: forms saved as Live and Test', mock.state.meta.forms.map((f) => f.mode).join(',') === 'live,test', mock.state.meta.forms.map((f) => f.mode).join(','));
    await page.getByRole('button', { name: 'Connect Page' }).click();
    await page.locator('.toast').getByText('Page connected').waitFor();
    await page.getByRole('button', { name: 'Make a new verify token' }).click();
    await page.getByText('f00d'.repeat(16)).waitFor();
    check('Meta: the verify token is shown once with Copy', await page.locator('.linkbox').getByRole('button', { name: 'Copy' }).isVisible());
    await page.getByRole('group', { name: 'Facebook and Instagram form sign-ups straight into Lead Desk' }).getByText('On', { exact: true }).click();
    await page.locator('.toast').getByText('Instant sign-ups on').waitFor();
    check('Meta: Instant sign-ups switched on', mock.state.meta.settings.meta_leads_live === true);
    await page.getByRole('group', { name: 'Share lead quality with Meta' }).getByText('On', { exact: true }).click();
    await page.locator('.toast').getByText('Paste the Conversions API token first.').waitFor();
    check('Meta: lead quality needs its token first', mock.state.meta.settings.meta_capi_enabled === false);
    await page.getByLabel('Conversions API token', { exact: true }).fill('TEST_capi_token_value_00000001');
    await row('Conversions API token').getByRole('button', { name: 'Save' }).click();
    await page.locator('.toast').getByText('Conversions API token saved').waitFor();
    await page.getByRole('group', { name: 'Share lead quality with Meta' }).getByText('On', { exact: true }).click();
    await page.locator('.toast').getByText('Sharing lead quality with Meta').waitFor();
    check('Meta: Share lead quality with Meta switched on', mock.state.meta.settings.meta_capi_enabled === true);
    check('Meta: says plainly that only the lead id and the stage go', await page.getByText(/Only Meta's own lead id and the stage are sent: never a name, number, email, date of birth, address or note\./).isVisible());
    await page.getByLabel('Test code (Events Manager › Test events)').fill('TEST12345');
    await page.getByRole('button', { name: 'Send test event' }).click();
    await page.locator('.toast').getByText('Test event sent: check Events Manager').waitFor();
    check('Meta: no pasted value reached the mock as anything but a hint', !JSON.stringify(mock.state.meta).includes(appSecret) && !JSON.stringify(mock.state.meta).includes('TEST_capi_token_value'));
    await settle(page);
    await shot(page, '33b-settings-meta-set-1280');
    await oneGold(page, 'Settings › Meta connection (set up)');
    const stTab = await css(page, '.tabs a[aria-current="page"]', ['borderBottomColor', 'borderBottomWidth']);
    check('gold: the current Settings tab has a 2px gold underline', isGold('ink', stTab.borderBottomColor) && stTab.borderBottomWidth === '2px', JSON.stringify(stTab));
    // Forced colours (Windows contrast themes) recolour every border: only the current tab may have one.
    await page.emulateMedia({ forcedColors: 'active' });
    const fcCur = await css(page, '.tabs a[aria-current="page"]', ['borderBottomWidth', 'borderBottomStyle']), fcOther = await css(page, '.tabs a:not([aria-current])', ['borderBottomWidth', 'borderBottomStyle']);
    check('forced colours: only the current Settings tab keeps its 2px underline', fcCur.borderBottomWidth === '2px' && fcCur.borderBottomStyle === 'solid' && fcOther.borderBottomWidth === '0px', `${JSON.stringify(fcCur)} ${JSON.stringify(fcOther)}`);
    await page.emulateMedia({ forcedColors: 'none' });
    await page.setViewportSize({ width: 390, height: 844 });
    await settle(page);
    check('Meta 390: no horizontal scroll', await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
    const sStrips = await innerStrips(page);
    check('Settings 390: the tabs wrap, no sideways strip', sStrips.length === 0, sStrips.join(', '));
    const stPill = await css(page, '.tabs a[aria-current="page"]', ['borderTopColor', 'borderTopWidth', 'fontWeight']);
    check('gold: phone, the current Settings tab pill has a 2px gold ring and a bold label', isGold('chrome', stPill.borderTopColor) && stPill.borderTopWidth === '2px' && stPill.fontWeight === '600', JSON.stringify(stPill));
    await shot(page, '33c-settings-meta-390');
    await ctx.close();
  });

  // ------------------------------------------------------------ C. reception on the phone (390)
  await section('C', async () => {
    const mock = createMock({ signedInAs: 'amy@example.test', amyAcked: true });
    const { ctx, page } = await newPage({ width: 390, height: 844 }, mock);
    // Calls on a phone (design-mocks/09-phone): the list first, a category picker instead of tabs.
    await page.goto(BASE + '/#/calls');
    await page.locator('.ds-ph-top .ds-cat').waitFor();
    await page.locator('.ds-qrow').first().waitFor();
    await settle(page);
    await shot(page, '21-calls-list-390');
    const tabGold = await page.locator('.tabbar').evaluate((el) => [...el.querySelectorAll('*')].some((e) => getComputedStyle(e).backgroundColor === 'rgb(138, 106, 44)'));
    check('phone: bottom tabs, no gold fill in the tab bar', await page.locator('.tabbar').isVisible() && !tabGold);
    const tabMark = await css(page, '.tab[aria-current="page"]', ['borderTopColor', 'borderTopWidth', 'width', 'content', 'display'], '::before');
    check('gold: phone, the current bottom tab has a 3px x 28px gold marker', isGold('ink', tabMark.borderTopColor) && tabMark.borderTopWidth === '3px' && tabMark.width === '28px' && drawn(tabMark), JSON.stringify(tabMark));
    check('phone Calls: a category picker (the six lists by need) instead of tabs', (await pickOpts(page.locator('.ds-cat .pick'))).length === 6 && !(await page.locator('.ds-calls .ds-tabs').isVisible()));
    const small = await page.evaluate(() => [...document.querySelectorAll('#main button, #main a.ds-btn, a.tab, #main input, #main select')].filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && r.height < 44 && !(e.tagName === 'INPUT' && ['radio', 'checkbox'].includes(e.type)); }).map((e) => (e.textContent || e.getAttribute('aria-label') || e.tagName).trim().slice(0, 24)));
    check('phone: touch targets ≥ 44px on Calls', small.length === 0, small.join(' | '));
    const fs = await page.evaluate(() => getComputedStyle(document.createElement('input')).fontSize);
    // Against clientWidth, not innerWidth: on a phone innerWidth grows with the overflow, so that check always passed.
    const noSideways = () => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1);
    check('phone Calls list: no horizontal scroll', await noSideways());
    // Pick (in place of the white iPhone picker): a sage popover that fits a 390 screen, 44px rows, a check on the
    // current one; Esc closes it; ArrowDown opens, End and Enter pick from the keyboard.
    const popOk = () => page.locator('.pick-pop').evaluate((el) => { const r = el.getBoundingClientRect(), bg = getComputedStyle(el).backgroundColor, o = [...el.querySelectorAll('[role="option"]')];
      return r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight && bg === 'rgb(230, 238, 230)' && o.every((x) => x.getBoundingClientRect().height >= 44 && getComputedStyle(x).backgroundColor !== 'rgb(255, 255, 255)') && el.querySelector('[aria-selected="true"] svg') !== null; });
    const cat = page.locator('.ds-cat .pick');
    await cat.click();
    check('phone Calls: the list picker opens a sage list that fits 390 (44px rows, no white, a check on the current one)', await popOk() && (await cat.getAttribute('aria-expanded')) === 'true');
    await page.screenshot({ path: join(SHOTS, 'pick-calls-open-390.png'), scale: 'css' });
    await page.keyboard.press('Escape');
    check('phone Calls: Esc closes the list picker and stays on All', (await page.locator('.pick-pop').count()) === 0 && /#\/calls$/.test(page.url()));
    await cat.focus();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('End');
    await page.keyboard.press('Enter');
    await page.waitForURL(/#\/calls\/never_asked/);
    check('phone Calls: the list picker works from the keyboard (ArrowDown, End, Enter)', true);
    await choose(cat, 'all');
    await page.waitForURL((u) => /#\/calls$/.test(u.toString()));
    await page.locator('#calls-sort').scrollIntoViewIfNeeded();
    await page.locator('#calls-sort').click();
    check('phone Calls: the sort opens a sage list that fits 390', await popOk());
    await page.screenshot({ path: join(SHOTS, 'pick-sort-open-390.png'), scale: 'css' });
    await page.evaluate(() => scrollBy(0, 40));
    await page.locator('.pick-pop').waitFor({ state: 'detached' });
    check('phone Calls: a scroll closes the sort list', true);
    await page.evaluate(() => scrollTo(0, 0));
    await settle(page);
    await choose(page.locator('.ds-cat .pick'), 'dob');
    await page.waitForURL(/#\/calls\/dob/);
    check('phone Calls: the picker opens that list', true);
    await choose(page.locator('.ds-cat .pick'), 'all');
    await page.waitForURL((u) => /#\/calls$/.test(u.toString()));
    await page.locator('.ds-qrow', { hasText: 'Morag Baird' }).click();
    await page.locator('.ds-hero.ph h2', { hasText: 'Morag Baird' }).waitFor();
    await settle(page, 500);
    await shot(page, '22-calls-card-390');
    check('phone card: the app header and bottom tabs step aside; "1 of N" and Next on top', !(await page.locator('.ph-header').isVisible()) && !(await page.locator('.tabbar').isVisible()) && /of/.test(await page.locator('.ds-posbar').textContent()));
    const cb = await page.locator('.ds-hero.ph .dialnum').boundingBox();
    check('phone card: one big number button that copies for CallSwitch (52px+, full width)', !!cb && cb.height >= 52 && cb.width >= 300 && /07700 900123/.test(await page.locator('.ds-hero.ph .dialnum').textContent()));
    check('phone card: the staff-only line shows', /Staff only/.test(await page.locator('.ds-hero.ph .ds-staff-strip').textContent()));
    { const h = await page.locator('.ds-fam .rel.show').first().evaluate((e) => [e.textContent, Math.round(e.getBoundingClientRect().height), parseFloat(getComputedStyle(e).lineHeight) || 20]).catch(() => null);
      check('phone card: the family slot hint stays on one line, under "Name needed" (E5)', !!h && h[1] <= h[2] * 1.3, JSON.stringify(h)); }
    const sayPx = await page.locator('.ds-hero.ph .needs-box .say .p').evaluate((e) => parseFloat(getComputedStyle(e).fontSize));
    check('phone card: what to say sits inside the needs box, big (20px or more)', sayPx >= 20, String(sayPx));
    const ob = await page.locator('.ds-outcome .ds-btn').evaluateAll((els) => els.map((e) => { const r = e.getBoundingClientRect(); return [Math.round(r.top), Math.round(r.height), e.innerText.trim()]; }));
    check('phone card: the outcome bar is one row at the bottom: Take details, No answer, Call back, Not interested, More',
      ob.length === 5 && new Set(ob.map((x) => x[0])).size === 1 && ob.every((x) => x[1] >= 44) && ob[0][0] > 844 - 80 && ob.slice(0, 4).map((x) => x[2]).join('|') === 'Take details|No answer|Call back|Not interested', JSON.stringify(ob));
    const obFit = await page.locator('.ds-outcome .ds-btn').evaluateAll((els) => els.map((e) => [e.scrollWidth, e.clientWidth, parseFloat(getComputedStyle(e).fontSize)]));
    check('phone card: every outcome label fits its button, 12.5px or more (QA: "Not interested" overflowed)', obFit.every(([s, c, f]) => s <= c + 1 && f >= 12.5), JSON.stringify(obFit));
    check('phone card: no horizontal scroll', await noSideways(), await page.evaluate(() => [...document.querySelectorAll('#main *')].filter((e) => e.getBoundingClientRect().right > document.documentElement.clientWidth + 1).slice(0, 6).map((e) => `${e.tagName}.${e.className}`).join(' | ')));
    check('phone card: no AI / Claude / NHS wording', !(await page.locator('.ds-calls').evaluate((e) => /\b(AI|Claude|NHS)\b|Waiting for Dentally|Happy to be added/.test(e.innerText))));
    await page.evaluate(() => scrollTo(0, 700));
    await settle(page, 300);
    await shot(page, '22b-calls-card-scrolled-390');
    await page.locator('.ds-outcome').getByRole('button', { name: 'Call back' }).click();
    await page.getByRole('dialog', { name: /Call back/ }).waitFor();
    await settle(page, 300);
    await shot(page, '24-callback-picker-390');
    check('phone card: Call back opens its drawer', true);
    // A toast still showing never covers the drawer header (it waits underneath the full-screen drawer).
    const tUnder = await page.evaluate(() => { const t = document.querySelector('.toasts'); const l = document.querySelector('.layer-drawer'); return !!t && !!l && +getComputedStyle(t).zIndex < +getComputedStyle(l).zIndex; });
    check('phone: toasts stay under an open drawer, never over its header', tUnder);
    await page.keyboard.press('Escape');
    await settle(page, 300);
    // They said stop on a 390 phone: the confirm and its buttons fit the screen (QA: "Stop al" was cut off).
    await page.locator('.ds-outcome .more').click();
    await page.locator('.ds-menu').waitFor();
    await page.locator('.ds-menu .mi', { hasText: 'They said stop' }).click();
    await page.locator('.ds-confirm').waitFor();
    await settle(page, 300);
    await shot(page, '24b-stop-confirm-390');
    const cfit = await page.locator('.ds-confirm').evaluate((e) => { const r = e.getBoundingClientRect(); const bs = [...e.querySelectorAll('.ds-modal-foot button')].map((b) => b.getBoundingClientRect()); return r.left >= 0 && r.right <= innerWidth && bs.every((b) => b.left >= 0 && b.right <= innerWidth) && bs.length >= 2; });
    check('phone: the They said stop confirm and its buttons fit a 390 screen', cfit);
    await page.getByRole('button', { name: 'Go back' }).click();
    await settle(page, 300);
    await page.getByRole('button', { name: 'Back to the list' }).click();
    await page.locator('.tabbar').waitFor();
    check('phone card: Back to the list brings the tabs back', await page.locator('.ph-header').isVisible());
    await page.goto(BASE + '/#/settings/meta');
    await page.getByRole('heading', { name: 'Settings' }).waitFor();
    check('reception: no Meta connection tab or keys', (await page.getByText('Meta connection').count()) === 0 && (await page.getByRole('heading', { name: 'Keys' }).count()) === 0);
    await page.goto(`${BASE}/#/p/${mock.ids.morag}`);
    await page.getByRole('heading', { name: /Morag Baird/ }).waitFor();
    await settle(page);
    await shot(page, '26-person-390');
    check('phone person page: sticky Call / WhatsApp / What happened', await page.locator('.sticky-actions').isVisible());
    check('phone person page: no horizontal scroll', await noSideways());
    await page.goto(`${BASE}/#/numbers`);
    await page.locator('.ds-tile').first().waitFor();
    await settle(page);
    await shot(page, '26b-numbers-390');
    check('phone Numbers: no horizontal scroll', await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
    { const short = await shortTargets(page, '.ds-numbers', 44);
      check('C4: phone Numbers controls are 44px+ (the range buttons too)', short.length === 0, short.join(', ')); }
    await page.goto(`${BASE}/#/people`);
    await page.getByRole('heading', { name: 'People' }).waitFor();
    await settle(page);
    await shot(page, '27-people-390');
    check('phone People: no horizontal scroll', await noSideways());
    { const short = await shortTargets(page, '.ds-people', 44);
      check('C4: phone People controls are 44px+ (They rang us, Add someone)', short.length === 0, short.join(', ')); }
    const pStrips = await innerStrips(page);
    check('phone People: no sideways strip inside the page (lists are a picker)', pStrips.length === 0, pStrips.join(', '));
    // The menu under the user's name (header avatar on a phone): Settings and the rest, theme, Sign out.
    await page.getByRole('button', { name: /menu with Settings and Sign out/ }).click();
    await page.getByRole('dialog', { name: 'Amy' }).waitFor();
    await settle(page);
    await shot(page, '29-menu-390');
    check('phone menu (under the name): Settings, Light / Dark / Auto and Sign out', await page.getByRole('dialog', { name: 'Amy' }).getByText('Sign out').isVisible() && await page.getByRole('dialog', { name: 'Amy' }).getByText('Settings').first().isVisible());
    await page.keyboard.press('Escape');
    await page.goto(`${BASE}/#/messages/script`);
    await page.getByText('Never say').first().waitFor();
    await page.getByRole('button', { name: 'Private?' }).click();
    await page.getByText("Yes, we'll offer private treatment as well.").last().waitFor();
    await settle(page);
    await shot(page, '30-what-to-say-390');
    check('They asked chip shows the approved answer large', true);
    const mStrips = await innerStrips(page);
    check('phone Messages: the tabs wrap, no sideways strip', mStrips.length === 0, mStrips.join(', '));
    const msPill = await css(page, '.tabs a[aria-current="page"]', ['borderTopColor', 'borderTopWidth', 'fontWeight']);
    check('gold: phone, the current Messages tab pill has a 2px gold ring and a bold label', isGold('chrome', msPill.borderTopColor) && msPill.borderTopWidth === '2px' && msPill.fontWeight === '600', JSON.stringify(msPill));
    check('phone What to say (in the menu under the name): no bottom tab claims it', (await page.locator('.tab[aria-current="page"]').count()) === 0);
    // dark preview (week 2): make sure it isn't broken
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.goto(`${BASE}/#/calls`);
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.locator('.ds-qrow').first().waitFor();
    await settle(page);
    await shot(page, '31-calls-dark-390');
    const dkTab = await css(page, '.tab[aria-current="page"]', ['borderTopColor', 'content', 'display'], '::before');
    check('gold (dark): the current bottom tab marker uses the lighter gold', dkTab.borderTopColor === GOLD.ink[1] && drawn(dkTab), JSON.stringify(dkTab));
    const dkC = await goldText(page, '.ds-cat .c'); check('dark: the list count on the picker is readable (4.5:1 or more)', dkC.r >= 4.5, `${dkC.r}:1`);
    await page.evaluate(() => scrollTo(0, 0));
    await settle(page);
    const gd = await golds(page);
    check('one gold (dark): Calls list 390', gd.length <= 1, gd.join(' | '));
    void fs;
    await ctx.close();
  });

  // ------------------------------------------------------------ D. invite link (390) and the service worker caches the shell only
  await section('D', async () => {
    const mock = createMock();
    const { ctx, page } = await newPage({ width: 390, height: 844 }, mock, { sw: 'allow' });
    await page.goto(BASE + '/invite/goodtoken');
    await page.getByRole('heading', { name: 'Set your password' }).waitFor();
    await page.getByLabel('New password').fill('short');
    await settle(page, 150);
    await shot(page, '32-invite-390');
    check('invite: strength meter says too short', await page.getByText('Too short: at least 11 characters.').isVisible());
    await page.getByLabel('New password').fill('harbour-lantern-oats-71');
    await page.getByRole('button', { name: 'Save and sign in' }).click();
    await page.getByText('Before you start: our house rules').waitFor();
    check('invite accepted → signed in → house rules', true);
    await page.waitForTimeout(1500);
    const sw = await page.evaluate(async () => {
      const reg = await navigator.serviceWorker.getRegistration();
      const keys = await caches.keys();
      const urls = [];
      for (const k of keys) for (const r of await (await caches.open(k)).keys()) urls.push(new URL(r.url).pathname);
      return { registered: !!reg, urls };
    });
    check('service worker registered', sw.registered);
    check('service worker cache holds the app shell only (no /api/)', sw.urls.length > 0 && !sw.urls.some((u) => u.startsWith('/api')), `${sw.urls.length} files`);
    const ls = await page.evaluate(() => JSON.stringify({ ...localStorage }));
    check('localStorage holds no patient data', !/Morag|07700|KY1|Baird/.test(ls), ls);
    await ctx.close();
  });

  // ------------------------------------------------------------ E. no-password device links (CONTRACT §2.2, owner 16 Nov)
  await section('E', async () => {
    const mock = createMock();
    const { ctx, page } = await newPage({ width: 390, height: 844 }, mock);
    const noSideways = () => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1);
    await page.goto(BASE + '/invite/slowtoken');
    await page.getByRole('heading', { name: 'Checking your link…' }).waitFor();
    check('device link: "Checking your link…" while it loads (not "Set your password")', true);
    await page.getByRole('heading', { name: 'Link not working' }).waitFor();
    check('bad link: plain copy', await page.getByText('This link has expired or was already used. Ask Hamza for a new one.').isVisible());
    await page.goto(BASE + '/invite/devicetoken');
    await page.getByRole('heading', { name: 'Sign in on this device' }).waitFor();
    await settle(page);
    await shot(page, '33-device-link-390');
    check('device link: names the person and has no password field', await page.getByText(/^Hi Bea\. Tap the button below/).isVisible() && (await page.locator('input[type="password"]').count()) === 0);
    check('device link: the phone-lock line sits above the button', await page.getByText('By tapping, you confirm this phone or laptop locks with a passcode, fingerprint or Face ID.', { exact: false }).isVisible());
    check('device link: no sideways scroll at 390', await noSideways());
    const gd = await golds(page);
    check('one gold: the device screen is "Sign in on this device"', gd.length === 1 && /Sign in on this device/.test(gd[0]), gd.join(' | '));
    await page.getByRole('button', { name: 'Sign in on this device' }).click();
    await page.getByText('Before you start: our house rules').waitFor();
    check('device link: one tap, then the house rules', mock.state.kind === 'device');
    await page.getByRole('button', { name: "I've read these" }).click();
    await page.locator('.ds-calls').waitFor();
    check('device link: then Calls', /#\/calls/.test(page.url()));
    await page.goto(BASE + '/#/settings/account');
    await page.getByRole('heading', { name: 'How you sign in' }).waitFor();
    check('My account (link user): How you sign in, no Change password, no 2FA', (await page.getByRole('heading', { name: 'Change password' }).count()) === 0
      && (await page.getByRole('heading', { name: '6-digit code (2FA)' }).count()) === 0 && await page.getByText(/One-tap link/).first().isVisible());
    await shot(page, '34-account-link-390');
    let asked = '';
    page.once('dialog', (d) => { asked = d.message(); void d.dismiss(); });
    await page.getByRole('button', { name: /menu with Settings and Sign out/ }).click();
    await page.getByRole('dialog', { name: 'Bea' }).getByText('Sign out').click();
    await settle(page, 300);
    check('sign out on a link device asks first (and Cancel keeps her in)', asked.startsWith('Sign out on this device?') && mock.state.email === 'bea@example.test', asked);
    await page.keyboard.press('Escape');
    mock.state.revoked = true; // Hamza signs this phone out from Team › Devices
    await page.goto(BASE + '/#/people');
    await page.getByRole('heading', { name: 'Signed out on this device' }).waitFor();
    check('signed out by the owner: "Signed out on this device", the server\'s words, no password form', await page.getByText("You've been signed out on this device. Ask Hamza for a new link.").isVisible() && (await page.getByLabel('Email').count()) === 0);
    await page.getByRole('button', { name: 'Sign in with a password' }).click();
    check('…with the usual form behind a quiet toggle', await page.getByLabel('Email').isVisible());
    await page.goto(BASE + '/#/today');
    await page.reload(); // the app opened afresh on a signed-out link device (GET /api/me → 401 sign_in:link)
    await page.getByRole('heading', { name: 'Signed out on this device' }).waitFor();
    check('…also when the app is opened afresh (boot)', await page.getByText("You've been signed out on this device. Ask Hamza for a new link.").isVisible());
    mock.state.email = null; mock.state.revoked = false; // the server has no session for this browser any more
    await page.goto(BASE + '/login?expired=device');
    await page.getByRole('heading', { name: 'Signed out on this device' }).waitFor();
    check('/login?expired=device: the run-out copy', await page.getByText("This device's sign-in has run out. Ask Hamza for a new link.").isVisible());
    await ctx.close();
  });
  await section('E2', async () => {
    // Hamza opens Bea's link on his own laptop: nothing is used up, and he stays himself.
    const mock = createMock({ signedInAs: 'hamza@example.test', newDevice: true });
    const { ctx, page } = await newPage({ width: 390, height: 844 }, mock);
    const noSideways = () => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1);
    await page.goto(BASE + '/invite/devicetoken-here');
    await page.getByRole('heading', { name: 'Someone is signed in here' }).waitFor();
    check('someone else signed in here: the refusal card with Carry on only', await page.getByText('Hamza is signed in on this device. This link is for Bea').isVisible()
      && (await page.getByRole('button', { name: 'Sign in on this device' }).count()) === 0 && await page.getByRole('button', { name: 'Carry on' }).isVisible());
    await shot(page, '35-device-link-someone-here-390');
    await page.goto(BASE + '/invite/usedtoken');
    await page.waitForURL(/#\/calls/);
    check('signed in + an old used link: straight into the app, no bad-link screen', (await page.getByRole('heading', { name: 'Link not working' }).count()) === 0);
    await page.goto(BASE + '/#/overview');
    // The new-device flag (Needs you, now on Numbers) opens Bea's Devices sheet.
    await page.getByText('Bea signed in on a new device: Safari on iPhone').first().waitFor();
    await page.getByRole('button', { name: 'See devices' }).first().click();
    await page.getByRole('dialog', { name: "Bea's devices" }).waitFor();
    check('new_device flag: "See devices" opens that person\'s Devices', true);
    await page.getByRole('dialog', { name: "Bea's devices" }).getByRole('button', { name: 'Close' }).first().click();
    await page.getByRole('dialog', { name: "Bea's devices" }).waitFor({ state: 'detached' });
    await page.goto(BASE + '/#/settings/team');
    await page.getByRole('columnheader', { name: 'Sign-in' }).waitFor().catch(() => {});
    await page.getByText('One-tap link').first().waitFor();
    check('Team: the Sign-in column says One-tap link / Password + code / Password', await page.getByText('Password + code').first().isVisible() && await page.getByText('Password', { exact: true }).first().isVisible());
    // Add a team member: Reception defaults to One-tap link.
    await page.getByRole('button', { name: 'Add a team member' }).click();
    const sheet = page.getByRole('dialog', { name: 'Add a team member' });
    await sheet.waitFor();
    check('Add a team member: One-tap link is the default for Reception, button "Make sign-in link"', await sheet.getByLabel('One-tap link').isChecked() && await sheet.getByRole('button', { name: 'Make sign-in link' }).isVisible());
    await sheet.getByLabel('Owner').check({ force: true });
    check('…Owner hides the choice: "Owners sign in with a password."', await sheet.getByText('Owners sign in with a password.').isVisible() && (await sheet.getByLabel('One-tap link').count()) === 0 && await sheet.getByRole('button', { name: 'Make invite link' }).isVisible());
    await sheet.getByLabel('Reception').check({ force: true });
    await sheet.getByLabel('First name').fill('Zoe');
    await sheet.getByLabel('Email').fill('zoe@example.test');
    await sheet.getByRole('button', { name: 'Make sign-in link' }).click();
    await page.getByLabel('Password or 6-digit code').fill('123456');
    await page.getByRole('button', { name: 'Carry on' }).click();
    await page.getByText('Sign-in link for Zoe').waitFor();
    check('LinkBox (device): WhatsApp, not email; don\'t open it yourself', await page.getByText(/Send it to Zoe yourself by WhatsApp, not email\..*Don't open it yourself/).isVisible() && mock.state.created[0]?.sign_in_method === 'link');
    check('D7: the link screen shows the full expiry date and time ("Tue 8 Dec, 08:53")', await page.getByText(/runs out at \w{3} \d{1,2} \w{3}, \d\d:\d\d\./).first().isVisible());
    await settle(page);
    await shot(page, '36-team-link-390');
    // Devices: list, sign one out, then all, then the empty state.
    await page.getByRole('button', { name: 'Devices (2)' }).click();
    const dev = page.getByRole('dialog', { name: "Bea's devices" });
    await dev.getByText('Chrome on Windows').waitFor();
    check('Devices: lists each phone and laptop with last used', await dev.getByText('Safari on iPhone').isVisible() && await dev.getByText(/last used/).first().isVisible());
    check('Devices: no sideways scroll at 390', await noSideways());
    await shot(page, '37-devices-390');
    await dev.getByRole('button', { name: 'Sign out', exact: true }).first().click();
    await page.locator('.toast').getByText('Signed out Chrome on Windows').waitFor();
    await dev.getByRole('button', { name: 'Sign out all devices' }).click();
    await page.locator('.toast').getByText('Bea signed out on 1 device').waitFor();
    await dev.getByText("Bea isn't signed in anywhere. Make a sign-in link to add a phone or laptop.").waitFor();
    check('Devices: sign out one, then all; empty state', mock.state.devices.length === 0);
    await dev.getByRole('button', { name: 'Close' }).first().click();
    // A password Reception login switched to a one-tap link.
    let ask = '';
    page.once('dialog', (d) => { ask = d.message(); void d.accept(); });
    await page.getByRole('button', { name: 'Switch to one-tap link' }).first().click();
    await page.getByText('Sign-in link for Amy').waitFor();
    check('Switch to one-tap link: confirm, PATCH, then the sign-in link', ask.startsWith('Switch Amy to a one-tap link?') && mock.state.patched?.sign_in_method === 'link', ask);
    await ctx.close();
  });
  // ------------------------------------------------------------ V1.2 C + D (7 Dec): shell, Board, Call-backs, Numbers, Settings, audit, sign-out
  await section('V12CD', async () => {
    const mock = createMock({ signedInAs: 'hamza@example.test' });
    const { page } = await newPage({ width: 1280, height: 800 }, mock);
    // C9: the never-built /h path is gone (no dead link).
    check('C9: /h is not served any more', (await fetch(`${BASE}/h`)).status === 404);
    // C1: the same top bar on Calls (and People, Numbers) with the pills and Add someone; one search box only.
    mock.state.calling = { open: true, start: '00:00', end: '23:59', closes_at: null, opens_at: null, minutes_left: null, warn: false, any_time: true };
    await page.goto(`${BASE}/#/calls`);
    await page.locator('.ds-calls .ds-tabs').waitFor();
    await settle(page, 500);
    for (const where of ['calls', 'people', 'numbers', 'callbacks']) {
      if (where !== 'calls') { await page.goto(`${BASE}/#/${where}`); await settle(page, 500); }
      const tb = page.locator('header.topbar');
      check(`C1: top bar on ${where}: Add someone, Needs you and the calls pill`, await tb.isVisible() && await tb.getByRole('button', { name: 'Add someone' }).isVisible()
        && await tb.locator('.needs-count').isVisible() && (await tb.locator('.calling-pill').textContent()).includes('Calls: any time'));
      check(`C1: one search box on ${where}`, (await page.locator('#top-search').count()) === 1);
    }
    check('C1: People keeps no second Add / They rang us on a computer', !(await page.evaluate(() => [...document.querySelectorAll('.ds-people .ds-page-head .ds-ph-only')].some((e) => e.getBoundingClientRect().width > 0))));
    // C3: the red bar on every page while the automatic checks haven't run.
    mock.state.heartbeat = { heartbeat: 'late', last_run_at: '2026-11-16T07:40:00.000Z', text: "Claude hasn't checked in since 07:40" };
    for (const where of ['calls', 'people']) {
      await page.goto(`${BASE}/#/${where}`);
      await page.locator('.auto-bar').waitFor({ timeout: 35000 });
      const t = await page.locator('.auto-bar').textContent();
      check(`C3: red automation bar on ${where}, in plain words`, /haven't run since/.test(t) && /no first emails go out/.test(t) && /Dentally/.test(t) && /daily summary/.test(t) && !/Claude/.test(t), t);
    }
    mock.state.heartbeat = null;
    // C4/D8: laptop text 14px, controls 36px+, cards off the background.
    await page.goto(`${BASE}/#/calls`);
    await page.locator('.ds-qrow').first().waitFor();
    await settle(page, 400);
    const px = await page.evaluate(() => ({
      sub: parseFloat(getComputedStyle(document.querySelector('.ds-qrow .sub') || document.body).fontSize),
      meta: parseFloat(getComputedStyle(document.querySelector('.ds-meta') || document.body).fontSize),
      sm: Math.min(...[...document.querySelectorAll('.ds-btn.sm')].filter((e) => e.getBoundingClientRect().height > 0).map((e) => e.getBoundingClientRect().height), 99),
      card: getComputedStyle(document.querySelector('.ds-card')).borderTopColor,
    }));
    check('C4: laptop body text 14px+ (queue lines, meta)', px.sub >= 14 && px.meta >= 14, JSON.stringify(px));
    check('C4: laptop small buttons 36px+', px.sm >= 36, String(px.sm));
    { const short = await shortTargets(page, '.ds-calls', 36);
      check('C4: every control on the Calls card is 36px+ on a laptop (buttons, links, picks)', short.length === 0, short.join(', ')); }
    check('C4: cards have a stronger edge than the page (not the old hairline)', px.card !== 'rgb(188, 205, 190)', px.card);
    const chip = await page.locator('.ds-need').first().count() ? await goldText(page, '.ds-need') : { r: 9, px: 14, w: 600 };
    check('C4: DOB / Address chips readable (WCAG AA)', textOk(chip), `${chip.r}:1 at ${chip.px}px`);
    // C5 + D1: the Board: no sideways text, empty lanes slim, On the list greyed with the reason while details are missing.
    await page.goto(`${BASE}/#/board`);
    await page.locator('.board').waitFor();
    await settle(page, 400);
    check('C5: no sideways text on the Board', await page.evaluate(() => ![...document.querySelectorAll('.board *')].some((e) => /vertical/.test(getComputedStyle(e).writingMode))));
    const slim = await page.evaluate(() => [...document.querySelectorAll('.board > [role="listitem"]')].filter((e) => /\b0\b/.test(e.getAttribute('aria-label') || '') || /empty/.test(e.getAttribute('aria-label') || '')).map((e) => Math.round(e.getBoundingClientRect().width)));
    check('C5: an empty lane collapses to a slim header', slim.every((w) => w <= 100), JSON.stringify(slim));
    const needy = await page.evaluate(() => { const b = [...document.querySelectorAll('.bcard')].find((c) => c.querySelector('.needs')); return b ? b.querySelector('.movebtn')?.getAttribute('aria-label') : null; });
    if (needy) {
      await page.getByRole('button', { name: needy }).click();
      const btn = page.getByRole('dialog').getByRole('button', { name: /On the list/ });
      check('D1: Move to… greys out On the list with the reason', await btn.isDisabled() && /Still missing/.test(await btn.textContent()), await btn.textContent());
      await page.keyboard.press('Escape');
    } else check('D1: a Board card with something missing to try', false);
    // C6 + D3: Call-backs: full width; missed ones listed with their date; Finish these with date + badge; badge = heading.
    mock.state.missedCb = true; mock.state.finishThese = true;
    await page.goto(`${BASE}/#/callbacks`);
    await page.getByRole('heading', { name: /Call-backs today/ }).waitFor();
    await settle(page, 600);
    const head = await page.getByRole('heading', { name: /Call-backs today/ }).textContent();
    const badge = (await page.locator('.ds-nav a', { hasText: 'Call-backs' }).locator('.count').textContent()).trim();
    check('C6: "Call-backs today (N)" agrees with the badge', head.includes(`(${badge})`), `${head} vs ${badge}`);
    check('C6: a missed call-back from an earlier day is on the page, with its date', await page.getByText(/Missed, from an earlier day/).isVisible() && await page.locator('.prow .when.dated', { hasText: /^\w{3} \d{1,2} \w{3}, \d\d:\d\d$/ }).first().isVisible());
    check('C6: Finish these shows the date and a badge', await page.getByText('Not logged').first().isVisible() && await page.getByText(/^Rang \w{3} \d{1,2} \w{3}, \d\d:\d\d$/).first().isVisible());
    check('C6: the page uses the full width', (await page.locator('.cb-page').evaluate((e) => e.getBoundingClientRect().width)) > 800);
    mock.state.missedCb = false; mock.state.finishThese = false;
    // C7 + D2: Numbers: labelled totals; no £ columns while spend data is missing; reception gets no Ads card.
    mock.state.noSpend = true;
    await page.goto(`${BASE}/#/numbers`);
    await page.locator('.ds-tiles').waitFor();
    await settle(page, 400);
    const ths = await page.locator('.ds-ads th').allTextContents();
    check('C7: Ads columns say what they count; no £ columns without spend data', ths.includes('Sign-up forms') && ths.some((t) => /People on the list/.test(t)) && !ths.some((t) => /£|Spend/.test(t)), ths.join('|'));
    check('C7: "+N put in today" and "N sign-up forms today" say what they count', await page.getByText(/put in today/).isVisible() && await page.getByText(/sign-up forms today/).isVisible());
    mock.state.noSpend = false;
    await page.reload(); await page.locator('.ds-ads th').first().waitFor();
    check('C7: with spend data the owner sees the £ columns', (await page.locator('.ds-ads th').allTextContents()).some((t) => /Spend/.test(t)));
    // C8: Overview queue without shifts: "Set your shifts", no time-left maths.
    mock.state.noShifts = true;
    await page.goto(`${BASE}/#/overview`);
    await page.getByRole('link', { name: 'Set your shifts' }).waitFor();
    check('C8: no shifts: "Set your shifts" and no shift maths', !(await page.getByText(/Shift time left/).count()));
    // C2: Settings › Texting hours: plain label, 24-hour pickers, no internal codes.
    await page.goto(`${BASE}/#/settings/calling`);
    await page.getByRole('heading', { name: /^Texts: 08:00–21:00 \(Sundays from 11:00\)$/ }).waitFor();
    const calling = await page.locator('form.card').textContent();
    check('C2: calls have no time limit is explained; no "(D24)"', /Calls have no time limit/.test(calling) && !/\(D\d+\)/.test(calling));
    check('C2: no browser time inputs (they can show AM/PM)', (await page.locator('input[type="time"]').count()) === 0);
    const times = await pickOpts(page.getByLabel('Texts from'));
    check('C2: 24-hour times only (08:00 … 21:00)', times[0].includes('08:00') && times.some((t) => t.includes('21:00')) && !times.some((t) => /AM|PM/i.test(t)), times.slice(0, 3).join(','));
    await page.goto(`${BASE}/#/settings/shifts`);
    await page.getByRole('button', { name: 'Change' }).first().click();
    await page.getByRole('dialog').getByLabel('Start').first().waitFor();
    check('C2: the rota uses the same 24-hour pickers', (await page.locator('input[type="time"]').count()) === 0 && /^09:00/.test((await page.getByRole('dialog').getByLabel('Start').first().textContent()).trim()));
    await page.keyboard.press('Escape');
    // C9: the audit log hides call locks unless asked.
    await page.goto(`${BASE}/#/audit`);
    await page.getByRole('heading', { name: 'Audit log' }).waitFor();
    await page.locator('table.dt tbody tr').first().waitFor();
    check('C9: call locks hidden by default', !(await page.locator('td', { hasText: 'lock_claim' }).count()));
    await page.getByLabel('Show call locks').check();
    await page.locator('td', { hasText: 'lock_claim' }).waitFor();
    check('C9: the toggle shows them', true);
    // D4: no "Coming later" tabs in Messages.
    await page.goto(`${BASE}/#/messages/bounced`);
    await page.locator('nav.tabs').waitFor();
    const tabs = await page.locator('nav.tabs a').allTextContents();
    check('D4: Messages has no WhatsApps to confirm / Bounced emails tabs; an old link lands on Replies', !tabs.some((t) => /WhatsApps to confirm|Bounced emails/.test(t)) && !(await page.getByText('Coming later').count()), tabs.join('|'));
    // D6: one Text rule: the Calls card and the person page block Text with the same reason, word for word.
    mock.state.textsClosed = true;
    await page.goto(`${BASE}/#/calls?p=${mock.ids.morag}`);
    await page.locator('.ds-hero h2', { hasText: 'Morag' }).waitFor();
    const cardWhy = (await page.locator('#text-why').textContent()).trim();
    const textBtn = page.locator('.ds-hero').getByRole('button', { name: 'Text', exact: true });
    check('D6: Calls card: Text shown but blocked, with the reason', await textBtn.isVisible() && await textBtn.isDisabled() && /Texts only go 08:00–21:00/.test(cardWhy), cardWhy);
    await page.goto(`${BASE}/#/p/${mock.ids.morag}`);
    await page.locator('section.texts').waitFor();
    check('D6: the person page gives the same reason and no Send', (await page.locator('section.texts').textContent()).includes(cardWhy) && !(await page.locator('section.texts').getByRole('button', { name: /Send text/ }).count()));
    mock.state.textsClosed = false;
    // D9: sign out always works: a stale security token (403) fetches a fresh one and still signs out on the server.
    mock.state.csrf = 'c'.repeat(64);
    await page.goto(`${BASE}/#/calls`);
    await page.locator('.ds-me').click();
    await page.getByRole('dialog').getByRole('button', { name: 'Sign out' }).click();
    await page.waitForURL(/\/login$/, { timeout: 10000 });
    check('D9: sign-out with a stale token still signs out (server too) and shows sign-in', mock.state.email === null);
    await ctx2(mock);
  });
  async function ctx2(mock0) {
    // D9: the server failing (500) still drops the app's state and shows the sign-in screen; D2: reception's Numbers.
    const mock = createMock({ signedInAs: 'amy@example.test', amyAcked: true });
    const { ctx, page } = await newPage({ width: 1280, height: 800 }, mock);
    await page.goto(`${BASE}/#/numbers`);
    await page.locator('.ds-tiles').waitFor();
    await settle(page, 400);
    check('D2: reception sees no Ads card (no ad sign-ups, no £)', !(await page.locator('.ds-ads').count()) && !(await page.getByText(/£/).count()));
    mock.state.logoutFails = true;
    await page.locator('.ds-me').click();
    await page.getByRole('dialog').getByRole('button', { name: 'Sign out' }).click();
    await page.waitForURL(/\/login\?unconfirmed=1$/, { timeout: 10000 });
    await page.getByLabel('Email').waitFor();
    check('D9: a failed sign-out request still shows the sign-in screen', true);
    check('D9: and says the server could not end the session (close the browser on a shared computer)', await page.getByText(/reach the server to end the session/).waitFor({ timeout: 5000 }).then(() => true, () => false));
    { const p2 = await ctx.newPage(); await p2.goto(`${BASE}/#/calls`); await p2.getByLabel('Email').waitFor({ timeout: 10000 }).catch(() => {});
      check('D9: a new tab on the same computer opens on the sign-in screen too (the session cookie may still be valid)', mock.state.email !== null && await p2.getByLabel('Email').isVisible());
      await p2.close(); }
    // D8: the phone keeps its own sizes (44–48px targets, 13px meta).
    const ph = await newPage({ width: 390, height: 844 }, createMock({ signedInAs: 'amy@example.test', amyAcked: true }));
    await ph.page.goto(`${BASE}/#/callbacks`);
    await ph.page.locator('.tabbar').waitFor();
    const tabH = await ph.page.locator('.tabbar .tab').first().evaluate((e) => e.getBoundingClientRect().height);
    const metaPx = await ph.page.evaluate(() => { const m = document.querySelector('.meta'); return m ? parseFloat(getComputedStyle(m).fontSize) : 13; });
    check('D8: phone tabs stay 44px+ and phone text sizes are unchanged', tabH >= 44 && metaPx === 13, `${tabH} ${metaPx}`);
    void mock0;
  }
} catch (e) {
  failed++;
  results.push(`FAIL  exception: ${e.message.split('\n')[0]}`);
  console.error(e);
  if (lastPage) await lastPage.screenshot({ path: join(SHOTS, '_failure.png') }).catch(() => {});
} finally {
  check('no console errors (CSP violations would show here)', consoleErrors.length === 0, consoleErrors.slice(0, 5).join(' || '));
  check('no request left 127.0.0.1', outbound.length === 0, outbound.slice(0, 5).join(', '));
  await browser.close();
  php.kill();
  rmSync(cfg, { recursive: true, force: true });
  console.log(results.join('\n'));
  console.log(`\n${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
}
