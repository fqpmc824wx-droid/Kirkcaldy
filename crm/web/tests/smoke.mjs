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
import { join } from 'node:path';
import { createMock } from './mock-api.mjs';

// Playwright is preinstalled globally in this container (never reinstalled here); resolve it via require.
const require = createRequire(import.meta.url);
const { chromium } = (() => { try { return require('playwright'); } catch { return require('/opt/node22/lib/node_modules/playwright'); } })();

const WEB = new URL('..', import.meta.url).pathname;
const API = join(WEB, '..', 'api');
const SHOTS = join(WEB, 'screenshots');
const PORT = 8093;
const BASE = `http://127.0.0.1:${PORT}`;
mkdirSync(SHOTS, { recursive: true });

const results = [];
let failed = 0;
const check = (name, cond, extra = '') => { results.push(`${cond ? 'PASS' : 'FAIL'}  ${name}${extra ? ` (${extra})` : ''}`); if (!cond) failed++; };

const cfg = mkdtempSync(join(tmpdir(), 'kd-fe-'));
const php = spawn('php', ['-S', `127.0.0.1:${PORT}`, join(API, 'dev/router.php')], { env: { ...process.env, KD_CONFIG_DIR: cfg, KD_WEB_DIST: join(WEB, 'dist') }, stdio: 'ignore' });
await new Promise((r) => setTimeout(r, 700));

const browser = await chromium.launch();
const outbound = [];
let lastPage = null;
const consoleErrors = [];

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
    'rgb(128, 98, 40)', 'rgb(155, 118, 41)', 'rgb(184, 150, 79)', 'rgb(195, 163, 99)', 'rgb(211, 176, 106)']); // accents
  return [...document.querySelectorAll('body *')].filter((e) => {
    const s = getComputedStyle(e);
    if (s.visibility === 'hidden' || ![s, getComputedStyle(e, '::before'), getComputedStyle(e, '::after')].some((x) => g.has(x.backgroundColor))) return false;
    const r = e.getBoundingClientRect();
    return r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < innerHeight;
  }).map((e) => (e.textContent || '').trim().slice(0, 40));
});
// Gold accents (GOLD.md), as computed rgb(): [light, dark]. The line and on-chrome golds are the same in both themes.
const GOLD = { ink: ['rgb(128, 98, 40)', 'rgb(211, 176, 106)'], num: ['rgb(155, 118, 41)', 'rgb(211, 176, 106)'], line: ['rgb(184, 150, 79)'], chrome: ['rgb(195, 163, 99)'] };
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
  {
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
    check('Calls: four tabs by need (All · Missing date of birth · Address to fix · Family) with counts',
      (await page.locator('.ds-calls .ds-tab').allTextContents()).map((t) => t.replace(/\d+/g, '').trim()).join('|') === 'All|Missing date of birth|Address to fix|Family'
      && (await page.locator('.ds-calls .ds-tab .c').count()) === 4);
    await page.locator('.ds-hero').waitFor();
    check('Calls: the first person opens by themselves', await page.locator('.ds-hero h2').isVisible());
    await page.locator('.ds-qrow', { hasText: 'Morag Baird' }).click();
    await page.locator('.ds-hero h2', { hasText: 'Morag Baird' }).waitFor();
    check('Calls: the staff-only line shows when it is set', (await page.locator('.ds-staff-strip').textContent()).includes('Staff only · Also a patient at Example Dental House'));
    check('Calls: Call, WhatsApp and Text with the OK-to-call pill', await page.getByRole('button', { name: /Call Morag/ }).isVisible() && await page.locator('.ds-pill.ok').isVisible());
    check('Calls: needs chips, sign-up grid and family table', (await page.locator('.ds-need').count()) >= 1 && (await page.locator('.ds-kv.kv3 > div').count()) === 6 && await page.locator('.ds-fam .ds-table').isVisible());
    const stepPx = await page.locator('.ds-step.now .p').evaluate((e) => parseFloat(getComputedStyle(e).fontSize));
    check('Calls: the current script step is big (20px or more)', stepPx >= 20, String(stepPx));
    check('Calls: outcome bar with keys D N B X M and "of"', (await page.locator('.ds-outcome .ds-kbd').allTextContents()).join('') === 'DNBXM' && /of/.test(await page.locator('.ds-outcome .pos').textContent()));
    const banned = await page.locator('.ds-calls').evaluate((e) => /\b(AI|Claude|NHS)\b|Waiting for Dentally|Happy to be added/.test(e.innerText));
    check('Calls: no AI / Claude / NHS / "Waiting for Dentally" / consent-tick wording', !banned);
    await page.keyboard.press('b');
    await page.getByRole('dialog', { name: /Call back/ }).waitFor();
    check('Calls: B opens Call back', true);
    await page.keyboard.press('Escape');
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
    await page.getByRole('button', { name: /Save & next/ }).click();
    check('Take details: Save & next waits for They confirmed', await page.getByText(/tick They confirmed/).isVisible());
    check('Take details: no consent tick, no banned words', (await page.locator('.ds-drawer').getByText(/Happy to be added/).count()) === 0 && await noBanned('.ds-drawer'));
    await page.keyboard.press('Escape');
    await settle(page, 300);
    await page.keyboard.press('m');
    await page.locator('.ds-menu').waitFor();
    check('More: voicemail, wrong number, prefers messages, Ask Hamza, staff-only note, They said stop', (await page.locator('.ds-menu .mi').count()) === 6 && /They said stop/.test(await page.locator('.ds-menu').textContent()));
    await page.keyboard.press('s');
    await page.getByRole('alertdialog', { name: /Stop all contact with Morag/ }).waitFor();
    check('They said stop: a centred confirm that says what happens', /every call list/.test(await page.locator('.ds-confirm').textContent()));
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
    await page.keyboard.press('Escape');
    await settle(page, 300);
    const txt = page.getByRole('button', { name: /^Text$/ });
    if (await txt.isEnabled()) {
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
    const outReq = page.waitForRequest((q) => /\/outcome$/.test(q.url()));
    await page.getByRole('button', { name: /Save & next/ }).click();
    const ob = JSON.parse((await outReq).postData() || '{}');
    await page.locator('.toast').getByText(/Details saved/).first().waitFor();
    check('Take details: Save & next logs Got details (read back) and moves on', ob.outcome === 'got_details' && ob.extra?.details?.confirmed_read_back === true && ob.extra.details.persons?.[0]?.dob === '1984-05-03');
    await settle(page, 400);
    await shot(page, '03a-calls-1280');
    // The old screens stay for the owner's reports; the rest of this run checks them.
    await page.goto(`${BASE}/#/today`);
    await page.getByText('Ring next ·').first().waitFor();
    await settle(page);
    await shot(page, '03-today-1280');
    await oneGold(page, 'Today 1280');
    // Gold accents (GOLD.md): every promised touch is there and gold; gold text stays readable.
    const railMark = await css(page, '.rail a[aria-current="page"]', ['borderLeftColor', 'borderLeftWidth', 'content', 'display'], '::before');
    check('gold: the current page in the side menu has a 2px gold marker', isGold('chrome', railMark.borderLeftColor) && railMark.borderLeftWidth === '2px' && drawn(railMark), JSON.stringify(railMark));
    const railEdge = await css(page, '.rail', ['borderRightColor', 'borderRightWidth']);
    check('gold: a 2px gold line runs down the side menu edge', isGold('chrome', railEdge.borderRightColor) && railEdge.borderRightWidth === '2px', JSON.stringify(railEdge));
    const brand = await css(page, '.rail .product', ['color', 'display']);
    check('gold: "Team" under the gold logo is gold', isGold('chrome', brand.color) && brand.display !== 'none', JSON.stringify(brand));
    const clinic = await css(page, '.rail .clinic', ['color', 'display']);
    check('gold: the practice name "Dental & Implant Clinic" shows in gold under the logo', isGold('chrome', clinic.color) && clinic.display !== 'none' && (await page.locator('.rail .clinic').textContent()) === 'Dental & Implant Clinic', JSON.stringify(clinic));
    check('gold: the big "to ring" number is gold', isGold('num', (await css(page, '.ring-next-card .rn-n', ['color'])).color));
    check("gold: Today's tile numbers are gold", isGold('num', (await css(page, '.tiles.today .n:not(.alert)', ['color'])).color));
    const rnBorder = await css(page, '.ring-next-card', ['borderTopColor', 'borderTopWidth']);
    check('gold: the Ring next card has a fine gold border', isGold('line', rnBorder.borderTopColor) && rnBorder.borderTopWidth === '1px', JSON.stringify(rnBorder));
    const hRule = await css(page, 'h1.display', ['borderImageSource', 'content', 'display'], '::after'), hDia = await css(page, 'h1.display', ['borderTopColor', 'transform', 'content', 'display'], '::before');
    check('gold: a gold line with a gold diamond under the page heading', (hRule.borderImageSource || '').includes(GOLD.line[0]) && drawn(hRule) && isGold('line', hDia.borderTopColor) && hDia.transform !== 'none' && drawn(hDia), `${hRule.borderImageSource} ${hDia.borderTopColor}`);
    await goldLarge(page, '.ring-next-card .rn-n', 'the big "to ring" number');
    await goldLarge(page, '.tiles.today .n:not(.alert)', "Today's tile number");
    await goldSmall(page, '.rail .product', '.rail .product');
    await goldSmall(page, '.rail .clinic', '.rail .clinic');
    check('Today shows the practice card', await page.getByText('Try it once on the Practice Patient').isVisible());
    check('calling pill', await page.getByText('Calls open until 21:00').first().isVisible());
    await page.locator('.ring-next-card').focus(); await page.keyboard.press('Shift+Tab'); await page.keyboard.press('Tab');
    const cardRing = await ring();
    check('focus ring: the Ring next card (gold inside, lifted shadow) shows the outline when tabbed to', ringOk(cardRing), cardRing);

    // Ring next via the N key
    await page.keyboard.press('n');
    await page.getByRole('heading', { name: /Morag Baird/ }).waitFor();
    await settle(page, 500);
    await shot(page, '04-ringnext-1280');
    await oneGold(page, 'Ring next 1280');
    check('why now line', await page.getByText('Call-back she asked for, 09:30').first().isVisible());
    check('queue shows Hamza\'s lock pill', await page.getByText('Hamza is on this call').isVisible());
    check('rail folded to 64px in call mode', (await page.locator('.rail').boundingBox()).width <= 64);
    // An outcome key without Call asks "Rang from another phone?"
    await page.keyboard.press('1');
    await page.getByText('Rang from another phone?').waitFor();
    check('"Rang from another phone?" on 1 without a dial', true);
    await page.getByRole('button', { name: 'Cancel' }).click();
    // Call (tel: goes nowhere in the test; it is not a network request)
    await page.getByRole('button', { name: /^Call 07700 900123/ }).click();
    await settle(page);
    const dialled = mock.state.log.some((e) => e.path === '/api/dials');
    check('Call posts /api/dials with the lock token', dialled);
    await page.keyboard.press('1');
    await page.getByText("Send the free 'missed you' WhatsApp?").waitFor();
    await shot(page, '05-offer-whatsapp-1280');
    check('toast says what happens next', await page.locator('.toast').getByText('No answer logged · next try Tue afternoon').isVisible());
    check('toasts are in an aria-live region', (await page.locator('.toasts').getAttribute('aria-live')) === 'polite');
    await page.keyboard.press('Escape');
    await page.getByRole('heading', { name: /Ewan Keddie/ }).waitFor({ timeout: 4000 });
    check('auto-advance to the next person after the offer', true);
    // Undo while the toast shows
    await page.keyboard.press('u');
    await page.locator('.toast').getByText('Undone').waitFor();
    check('U undoes within 10 s (POST /api/activity/{id}/undo)', mock.state.log.some((e) => /\/api\/activity\/.+\/undo/.test(e.path)));

    // Got details on Ewan: 31/02 refused, 120884 read back in words
    await page.getByRole('button', { name: /^Call 07700 900456/ }).click();
    await settle(page);
    await page.keyboard.press('4');
    await page.getByRole('dialog', { name: /Got details/ }).waitFor();
    await settle(page, 200);
    const focused = await page.evaluate(() => { const a = document.activeElement; return a ? `${a.tagName}#${a.id}.${a.className}[${a.getAttribute('aria-label') || ''}]` : ''; });
    check('Got details opens with the keyboard in the DOB day box (never on Close)', /-dob-dd/.test(focused), focused);
    const dd = page.locator('[id$="-dob-dd"]').first();
    await dd.click();
    await page.keyboard.type('31021990');
    await settle(page, 200);
    check('31/02/1990 refused inline', await page.getByText("That date doesn't exist.").first().isVisible());
    const errSq = await css(page, '.err', ['borderTopWidth', 'width', 'content', 'display'], '::before');
    check('the error square is drawn with a 4px border (forced colours keep borders, not backgrounds)', errSq.borderTopWidth === '4px' && errSq.width === '8px' && drawn(errSq), JSON.stringify(errSq));
    await page.locator('[id$="-dob-yyyy"]').first().fill('');
    await page.locator('[id$="-dob-mm"]').first().fill('');
    await dd.fill('');
    await dd.click();
    await page.keyboard.type('120884');
    await settle(page, 200);
    const words = await page.locator('.dob-words').first().textContent();
    check('120884 → "Sunday 12 August 1984 · age 42"', (words || '').includes('Sunday 12 August 1984 · age 42'), words || '');
    await page.getByLabel('First line').fill('14');
    await page.getByLabel('First line').blur();
    check('first-line check passes a house number', !(await page.getByText('Add a house number or house name.').isVisible()));
    await page.getByLabel('First line').fill('KY1 2XX');
    await page.getByLabel('First line').blur();
    check('first line that is only a postcode refused', await page.getByText('Add a house number or house name.').isVisible());
    await page.getByLabel('First line').fill('Example');
    await page.getByLabel('First line').blur();
    check('first line of one word with no number refused', await page.getByText('Add a house number or house name.').isVisible());
    await page.getByLabel('First line').fill('Rose Cottage');
    await page.getByLabel('First line').blur();
    check('a two-word house name is accepted', !(await page.getByText('Add a house number or house name.').isVisible()));
    await page.getByLabel('First line').fill('14 Example Road');
    await page.getByLabel('First line').blur();
    await shot(page, '06-got-details-1280');
    await oneGold(page, 'Got details 1280');
    await page.getByRole('button', { name: /Read it back/ }).click();
    const rb = await page.locator('.answer-text').first().textContent();
    check('read-back sentence', /born the 12th of August 1984, at 14 Example Road, KY1 2XX/.test(rb || ''), rb || '');
    await shot(page, '07-read-back-1280');
    await oneGold(page, 'Read back 1280');
    await page.getByRole('button', { name: /They said yes: save/ }).click();
    await page.locator('.toast').getByText(/Details saved/).waitFor();
    const saved = mock.state.log.filter((e) => e.path.endsWith('/outcome')).pop();
    check('got_details outcome posted with CSRF header', !!saved && saved.csrf === mock.state.csrf);
    await settle(page, 1800);

    // Person page: masked DOB, logged Show, history with ◆ Claude
    await page.goto(`${BASE}/#/p/${mock.ids.morag}`);
    await page.getByRole('heading', { name: /Morag Baird/ }).waitFor();
    await settle(page);
    await shot(page, '08-person-1280');
    const pcBorder = await css(page, '.person-header', ['borderTopColor', 'borderTopWidth']);
    check('gold: the person card has a fine gold border', isGold('line', pcBorder.borderTopColor) && pcBorder.borderTopWidth === '1px', JSON.stringify(pcBorder));
    await oneGold(page, 'Person 1280');
    check('Claude badge in history', await page.locator('.claude-badge').first().isVisible());
    check('one-text meter', await page.getByText('Text: used Fri 09:13').first().isVisible());
    check('DOB masked by default', await page.getByText('Born ••/••/2015').isVisible());
    await page.getByRole('button', { name: 'Show date of birth' }).click();
    await page.getByText('Born 03/05/2015').waitFor();
    check('Show reveals and writes one reveal per view', mock.state.reveals.length === 1);

    // Send a text (§9.22): templates, live counter, plain-English problems, Waiting to send → cancel
    const tx = page.locator('section.texts');
    check('Send a text panel with the six templates', (await tx.locator('select option').count()) === 6);
    check('texts cost money note', await tx.getByText(/Texts cost money\. Most people only need one\. Texts sent from here so far: 0/).isVisible());
    check('live counter: one text', /\d+\/160 characters · 1 text/.test(await tx.locator('[aria-live]').textContent()));
    await tx.locator('textarea').fill('Hi Morag 😊 see you soon');
    check('emoji: plain-English problem and Send off', /Plain letters only/.test(await tx.locator('[aria-live]').textContent()) && await tx.getByRole('button', { name: 'Send text' }).isDisabled());
    await tx.locator('textarea').fill('x'.repeat(161));
    check('161 characters: too long (two texts)', /Too long: 161 of 160/.test(await tx.locator('[aria-live]').textContent()));
    await tx.locator('textarea').fill('Hi Łukasz and Zoë, see you soon.');
    check('accented names are made plain, not refused', /^\d+\/160 characters · 1 text$/.test(await tx.locator('[aria-live]').textContent()));
    await tx.locator('textarea').fill('Hi Morag ☺ see you');
    check('the refused character is named', /take out ☺/.test(await tx.locator('[aria-live]').textContent()));
    await tx.locator('select').selectOption({ label: 'Write my own' });
    check("'Write my own' untouched can't be sent", /Write your message after the greeting/.test(await tx.locator('[aria-live]').textContent()) && await tx.getByRole('button', { name: 'Send text' }).isDisabled());
    await tx.locator('select').selectOption({ label: 'Reminder' });
    check('template fills the first name', (await tx.locator('textarea').inputValue()).startsWith('Hi Morag, reminder from Kirkcaldy Dental'));
    await settle(page);
    await shot(page, '08b-person-send-text-1280');
    await tx.getByRole('button', { name: 'Send text' }).click();
    await page.locator('.toast').getByText(/Text queued\. Claude sends it through Dentally/).waitFor();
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
    check('after a reload and Cancel, the composer is filled again', (await tx.locator('textarea').inputValue()).startsWith('Hi Morag,') && (await tx.locator('select').inputValue()) === 'X1');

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
    await page.locator('table.dt').waitFor();
    await settle(page);
    await shot(page, '11-people-list-1280');
    check('People list shows ages, never a DOB', !(await page.locator('table.dt').textContent()).match(/\d{2}\/\d{2}\/\d{4}/));
    const spill = await page.locator('table.dt td').evaluateAll((tds) => tds.filter((td) => [...td.children].some((c) => c.getBoundingClientRect().right > td.getBoundingClientRect().right + 1)).length);
    check('People 1280: no pill or status spills out of its cell', spill === 0, `${spill} cells`);
    await page.goto(`${BASE}/#/people?list=stopped`);
    await page.getByRole('heading', { name: 'Stopped' }).waitFor();
    await page.locator('tr.stopped').first().waitFor();
    check('Stopped list: greyed rows with STOP pill and the number hidden', (await page.locator('tr.stopped').first().textContent()).includes('STOP') && !(await page.locator('tr.stopped').first().textContent()).includes('900123'));
    await page.goto(`${BASE}/#/numbers/overview`);
    await page.getByRole('heading', { name: 'Numbers' }).waitFor();
    await page.locator('.bars').first().waitFor();
    await settle(page);
    await shot(page, '11b-numbers-1280');
    check('Numbers v1: four tiles and the four panels', (await page.locator('.tiles-4 .tile').count()) === 4 && (await page.locator('.num-cols .bars').count()) === 4);
    check('Numbers v1: calls by person and how calls ended', await page.getByText('No answer: 3').isVisible());
    await oneGold(page, 'Numbers 1280');
    await page.goto(`${BASE}/#/board`);
    await page.getByRole('heading', { name: 'Board' }).waitFor();
    await settle(page);
    await shot(page, '12-board-1280');
    check('Board: 3 folded lanes', (await page.locator('.lane-folded').count()) === 3);
    check('Board: all 7 lanes fit 1280px without sideways scrolling', await page.locator('.board').evaluate((el) => el.scrollWidth <= el.clientWidth + 1));
    await oneGold(page, 'Board 1280');
    await page.getByRole('button', { name: 'Move Derek Moffat to another stage' }).click();
    await page.getByRole('dialog', { name: /Move Derek Moffat/ }).getByRole('button', { name: 'On the list' }).click();
    await page.getByText(/Still missing Derek's address/).waitFor();
    check('Board guard: On the list refused while something is missing (keyboard Move to…)', true);
    await page.getByRole('button', { name: 'Move Derek Moffat to another stage' }).click();
    await page.getByRole('dialog', { name: /Move Derek Moffat/ }).getByRole('button', { name: 'Not going ahead' }).click();
    await page.getByRole('dialog', { name: /Not going ahead/ }).waitFor();
    check('Board guard: Not going ahead asks for a reason and "no more contact"', await page.getByText('Do they want no more contact?').isVisible());
    await page.keyboard.press('Escape');

    // Calling window: closed → "Calls open at 08:00"
    mock.state.calling = { open: false, start: '08:00', end: '08:31', closes_at: null, opens_at: '2026-11-17T08:00:00.000Z', minutes_left: null, warn: false };
    await page.goto(`${BASE}/#/p/${mock.ids.derek}`);
    await page.getByRole('heading', { name: /Derek Moffat/ }).waitFor();
    await settle(page, 600);
    check('closed window: the Call button reads "Calls open at 08:00"', await page.getByRole('button', { name: 'Calls open at 08:00' }).isVisible());
    check('landline: WhatsApp says why', await page.getByRole('button', { name: 'Landline: no WhatsApp' }).isVisible());
    check('landline: Send a text says why, no composer', await page.getByText("That's a landline: it can't get texts.").isVisible() && (await page.locator('section.texts textarea').count()) === 0);
    await shot(page, '13-person-closed-landline-1280');
    await page.goto(`${BASE}/#/next`);
    await page.getByText('Calls open at 08:00.').first().waitFor();
    check('Ring next refuses outside the window (422 outside_window)', true);
    mock.state.calling = { open: true, start: '08:00', end: '21:00', closes_at: '2026-11-16T21:00:00.000Z', opens_at: null, minutes_left: 700, warn: false };

    // Idle lock curtain
    await page.goto(`${BASE}/#/today`);
    await page.getByText('Ring next ·').first().waitFor();
    mock.state.idle = true;
    await page.goto(`${BASE}/#/board`);
    await page.getByText('Locked after 30 minutes. Enter your password to carry on.').waitFor();
    check('behind the curtain the screens are unmounted: no patient data in the DOM (V26)',
      (await page.locator('.ring-next-card, .shell, nav, table').count()) === 0 && (await page.getByText('Ring next ·').count()) === 0);
    await shot(page, '14-idle-curtain-1280');
    await page.getByLabel('Password', { exact: true }).fill('harbour-lantern-oats-71');
    await page.getByRole('button', { name: 'Unlock' }).click();
    await page.getByRole('heading', { name: 'Board' }).waitFor();
    check('idle curtain unlocks and the request is retried', !mock.state.idle);

    check('polls send X-KD-Background: 1', mock.state.log.some((e) => e.path === '/api/shell' && e.background));
    check('every unsafe request carried the CSRF token', mock.state.csrfFailures === 0, `${mock.state.csrfFailures} failures`);
    await ctx.close();
  }

  // ------------------------------------------------------------ B. owner (1280): code step, Overview, undo Stop with re-auth, settings, audit
  {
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
    await page.goto(`${BASE}/#/overview`);
    await page.getByRole('heading', { name: 'Monday 16 November' }).waitFor();
    await settle(page, 500);
    await shot(page, '16-overview-1280');
    const g = await golds(page);
    check('Overview: the only gold is the top Needs you action', g.length === 1 && /Ring now/.test(g[0]), g.join(' | '));
    check('gold: Overview key numbers are gold', isGold('num', (await css(page, '.tiles.four .tile .n', ['color'])).color));
    await goldLarge(page, '.tiles.four .tile .n', 'Overview tile number');
    const ovNone = await css(page, '.tiles.four .tile .n.none', ['color']);
    check('Overview: a tile with no data shows its dash in grey, never as a gold key number', !!ovNone.color && !Object.values(GOLD).flat().includes(ovNone.color), JSON.stringify(ovNone));
    check('gold: Overview Queue "to ring" number is gold', isGold('ink', (await css(page, '.q-n', ['color'])).color) && /^\d+$/.test((await page.locator('.q-n').textContent()) || ''));
    await goldSmall(page, '.q-n', 'Overview Queue number');
    const ovDia = await css(page, 'h1.display', ['borderTopColor', 'content', 'display'], '::before');
    check('gold: Overview heading has the gold rule and diamond', isGold('line', ovDia.borderTopColor) && drawn(ovDia), JSON.stringify(ovDia));
    check('owner rail at 1280x800: the gold practice name and "Team" line show and the rail still fits without scrolling', await page.evaluate(() => { const r = document.querySelector('.rail'), shown = (q) => !!r.querySelector(q) && getComputedStyle(r.querySelector(q)).display !== 'none'; return shown('.product') && shown('.clinic') && r.scrollHeight <= r.clientHeight; }));
    check('Overview tile 2 waits for ad data', await page.getByText('Waiting for ad data').isVisible());
    const tileH = await page.locator('.tiles.four .tile').evaluateAll((els) => els.map((e) => Math.round(e.getBoundingClientRect().height)));
    check('Overview: the four tiles are the same height', tileH.length === 4 && new Set(tileH).size === 1, tileH.join(','));
    check('Overview uses initials', await page.getByText('Missed call-back · C.R. 08:45 · Amy').isVisible());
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
    await page.getByLabel('Calls open').waitFor();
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
    await page.getByLabel('Mode for Waiting list form').selectOption('live');
    await page.getByLabel('Mode for TEST – Lead Desk (do not use)').selectOption('test');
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
  }

  // ------------------------------------------------------------ C. reception on the phone (390)
  {
    const mock = createMock({ signedInAs: 'amy@example.test', amyAcked: true });
    const { ctx, page } = await newPage({ width: 390, height: 844 }, mock);
    await page.goto(BASE + '/#/today');
    await page.getByText('Ring next ·').first().waitFor();
    await settle(page);
    await shot(page, '21-today-390');
    await oneGold(page, 'Today 390');
    check('phone: bottom tabs with the charcoal disc', await page.locator('.tab-disc').isVisible());
    const tabGold = await page.locator('.tabbar').evaluate((el) => [...el.querySelectorAll('*')].some((e) => getComputedStyle(e).backgroundColor === 'rgb(138, 106, 44)'));
    check('phone: no gold fill in the tab bar', !tabGold);
    const tabMark = await css(page, '.tab[aria-current="page"]', ['borderTopColor', 'borderTopWidth', 'width', 'content', 'display'], '::before');
    check('gold: phone, the current bottom tab has a 3px x 28px gold marker', isGold('ink', tabMark.borderTopColor) && tabMark.borderTopWidth === '3px' && tabMark.width === '28px' && drawn(tabMark), JSON.stringify(tabMark));
    check('phone Today: More is not marked (Today owns the page)', (await page.locator('.tab.in-more').count()) === 0);
    check('gold: phone, the "4 to ring" number on the card is gold', isGold('ink', (await css(page, '.ring-next-card .rn-sep .tnum', ['color'])).color));
    await goldSmall(page, '.ring-next-card .rn-sep .tnum', 'phone Ring next count');
    const small = await page.evaluate(() => [...document.querySelectorAll('button, a.btn, a.tab, input, select, .ring-next-card')].filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && r.height < 48 && !e.closest('.sprite') && !(e.tagName === 'INPUT' && ['radio', 'checkbox'].includes(e.type)); }).map((e) => (e.textContent || e.getAttribute('aria-label') || e.tagName).trim().slice(0, 24)));
    check('phone: touch targets ≥ 48px on Today', small.length === 0, small.join(' | '));
    const fs = await page.evaluate(() => getComputedStyle(document.createElement('input')).fontSize);
    // Against clientWidth, not innerWidth: on a phone innerWidth grows with the overflow, so that check always passed.
    const noSideways = () => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1);
    check('phone Today: no horizontal scroll', await noSideways());
    await page.goto(BASE + '/#/settings/meta');
    await page.getByRole('heading', { name: 'Settings' }).waitFor();
    check('reception: no Meta connection tab or keys', (await page.getByText('Meta connection').count()) === 0 && (await page.getByRole('heading', { name: 'Keys' }).count()) === 0);
    await page.goto(BASE + '/#/today');
    await page.getByText('Ring next ·').first().waitFor();
    await page.locator('.ring-next-card').click();
    await page.getByRole('heading', { name: /Morag Baird/ }).waitFor();
    await settle(page, 500);
    await shot(page, '22-ringnext-390');
    await oneGold(page, 'Ring next 390');
    await page.getByRole('button', { name: /^Call 07700 900123/ }).click();
    await page.getByRole('dialog', { name: 'How did it go with Morag?' }).waitFor();
    await settle(page);
    await shot(page, '23-outcome-sheet-390');
    check('phone: the outcome sheet rises after Call', true);
    await page.getByRole('button', { name: /Call back…/ }).click();
    await page.getByRole('dialog', { name: 'Call back…' }).waitFor();
    await settle(page);
    await shot(page, '24-callback-picker-390');
    await page.getByText('Later today 17:30 · Hamza').click();
    await page.getByLabel('What they said (optional)').fill('after work');
    await page.getByRole('button', { name: 'Book call-back' }).click();
    await page.locator('.toast').getByText(/Call-back booked/).waitFor();
    check('call-back booked from the outcome sheet', true);
    await settle(page, 1800);
    await page.getByRole('heading', { name: /Ewan Keddie/ }).waitFor();
    await page.getByRole('button', { name: /^Call 07700 900456/ }).click();
    await page.getByRole('dialog', { name: /How did it go/ }).waitFor();
    await page.getByRole('button', { name: /Got details…/ }).click();
    await page.getByRole('dialog', { name: /Got details/ }).waitFor();
    await page.locator('[id$="-dob-dd"]').first().fill('120884');
    await settle(page, 200);
    await shot(page, '25-got-details-390');
    await page.keyboard.press('Escape');
    await page.goto(`${BASE}/#/p/${mock.ids.morag}`);
    await page.getByRole('heading', { name: /Morag Baird/ }).waitFor();
    await settle(page);
    await shot(page, '26-person-390');
    check('phone person page: sticky Call / WhatsApp / What happened', await page.locator('.sticky-actions').isVisible());
    check('phone person page: no horizontal scroll', await noSideways());
    await page.goto(`${BASE}/#/numbers/overview`);
    await page.locator('.bars').first().waitFor();
    await settle(page);
    await shot(page, '26b-numbers-390');
    check('phone Numbers: no horizontal scroll', await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
    await page.goto(`${BASE}/#/people`);
    await page.getByRole('heading', { name: 'People' }).waitFor();
    await settle(page);
    await shot(page, '27-people-390');
    check('phone People: no horizontal scroll', await noSideways());
    const pStrips = await innerStrips(page);
    check('phone People: no sideways strip inside the page (lists are a picker)', pStrips.length === 0, pStrips.join(', '));
    await page.goto(`${BASE}/#/board`);
    await page.getByRole('heading', { name: 'Board' }).waitFor();
    await page.locator('.acc summary').first().click();
    await settle(page);
    await shot(page, '28-board-390');
    const moreMark = await css(page, '.tab.in-more', ['color', 'fontWeight']), moreBar = await css(page, '.tab.in-more', ['borderTopColor', 'borderTopWidth', 'content', 'display'], '::before');
    check('gold: phone Board (reached through More): the More tab carries the gold marker and a bold label', isGold('ink', moreBar.borderTopColor) && moreBar.borderTopWidth === '3px' && drawn(moreBar) && moreMark.fontWeight === '600', `${JSON.stringify(moreMark)} ${JSON.stringify(moreBar)}`);
    await page.getByRole('button', { name: 'More' }).click();
    await page.getByRole('dialog', { name: 'More' }).waitFor();
    await settle(page);
    await shot(page, '29-more-390');
    const moreCur = page.locator('.more-list a[aria-current="page"]');
    const moreCurBar = await css(page, '.more-list a[aria-current="page"]', ['borderLeftColor', 'borderLeftWidth', 'content', 'display'], '::before');
    check('gold: the More sheet marks the page you are on (Board) with a gold bar', (await moreCur.count()) === 1 && /Board/.test((await moreCur.textContent()) || '') && isGold('ink', moreCurBar.borderLeftColor) && moreCurBar.borderLeftWidth === '2px' && drawn(moreCurBar), JSON.stringify(moreCurBar));
    check('More sheet has Light / Dark / Auto and Sign out', await page.getByText('Sign out').isVisible());
    await page.keyboard.press('Escape');
    await page.goto(`${BASE}/#/messages/script`);
    await page.getByText('Never say').waitFor();
    await page.getByRole('button', { name: 'Private?' }).click();
    await page.getByText("Yes, we'll offer private treatment as well.").last().waitFor();
    await settle(page);
    await shot(page, '30-what-to-say-390');
    check('They asked chip shows the approved answer large', true);
    const mStrips = await innerStrips(page);
    check('phone Messages: the tabs wrap, no sideways strip', mStrips.length === 0, mStrips.join(', '));
    const msPill = await css(page, '.tabs a[aria-current="page"]', ['borderTopColor', 'borderTopWidth', 'fontWeight']);
    check('gold: phone, the current Messages tab pill has a 2px gold ring and a bold label', isGold('chrome', msPill.borderTopColor) && msPill.borderTopWidth === '2px' && msPill.fontWeight === '600', JSON.stringify(msPill));
    const msMore = await css(page, '.tab.in-more', ['borderTopColor', 'borderTopWidth', 'content', 'display'], '::before');
    check('gold: phone Messages (reached through More): the More tab carries the gold marker', isGold('ink', msMore.borderTopColor) && msMore.borderTopWidth === '3px' && drawn(msMore), JSON.stringify(msMore));
    // dark preview (week 2): make sure it isn't broken
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.goto(`${BASE}/#/today`);
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.getByText('Ring next ·').first().waitFor();
    await settle(page);
    await shot(page, '31-today-dark-390');
    check('gold (dark): Today tile numbers use the lighter gold', (await css(page, '.tiles.today .n:not(.alert)', ['color'])).color === GOLD.num[1]);
    const dkNum = await goldText(page, '.tiles.today .n:not(.alert)'); check('gold text readable in dark (4.5:1 or more): Today tile number', dkNum.r >= 4.5, `${dkNum.r}:1`);
    const dkTab = await css(page, '.tab[aria-current="page"]', ['borderTopColor', 'content', 'display'], '::before');
    check('gold (dark): the current bottom tab marker uses the lighter gold', dkTab.borderTopColor === GOLD.ink[1] && drawn(dkTab), JSON.stringify(dkTab));
    // golds() only sees the viewport: back to the top, where the Ring next card's Start ringing is.
    await page.evaluate(() => scrollTo(0, 0));
    await settle(page);
    const gd = await golds(page);
    check('one gold (dark): Today 390 is Start ringing', gd.length === 1 && /Start ringing/.test(gd[0]), gd.join(' | '));
    void fs;
    await ctx.close();
  }

  // ------------------------------------------------------------ D. invite link (390) and the service worker caches the shell only
  {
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
  }

  // ------------------------------------------------------------ E. no-password device links (CONTRACT §2.2, owner 16 Nov)
  {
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
    await page.locator('.ds-calls .ds-tabs').waitFor();
    check('device link: then Calls', /#\/calls/.test(page.url()));
    await page.goto(BASE + '/#/settings/account');
    await page.getByRole('heading', { name: 'How you sign in' }).waitFor();
    check('My account (link user): How you sign in, no Change password, no 2FA', (await page.getByRole('heading', { name: 'Change password' }).count()) === 0
      && (await page.getByRole('heading', { name: '6-digit code (2FA)' }).count()) === 0 && await page.getByText(/One-tap link/).first().isVisible());
    await shot(page, '34-account-link-390');
    let asked = '';
    page.once('dialog', (d) => { asked = d.message(); void d.dismiss(); });
    await page.getByRole('button', { name: 'More' }).click();
    await page.getByRole('dialog', { name: 'More' }).getByText('Sign out').click();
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
  }
  {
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
    // The new-device flag opens Bea's Devices sheet.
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
