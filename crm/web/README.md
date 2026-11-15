# Lead Desk front end (`crm/web/`)

The staff app for `team.kirkcaldydental.co.uk`, installable as **KD Team**.
- **Spec:** `../DESIGN.md` §3, §4, §5, §11 and §12.
- **API:** `../CONTRACT.md`, including §15.2, the domain engineer's shape changes.
- **Stack:** Preact 10, Vite 6 and TypeScript. It is pre-built to static files, so Node never runs on the server.

## Build, stage and deploy

```bash
npm ci                    # once
npm run build             # typecheck → vite build → scripts/budget.mjs (fails the build if a check fails)
npm run stage             # release/ = the Hostinger layout: public_html/ (api/public_html + dist) + app/ config/ storage/
```

For the owner's upload, use `python3 ../tools/package.py` instead. It runs the build and this staging, checks the result, and writes `../dist/kd-team-upload.zip` (see `../DEPLOY.md`).

**Upload:**
- Put `release/public_html/*` into `domains/team.kirkcaldydental.co.uk/public_html/`. Include the dotfiles `.htaccess` and `.user.ini`.
- Put `release/app`, `release/config` and `release/storage` next to `public_html`, never inside it.
- Then open `/install/` once. It writes `config/secret.php` and locks itself.

`npm run stage` never copies a `secret.php`, a log, the PHP tests or `dev/`.

**What `dist/` contains:**
- `index.html`
- `sw.js`
- `manifest.webmanifest`
- `favicon.svg`
- `icons/`
- `assets/`: hashed JS and CSS, plus `fonts/` and `brand/`

**Build rules** (CONTRACT §14, enforced by `vite.config.ts` and `scripts/budget.mjs`):
- No inline `<script>`, no `style=""` attributes and no `eval`. The CSP is `script-src 'self'; style-src 'self'`.
- No `.json` and no `.map` in `dist/`, because `public_html` denies both.
- Nothing is inlined as a `data:` URI. Fonts are self-hosted woff2: Inter variable (latin) and Playfair Display 800 (latin).
- JS + CSS must stay **under 80 KB gzipped**. The current build is **79.3 KB** (JS 70.3, CSS 8.9; 15 Nov, with Settings › Meta connection and its review fixes). Fonts are 69.9 KB, cached once. Headroom is now under 1 KB: the next screen needs a trim elsewhere first.
- `var(--gold…)` may only appear in `.btn-primary`, `.ring-next-card` and `.handset-call` (§11.1 "one gold").
- A wording lint over the source fails the build if it finds the owner's banned phrases (14 Nov rule) outside a line that quotes the rule itself.
- `sw.js` is generated with the hashed app-shell list. It caches the shell only. `/api/`, `/install/` and `/d/` are never cached, so patient data never reaches the SW cache.

## Local development

```bash
# PHP API + built front end, same origin (api/README.md "Local development"):
KD_CONFIG_DIR=~/.kd-dev/config KD_STORAGE_DIR=~/.kd-dev/storage KD_INSTALL_ENV=dev php -S 127.0.0.1:8080 ../api/dev/router.php
# or the Vite dev server, proxying /api with the Origin rewrite:
npm run dev               # http://localhost:5173
```

## Tests (all local; nothing contacts a real service; synthetic data only)

| Command | What it runs |
|---|---|
| `node tests/smoke.mjs` | Playwright against a **contract-shaped mock API** (`tests/mock-api.mjs`), served through the real PHP dev router, so the real page CSP applies. Desktop 1280 and phone 390. 118 checks (15 Nov, incl. Send a text, Numbers v1, the review fixes and Settings › Meta connection). Screenshots go to `screenshots/` |
| `node tests/real-api.mjs` | Playwright against the **real PHP API** and a fresh local MariaDB (`kd_test_frontend`, dropped afterwards). 42 checks, at any time of day. Screenshots are `screenshots/real-*.png` |
| `node ../tests/acceptance.spec.js` | The **Monday acceptance check end to end** (CONTRACT §16): the staged Hostinger layout behind a router that mirrors `.htaccess`, the real installer, a synthetic Claude import, both roles at 1280 and 390. Screenshots go to `crm/screenshots/` |
| `node tests/apache-static.mjs` | `release/public_html` under **Apache with the real `.htaccess`** over TLS. 21 checks. Needs root and apache2. LiteSpeed reads the same file |

In all three runners:
- Every request that isn't to 127.0.0.1 is aborted and reported. `wa.me`, `tel:` and `mailto:` never reach anything.
- Any console error fails the run, so a CSP violation would fail it.

**What the smoke run asserts** (beyond rendering):
- **Gold:** at most one gold element per screen; the top Needs you action is the only gold on Overview; no gold at all on a stopped person; no gold in the phone tab bar.
- **Calling:**
  - `N` claims, and the rail folds to 64px in call mode
  - `1` without Call asks "Rang from another phone?"
  - Call posts `/api/dials` with the lock token
  - the no-answer toast is server copy in an `aria-live` region, followed by the WhatsApp offer
  - auto-advance, and `U` undo
- **Got details:**
  - `31021990` is refused inline, and `120884` reads "Sunday 12 August 1984 · age 42"
  - first-line checks, and the read-back sentence
  - save sends the CSRF header
- **Person page:** masked DOB; Show writes one reveal per page view.
- **Stop:** Call, WhatsApp and Email are removed. Reception has no Undo Stop. The owner's Undo Stop answers `reauth_required` → re-auth → retried.
- **Search:** any 4+ digits in any format.
- **Lists:** People rows never show a DOB. Stopped rows are greyed, carry a STOP pill and hide the number.
- **Board:**
  - 7 lanes fit 1280px
  - the done lanes are folded
  - the guards work through the keyboard "Move to…" menu
- **Rules shown on screen:**
  - closed window: "Calls open at 08:00", and the claim is refused
  - landline: "Landline: no WhatsApp"
- **Session and requests:**
  - idle curtain → unlock → the waiting request is retried
  - polls send `X-KD-Background: 1`
  - no CSRF failures
- **Phone:** 48px targets on Today, and no sideways scroll.
- **PWA:** the manifest (KD Team, maskable icons) and the SW cache holds only the shell. localStorage holds no patient data.

## Decisions where the spec is silent (simplest sound choice)

| # | Decision |
|---|---|
| W1 | **Light theme ships.** The dark tokens from §11.2 are written out in full under the media query and under `[data-theme="dark"]`. `index.html` carries `data-theme="light"`. More › Light / Dark / Auto switches it, and the choice is saved in `localStorage` as `kd.theme`, a per-viewer convenience with no patient data. Dark is labelled a preview until week 2 |
| W2 | Version conflict copy: "Someone else just updated this. Nothing was overwritten. [Reload]". A `409` doesn't say who, so the UI can't write "Hamza just…" |
| W3 | **Call** and **What happened** on the person page open Ring next for that person (`POST /api/queue/claim {lead_id}`), because dials and outcomes need the lock token. A held lock shows "Amy is on this call…" |
| W4 | On the phone, the outcome sheet rises straight after Call, and "Rang 09:31 · away 3 min" fills in when she comes back. Some Android diallers don't hide the page, so waiting for `visibilitychange` alone could leave her with no sheet |
| W5 | Offer sheet: `W` sends the "missed you" WhatsApp. `Esc` or Skip moves on |
| W6 | The Practice Patient run ends on a "Practice done" card (with Reset for the owner) instead of auto-advancing onto a real person. Its Call works outside calling hours (M16), on Ring next and (fixed 15 Nov, with the server's `allowed`) on its person page too. `tests/real-api.mjs` no longer depends on the time of day |
| W7 | Got details on a call submits the outcome `got_details` with `extra.details`. From the person page it uses `POST /api/leads/{id}/details`, with read-back optional and "Where did these details come from?" (WhatsApp, email, or paper/in person). Only rows with something new are sent, and server `persons.N.*` errors are mapped back to their rows |
| W8 | DOB years: a two-digit year expands at once to the most recent past year ("84" → 1984), except "19" and "20", which wait for blur in case more digits follow. Typing or pasting 5+ digits in any box spreads them over the three boxes |
| W9 | First line: a house number, or a house name of two or more words (§4.5, literally). A line that is only a postcode is refused |
| W10 | The **generic** What to say (Messages tab, and the rail item) is built from `GET /api/templates` (script, voicemail and answer channels), because `GET /api/script` needs a `lead_id`. `{first}` and `{me}` stay visible there. On a call, the merged script comes with the card |
| W11 | Monday v0 for week-1 screens: **Follow-ups** shows call-backs today (late first) and Finish these. **Messages** shows Replies to check (the flags, only the first card gold), Templates (read-only) and What to say. **Numbers** shows My day (v1 from 15 Nov: W22). **Team** shows `/api/team` as cards. **Claude & rules** is read-only, plus Pause for the owner. WhatsApps to confirm and Bounced say "Coming later this week" |
| W12 | Behind an open sheet the page is `inert`, and its gold turns neutral, so one gold thing shows at a time. Focus is trapped in the sheet and returns afterwards. `Esc` closes |
| W13 | Search: on desktop, a top-bar dropdown (`/` or Ctrl/Cmd-K, arrow keys, Enter). On the phone, a full-screen sheet. Enter with several matches opens People filtered by the query. "They rang us" uses the same box with the caller-ID hint, and a match opens the person with the "They rang us · 10:42 [Log the call]" banner |
| W14 | Older history: `GET /api/leads/{id}?before={history_next}` (now written into CONTRACT §9.4) |
| W15 | Re-auth asks for "Password or 6-digit code". Six digits are sent as `{code}`, anything else as `{password}`. The waiting request is retried once |
| W16 | Board lanes flex from 190 to 260px, so all 7 fit at 1280px next to the full 232px rail. Every card has a "Move to…" button (the keyboard and phone path), and drag-and-drop is desktop only |
| W17 | Toasts: the newest undoable toast replaces an older one, so `U` always undoes the latest action. At most 3 toasts show. They sit above a side sheet's footer |
| W18 | The (!) count in the top bar and phone header links to Overview (owner) or Today (reception) |
| W19 | Writes on a network failure retry for up to 30 s ("Saving… poor signal, we'll keep trying."), then fail with "Not saved. Try again.". Nothing is queued offline (§5.13) |
| W20 | The house-rules card shows for anyone whose `rules_ack_at` is null, the owner included, as CONTRACT §6 says |
| W21 | **Send a text** (15 Nov, `screens/texts.tsx`, CONTRACT §9.22): a card under Next step on desktop, a fold on the phone; no panel under a full Stop or without `texts.send`. The template picker fills the box; the counter mirrors the server's check (curly quotes made plain, GSM-7 length, emoji, the never-say list, private) and the server's `400` message replaces it if the server disagrees. **Send text is secondary, never gold** (Call stays the one gold button). The timeline shows the server's labels; Cancel only while waiting. The owner's 4th text uses the normal re-auth prompt (`403 reauth_required` → retry) |
| W22 | **Numbers v1** (15 Nov): one screen for both roles (the rail says Numbers for both). Bars are CSS; their widths are set through `el.style` from a ref, so the page CSP needs no inline styles. My day stays under it |
| W23 | Settings › Claude & API shows when Claude's import permission ends and lets the owner move it (a `datetime-local` box, saved as UTC; re-auth; at most 14 days ahead) |
| W24 | **Review fixes (15 Nov).** Send a text: the composer fills itself when the templates arrive later (the page opened with a text waiting, then it was cancelled, sent or failed), never over words already chosen; accented letters are made plain exactly as the server does (`plain()`: NFD for U+00C0–U+017F and Ș/Ț plus ł, ø, ß, æ…), so Łukasz or Zoë can be texted; the counter names the character it can't send; "Write my own" untouched can't be sent; the never-say list is checked on the flattened words. The phone fold shows the panel without a card in a card. People and Today no longer scroll sideways at 390 (`minmax(0, 1fr)` columns), and `smoke.mjs` now checks `scrollWidth` against `clientWidth` on Today, People and the person page (the old `innerWidth` check passed falsely on a phone). Numbers puts "How every call has ended (all time)" inside the Calls card. People's footer adds "N stopped (see Stopped)". The Ring next WhatsApp sheet says "A text would cost money." instead of "Texts are never sent from here." |
| W25 | **Settings › Meta connection** (15 Nov, `screens/settings-meta.tsx`, CONTRACT §17.3, META_INTEGRATION §6.3 and §11): an owner tab after Claude & API. Lights are glyph + word (● Working, ▲ Needs a look, ■ Not working, ○ Not set up / Off / Coming later). Keys are password fields with Save: after saving the field is cleared and only "Saved · ends …a9F2" shows; there is no "show" button and the value is never in the page again. Every change goes through the client's normal re-auth prompt. Switches are Off/On segments; each change is one `PATCH /api/meta/settings` with the status `version`. A validation error shows the server's field message in the toast. No gold on the screen. **It is in the main bundle, not a lazy chunk:** the spec asked for a dynamic import, but `budget.mjs` counts every chunk, and a second chunk plus Vite's preload helper cost 1.3 KB more than the screen itself (80.6 KB lazy vs 79.2 KB static at the time; 79.3 KB after the review fixes). Its endpoints live in the screen file, as only it uses them |

## Not done (honest list)

- **Handset mode `/h`** (Monday stretch goal). `/h` lands on the home screen for now.
- **Week-1 screens, still to build:** WhatsApps to confirm, Bounced emails, the full Follow-ups list (Overdue/Now/Today/Tomorrow, Mine/Everyone/By person, Remind me), My week, and the 16:45 handover polish beyond showing the server's `shift_end` banner.
- **Week 2+ (not started, by scope):** the template editor and blocked names, rule switches, Numbers beyond v1 (ads, funnel, best time), bulk actions, Save as list, Export, Merge, the Call-backs day/week grid, paste-to-parse, the Overview charts and the "Where everyone is" strip.
- **The T5 WhatsApp round** (Family to get, WhatsApp as the gold button) is coded but not exercised: neither the mock nor the real data produced a T5 card.
- **Not tested** on real iOS or Android devices, in a real dialler or WhatsApp app, on Hostinger/LiteSpeed, or with MySQL 8. Not covered by an automated accessibility audit (axe/Lighthouse); the checks above cover focus traps, `aria-live`, 48px targets, keyboard paths and reduced motion (CSS).
- The phone "What to say" opens as a bottom sheet (up to 92% height), not a draggable 50%/90% half-sheet.
