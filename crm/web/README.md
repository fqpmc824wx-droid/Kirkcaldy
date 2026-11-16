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
- Nothing is inlined as a `data:` URI. Fonts are self-hosted woff2: Inter variable (latin) and Playfair Display 400 regular and italic (latin; headings only, the italic only for the name in Today's greeting).
- JS + CSS must stay **under 80 KB gzipped**. The current build is **79.9 KB** (JS 68.2, CSS 11.7: 69,876 + 11,936 = 81,812 B of 81,920; 15 Nov, after the "Paper & Jewel" restyle W26–W28, the gold accents W29, their fix pass W30 and the owner 2FA switch W31; 108 B of headroom). Fonts are 89.8 KB, cached once and not counted. The icon sprite is a hashed static SVG (`src/ui/sprite.svg`, about 11 KB raw, also not counted): `main.tsx` fetches and injects it.
- A gold **fill** token (`--gold`, `-hi`, `-lo`, `-hover`, `-press`, `--shadow-jewel`) may only appear in `.btn-primary`, `.ring-next-card` and `.handset-call`; the gold **accent** tokens (`--gold-ink`, `--gold-num`, `--gold-line`, `--gold-on-chrome`) anywhere except a `background`/`background-color`/`background-image` (and never copied into another custom property); no other `--gold-*` token (§11.1 "one gold fill, fine gold accents", `GOLD.md` §8).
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
| `node tests/smoke.mjs` | Playwright against a **contract-shaped mock API** (`tests/mock-api.mjs`), served through the real PHP dev router, so the real page CSP applies. Desktop 1280 and phone 390. 163 checks (15 Nov, incl. the owner 2FA switch in Settings › My account, Send a text, Numbers v1, the review fixes, Settings › Meta connection, the restyle's layout guards, the keyboard focus ring on the gold button and the Ring next card, and the gold accents: one gold fill per screen incl. `::before`/`::after`, each accent present, drawn and gold, gold text readable to WCAG AA in light and dark). Screenshots go to `screenshots/` |
| `node tests/real-api.mjs` | Playwright against the **real PHP API** and a fresh local MariaDB (`kd_test_frontend`, dropped afterwards). 43 checks, at any time of day. Screenshots are `screenshots/real-*.png` |
| `node ../tests/acceptance.spec.js` | The **Monday acceptance check end to end** (CONTRACT §16): the staged Hostinger layout behind a router that mirrors `.htaccess`, the real installer, a synthetic Claude import, both roles at 1280 and 390. Screenshots go to `crm/screenshots/` |
| `node tests/apache-static.mjs` | `release/public_html` under **Apache with the real `.htaccess`** over TLS. 21 checks. Needs root and apache2. LiteSpeed reads the same file |

In all three runners:
- Every request that isn't to 127.0.0.1 is aborted and reported. `wa.me`, `tel:` and `mailto:` never reach anything.
- Any console error fails the run, so a CSP violation would fail it.

**What the smoke run asserts** (beyond rendering):
- **Gold:** at most one gold fill per screen (pseudo-elements and dark shades included); the top Needs you action is the only gold fill on Overview; Start ringing is the only one on Today 390 in dark (scrolled to the top first: `golds()` only sees the viewport); no gold fill on a stopped person; no gold fill in the phone tab bar. Each gold accent is present and gold, and a pseudo-element marker must also be drawn (`content` set, not `display: none`): the 2px rail marker, the 2px rail edge, the practice name and "Team" line, the heading rule and diamond, Today's and Overview's tile numbers, the Ring next count (desktop and phone) and Overview's Queue number, the Ring next card and person card borders, the desktop tab underline (and in forced colours only the current tab keeps a border), the 2px gold ring on the current phone tab pill (Settings, Messages), the 3px bottom-tab marker (light and dark), the More tab's marker on pages reached through More (Board, Messages) and the More sheet's bar on the current page. A tile with no data shows a grey dash, not a gold one. Gold text is measured in the page: small gold text 4.5:1 or more; the big numerals must compute to 24px or more and 3:1 or more (WCAG large text). The error ■ is a 4px border (forced colours keep it). The owner's rail still fits at 1280×800 with the practice name and "Team" showing.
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
| W26 | **"Paper & Jewel" restyle, pass 1: foundations** (15 Nov, `web/PREMIUM.md`): new token values (cream paper, vellum cards, charcoal chrome; `--line-strong` #8E836F and `--gold-hi` #917130 were darkened from the mockup for 3:1 / 4.5:1), radius 6/10/14, one inset scale (`--pad`, `--ctl`, `--row`, `--gutter`, `--topbar`). Playfair 400 for page, section and sheet titles only; Inter everywhere else (numbers, tables, buttons, the call screen). The jewel is `background-color: var(--gold)` under a gradient, so the computed colour is still gold for the one-gold test; diamonds and hairlines are cream or ink, never gold. To pay for it, the icon sprite moved out of the JS into `src/ui/sprite.svg` (−3.3 KB JS; `scripts/gen-icons.mjs` writes it, `main.tsx` fetches it, `sw.js` precaches it) and six unused icons were dropped. Loading is a static `Skeleton` (no shimmer, shown after 300 ms, words kept for screen readers) at every former "Loading…"; four one-line empties are `.empty-line`. Layout fixes: People columns have fixed widths for Age/Mobile/Stage/Dentally/Who and pills wrap inside their cell; Settings › Team and Audit become labelled rows below 900 px (`.dt.stackable` + `data-label`); People lists are a native "List" picker on the phone and wrap from 900 px; tabs wrap on the phone; Board lanes go down to 168 px; Overview tiles and Numbers cards stretch to equal height; Today's side column holds My day, Lists and Claude's line; Person is two columns from 900 to 1279 px. Word-only pills got glyphs; alert counts and `.err` carry a ■. Smoke gained 5 checks (no sideways strips on phone People, Messages and Settings; no cell spill on People; equal Overview tiles) |
| W27 | **"Paper & Jewel" restyle, pass 2: screens** (15 Nov, `web/PREMIUM.md` §6): every route was checked at 1280 and 390 px (and the main ones at 1024) against the mockups. Call screen: 20 px between the eyebrow sections, "Before" as hairline rows, script section numbers in an outline circle (Inter). Person: the header is a "calling card" with a hairline under it and the stage select as a pill; Contact rows keep Copy on the right instead of wrapping under the number; History has a serif heading (hidden inside the phone fold, whose summary already says History); the Sign-up list keeps at least half the width for the value, right-aligned; tag chips stay 24 px with a 44 px remove target. Today: the figures strip sizes its columns to their words on the desktop so no label wraps; Lists rows match My day; the closed Ring next panel shows a clock. Board: a long name takes its own line instead of breaking mid-word. People: Stage column 172 px and 8 px cell padding so stage pills and "DOB · Address" stay on one line at 1024; filter selects are sized to their words. Side sheets (Got details, Add someone, Hidden right now) are full screen on the phone. Banner actions sit on the right when they wrap; plain sentence statuses wrap (the Got details "still to name" line no longer runs off a phone); side-by-side fields line up (Calling hours, Meta). Skeleton rows are drawn as rows in a vellum card. The smoke test waits 300 ms before the re-auth screenshot so the picture isn't caught mid-animation (no assertion changed) |
| W28 | **"Paper & Jewel" review fix pass** (15 Nov): **focus** is an ink outline 2px off the edge over a 2px paper gap (the jewel, lift and card shadows had replaced the old box-shadow ring), drawn inside rows in a clipped `.rows` box; "Skip to content" shows when focused. **`--ink-3`** darkened to #736C60 / #9D978B (placeholders, DOB "/"). Pressed two-way filters are bold with an outline; hover fills only on hover devices. **Layout:** Today's side column no longer spans empty rows; Person at 900–1279 puts History under Contact and the side panels on the right, and stacks the Sign-up label/value pairs in narrow columns; contact rows wrap whole items (Copy is an icon button there and next to the number on Ring next, which keeps the desktop call bar to one button row: 293 → 227 px at 1280×720); the owner's rail fits at 1280×720 (tighter rhythm, product line hidden below 880 px tall); bottom sheets are 720 px wide on desktop; the calling pill shows once (top bar) on desktop; fields in a row share and fill it; the Call back quick picks are one column on the phone; the person header drops "household of n" to its own line on the phone and hides leading "·"; the stage select is 16 px on the phone (no iOS zoom); counts in serif headings are Inter. **Skeletons** reuse the page's layout classes (Today with its side column, Person in its columns, Overview/Numbers tiles, the call screen's What to say column). Search placeholders are short below 1440 px ("Name, number, postcode"). People table shows one need plus "+n more" so rows stay 48 px. Settings › My account shows a skeleton while devices load |
| W29 | **Gold accents** (15 Nov, owner: "I want gold in there"; `web/GOLD.md`): our "gold only as the fill of the main action" rule is overruled. The fill rule stays (one solid gold main action per screen; `golds()` now also scans `::before`/`::after`, the dark hover/press/lo shades and the accent colours). New accent tokens `--gold-ink` #806228/#D3B06A (numerals, state markers), `--gold-line` #B8964F/#9C7D3E (hairlines, card borders), `--gold-on-chrome` #C3A363 (the logo's gold, on charcoal). Gold now: "◆ TEAM" under the (already gold) logo, shown from 760 px tall; a 1 px line with a 6 px diamond under every page heading (replaces Today's grey greeting rule); a 1 px gold rail edge and a 2 px gold current-page marker (also in the folded rail); tile numbers and the Ring next count; a 1 px gold border on the Ring next card and on the person card (the person header became a vellum card; "‹ People" sits above it); a 2 px gold marker on the current bottom tab and desktop tab, a gold diamond on the current phone tab pill. Diamonds are drawn with borders, never a fill. Contrast (computed): gold text 5.09–5.45:1 light (4.66 on the tile hover), 6.77–8.56:1 dark; "TEAM" 5.09 / 7.82; state markers 4.06:1 or more; hairlines decorative (2.50 light). Lint: fill tokens only in the main-action selectors, accent tokens never as a background or aliased into another custom property, no other `--gold-*`. Smoke +23 checks (148). Budget +167 B (79.6 KB) |
| W30 | **Gold accents review fix pass** (15 Nov; owner, accessibility and regression reviews). **Numerals:** `--gold-num` #9B7629 (dark #D3B06A) for the big numerals only (tiles 24–34 px, the 52 px Ring next count: large text, 3.75 paper / 4.01 vellum / 3.43 hover well, so AA): #806228 read olive-bronze next to the light-gold lines. `--gold-ink` stays for small gold text (the phone "4 to ring", Overview's new gold Queue number, 5.45) and the state markers (#9B7629 is only 2.99 against `--line`). A tile with no data shows its `–` in `--ink-3`. **Practice name:** the logo's "DENTAL & IMPLANT CLINIC" line is ~5 px tall at 1x, so "Dental & Implant Clinic" is live gold text under the logo (Playfair 15 px, `aria-hidden`; 5.09 / 7.82); it and "◆ TEAM" hide below 780 px tall (the owner's rail fits from 780). The folded rail (900–1279 px, call mode) shows the gold monogram only. **Rail edge** 2 px (1 px of #C3A363 read as a pale seam on cream). **Phone tabs:** on a page reached through More (Messages, Board, Numbers…), More carries the gold marker and weight 600; the More sheet marks that page (`aria-current`, a 2 px `--gold-ink` bar on the well highlight); the bottom-tab marker is 3 × 28 px. **Phone tab pill:** a 2 px gold ring and weight 600 instead of the diamond (the dark pill was 1.07:1 against the paper; ◆ is Claude's glyph); in forced colours the 2 px border and the weight still mark it. **Desktop tabs:** the others have no border (padding keeps the line-up), since a transparent border turns LinkText in forced colours. **■** alert/error square drawn with a 4 px border (forced colours erased the background one). **Dark `--gold-line`** = the light value #B8964F (6.31 / 5.61; #9C7D3E looked khaki). The heading diamond stays solid (part of the line; Claude's ◆ is slate, with the word). Smoke 148 → 161: the accent checks also require the pseudo-element to be drawn; numerals use the WCAG large-text rule (24 px+ computed and 3:1+), small gold text 4.5:1; the dark one-gold check scrolls to the top and must find Start ringing; new checks for the practice name, rail edge width, Queue number, grey no-data dash, More marker and More sheet bar, pill ring, forced-colours tabs and the bordered ■. Budget +178 B (79.7 KB, 268 B left). The PHP suite's virtual clock now starts at a fixed instant (`test_20_auth.php`: Sun 15 Nov 12:00 UTC, the installer's wall-clock TOTP step forgotten first), so its dated Monday tests no longer fail when run after 15:23 UTC on 15 Nov |
| W31 | **Owner 2FA switch** (15 Nov; owner: "Forget all this two factor right, that can be done later. I just want it live for the caller."). Settings › My account › 6-digit code (2FA) shows owners one line and one button: "For now an owner without the code signs in with just the password." / **Ask every owner for the code**, or "Every owner needs the code to sign in." / **Stop asking owners for it**. It is `PATCH /api/settings {owner_2fa_required}`: the re-auth dialog comes up when the 5-minute window has passed, and the toast repeats the new line. It hides itself if the server doesn't send the setting. Turning it on while you have no code: the next call answers `403 totp_setup_required`, `GET /api/me` says `totp_setup`, and the existing set-up screen appears (CONTRACT §2.1), so nobody is stranded. Reception never sees it. Smoke +2 (on behind a re-auth, off again inside the window), real API +1 (turned off against PHP, read back). Budget +160 B (79.9 KB, 108 B left) |

## Not done (honest list)

- **Handset mode `/h`** (Monday stretch goal). `/h` lands on the home screen for now.
- **Week-1 screens, still to build:** WhatsApps to confirm, Bounced emails, the full Follow-ups list (Overdue/Now/Today/Tomorrow, Mine/Everyone/By person, Remind me), My week, and the 16:45 handover polish beyond showing the server's `shift_end` banner.
- **Week 2+ (not started, by scope):** the template editor and blocked names, rule switches, Numbers beyond v1 (ads, funnel, best time), bulk actions, Save as list, Export, Merge, the Call-backs day/week grid, paste-to-parse, the Overview charts and the "Where everyone is" strip.
- **The T5 WhatsApp round** (Family to get, WhatsApp as the gold button) is coded but not exercised: neither the mock nor the real data produced a T5 card.
- **Not tested** on real iOS or Android devices, in a real dialler or WhatsApp app, on Hostinger/LiteSpeed, or with MySQL 8. Not covered by an automated accessibility audit (axe/Lighthouse); the checks above cover focus traps, `aria-live`, 48px targets, keyboard paths and reduced motion (CSS).
- The phone "What to say" opens as a bottom sheet (up to 92% height), not a draggable 50%/90% half-sheet.
