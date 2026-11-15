# Premium restyle "Paper & Jewel": implementation spec (`crm/web`)

**Status:** approved by Hamza on 15 Nov 2026. This is Direction A from the design review, which scored 84 against 76. Built on 15 Nov 2026 in two passes (foundations, then screens): see `web/README.md` decisions W26 and W27 for what was done and where it departs from this plan. A review fix pass followed the same day (W28): focus as an outline, `--ink-3` darkened, layout-true skeletons, the person and Today grids, the short-window rail and a compact call bar. Gold accents added 15 Nov at the owner's request: [`GOLD.md`](GOLD.md) and §4.3 (README W29), with a review fix pass the same day (W30).

**Sources:**
- Approved mockups and tokens: `scratchpad/review/direction-a/`, which holds `tokens.css`, `crm.css`, `crm-today.html`, `crm-person.html`, `contrast.txt` and `shots/`.
- What the owner saw: `Dental/design-review/2-crm-today-NEW-premium.png` (laptop) and `3-crm-today-NEW-phone.png` (390 px). The current look is `1-crm-today-NOW.png`.
- Diagnostics behind §1 and §2: `scratchpad/crm-premium/diag.mjs` and `probe2.mjs` to `probe5.mjs`. Their output is in `diag/report.json` and `shots/`. They ran against the current `dist/` (JS 70.3 KB + CSS 8.9 KB) and the mock API, at 390, 1024, 1280 and 1440 px, for both roles.

> **In one sentence:** warm cream paper, charcoal "leather" chrome, Playfair Display 400 for headings and Inter for everything that does work, generous whitespace, hairlines, soft depth, and gold used like a jewel: the **only** gold fill is the one main action on each screen (since 15 Nov, fine gold lines, markers and numerals too: §4.3).

---

## 0. Ground rules (read first)

1. **Change the look and the layout only.**
   - Behaviour, API calls, data rules, routes, permissions, wording and the PHP API all stay as they are.
   - Today keeps its single `GET /api/today`. The mock's "Up next" ledger would need `GET /api/queue`, so it is **not** built. On Today, the "clean call list" is *Call-backs today*, drawn as a ledger.
2. **Gold rule (DESIGN §11.1) stays exactly as it is.**
   - **Amended 15 Nov (W29):** the fill rule below still holds (one gold fill, `golds()` on the computed `background-color`, now including `::before`/`::after`). Gold *accents* are now allowed, so the filigree is back in gold: see §4.3 and [`GOLD.md`](GOLD.md). The lint now allows the fill tokens (`--gold`, `-hi`, `-lo`, `-hover`, `-press`, `--shadow-jewel`) only in the three selectors below, and the accent tokens (`--gold-ink`, `--gold-num`, `--gold-line`, `--gold-on-chrome`) anywhere except a background.
   - `var(--gold…)` may appear only in rules whose every selector contains `.btn-primary`, `.ring-next-card` or `.handset-call`. This is the `scripts/budget.mjs` lint.
   - At most one element per screen may have a gold `background-color`. This is the smoke test `golds()`, which reads the **computed `background-color`**. So:
     - The jewel keeps `background-color: var(--gold)` with the gradient layered on top as `background-image`. A gradient-only fill would read as transparent, and the Overview test "the only gold is Ring now" would fail.
     - The mockups' filigree (gold-pale diamonds, gold flourish rules, a gold-tinted hairline on the rail) is **dropped**. §11.1 forbids gold for rail highlights and decoration, so the diamonds and hairlines are drawn in cream or ink instead.
3. **Playfair** is for page titles, the greeting or date, section headings, sheet titles and empty-state headlines. It is **never** used for numbers, tables, buttons, form labels or anywhere in the call screen (DESIGN §11.3, unchanged). The person's name on Ring next stays Inter.
4. **No shimmer** (DESIGN §11.4). Skeletons are static shapes. They fade in only if loading takes longer than 300 ms.
5. **Accessibility floors:**
   - Text contrast at least 4.5:1, and at least 3:1 for large text and for borders that identify a control.
   - Visible focus everywhere.
   - Every state shows a glyph and a word, never colour alone.
   - Touch targets at least 44 px on the phone. Buttons, inputs, selects, `a.btn`, `a.tab` and `.ring-next-card` stay **at least 48 px**, because the smoke test checks that on Today at 390.
   - No horizontal page scroll at 390, and no hidden sideways strips either (§1.2).
6. **Wording:** any new visible copy obeys the owner's rule. Describe the practice only as "a new NHS dental practice, opening soon". Never mention NHS and private, taking on, accepting or registering patients, limited places, first come first served, dates, other practices or a group.

   New strings in this spec:
   - visible: "First up", "Start ringing", "to ring", "List"
   - screen-reader only: "Loading …"

   All of them pass the rule.
7. **Selectors the tests depend on.** Keep these exactly. Restyle them, never rename them:
   - **Classes and elements:** `.ring-next-card`, `.tiles`, `.tiles.four .tile`, `.tiles-4 .tile`, `.num-cols .bars`, `.bars`, `.tabbar`, `.tab-disc`, `.rail` (64 px wide in call mode), `.board` (no sideways scroll at 1280), `.lane-folded`, `.acc summary`, `.acc details`, `table.dt`, `table.dt tbody tr`, `tr.stopped`, `.prow`, `.prow .meta.tnum`, `.call-center .person-name`, `.person-name`, `.call-scroll`, `.call-queue`, `.call-queue .qrow.locked`, `.whynow .text`, `.outcomes button`, `.answer-text`, `.tpl-body`, `.dob-words`, `.fam-first`, `.claude-badge`, `.sticky-actions`, `section.texts`, `section.texts > h2` (hidden inside the phone fold), `.linkbox`, `.linkbox .grow`, `.secret`, `img.qr`, `.stack-sm` (wrapping labelled rows in Settings › Meta), `.tabs`, `.toast`, `.toasts`, `.err`, `.layer`.
   - **Attributes and structure:** `[aria-live]`, `ul[aria-label="Lights"] li`, `#ny-h + .tnum` (the Needs you count must stay the element right after `h2#ny-h`), `[id$="-dob-dd|mm|yyyy"]`, `input[name="cbq"]`.
   - **Text anchors:**
     - `getByText('Ring next ·')` on Today, at both widths. The Ring next card must keep the visible-element text "Ring next · N to ring"; see §5.6.
     - The Overview heading must contain "Monday 16 November", which is the `date_label`.
     - "Call-backs today".

---

## 1. The four known flaws: findings and exact fixes

### 1.1 Cramped tables

**Findings:**
- **People `table.dt`, desktop:**
  - `.people-layout .dt { table-layout: fixed }` with no column widths gives **8 equal columns**: 114 px at 1024 and 125 px at 1280. "Age" (2 characters) gets as much room as "Still needs".
  - Rows vary from 45 to 79 px.
  - Every mobile number wraps ("07700 / 900123").
  - Nowrap pills and statuses **spill out of their cells and overlap the next column**:

    | Element (`tr.clickable > td > …`) | Example | Spill at 1024 | Spill at 1280 |
    |---|---|---|---|
    | `span.pill` (stage) | "Waiting for reply · 4d" | 58 px | 47 px |
    | `span.status.st-plain` (next step) | "Ring · overdue since Sat" | 75 px | 64 px |
    | `span.status.st-plain` (next step) | "Call-back Mon 09:30" | 38 px | 27 px |

- **Settings › Team & logins and Audit `table.dt` at 390:** squeezed into a sideways-scrolling `.table-wrap` (661 px and 478 px of content in 358 px). Cells run to 7 lines, and "Amy" and her email run together.
- **Overview "Team now" at 1024:** has one column under 64 px wide.

**Fixes:**
1. **Ledger table recipe** (§5.9):
   - The header is 11 px caps on paper, under a 1 px ink rule.
   - Body rows are 48 px with hairline dividers and 8 px × 12 px padding.
   - The sticky header uses `top: var(--topbar)`.
   - `.dt .pill` and `.dt .status` may wrap (`white-space: normal`, `height: auto`, `min-height: 24px`, `line-height: 16px`).
2. **People column widths.** These are pure CSS on `th:nth-child()`, so `table-layout: fixed` still holds:

   | Column | Width | Wrapping |
   |---|---|---|
   | Name | flexible | wraps to 2 lines |
   | Age | 48 px | nowrap |
   | Mobile | 128 px | nowrap, tabular |
   | Stage | 160 px | |
   | Still needs | flexible | |
   | Dentally | 80 px | |
   | Next | flexible | |
   | Who | 48 px | |

   The three flexible columns then get 152 px at 1024 and 184 px at 1280. Add `vertical-align: middle` and `overflow-wrap: anywhere` on Name only. **Target:** no spill (probe3 clean), rows of 48 to 64 px, and nothing scrolls sideways at 1024, 1280 or 1366 (acceptance).
3. **Tables become stacked list rows below 900 px**, with no sideways strip. Add a `stackable` class plus `data-label` on each `td` in **Settings › Team** (Name, Role, 2FA, Last seen, Status, Actions) and **Audit** (#, Time, Who, Action, Record, Change). See the CSS in §5.9.
   - People and Overview "Team now" already render `.prow` rows on the phone; keep them.
   - Changing `display` on table elements can drop table semantics in some browsers, Safari in particular. These are owner-only screens. If a VoiceOver check shows that the semantics are lost, add `role="table"`, `role="row"` and `role="cell"`.
4. Overview "Team now": use the ledger recipe, with numeric columns at a minimum of 48 px, right-aligned and tabular.

### 1.2 Sideways scroll on phones (390 px)

**Findings:**
- **The page itself is now clean.** `scrollWidth <= clientWidth` holds on all 27 routes at 390, for both roles. The W24 fix of 15 Nov added `minmax(0, 1fr)` columns.
- What the owner still sees as sideways scroll is the **in-page strips** that run off the right edge with no affordance:

| Selector | Screen | Content width / box width |
|---|---|---|
| `div.stack > nav.list-chips` | People (both roles) | 2609 / 358 at 390. It is also cut off at 1024 and 1280 ("Wrong numbe…") |
| `div.stack > nav.tabs` | Messages (5 tabs) | 751 / 358 |
| `div.stack > nav.tabs` | Settings, owner (7 tabs) | 860 / 358 |
| `nav.tabs` (inside the Wording tab) | Settings › Wording | 751 / 358 |
| `div.table-wrap` | Settings › Team | 661 / 358 |
| `div.table-wrap` | Audit | 478 / 358 |
| `div.board` | Board at 1024 (laptop) | 976 / 912 |

**Fixes:**
1. **People lists:**
   - **Phone (under 900):** a native `<select class="select">` labelled "List" (screen-reader-only label). It lists "Everyone" and then the same `visibleLists` as "Ring today (4)" and so on. `onChange` calls `go(key ? '/people?list=' + key : '/people')`. Navigation is the same as today, and the control is 48 px.
   - **900 to 1439:** the chips **wrap** (`flex-wrap: wrap; overflow: visible`). That is about 2 rows at 1000 px.
   - **1440 and wider:** the existing lists rail.
   - This is the one small markup change in `people.tsx`.
2. **Tabs (Messages, Settings, Wording):** below 900 px they wrap into segmented pills (§5.13). There is no `overflow-x`. On the desktop they stay as underline tabs.
3. **Tables:** stacked rows, as in §1.1 fix 3.
4. **Board at 1024:** `.lane { min-width: 168px }`. Four open lanes, three folded and six gaps come to 4 × 168 + 3 × 56 + 6 × 8 = 888 px, which fits 912 (1024) and 1000 (1280, the test).
5. Add a guard. In `diag.mjs`, or as a new smoke check, require no element with `overflow-x: auto|scroll` and `scrollWidth > clientWidth` on People, Messages, Settings and Audit at 390. This adds an assertion and weakens none.

### 1.3 Uneven boxes and cards

**Findings:**

| # | Where | Selector | Measured |
|---|---|---|---|
| a | Overview KPI tiles, every width | `.tiles.four > div[role=listitem] > .tile.kpi` | Heights 108, 110, 134 and 110 at 1280, and 130 against 108 at 390. The *wrapper* is the grid item and stretches, but `.tile` does not fill it |
| b | Numbers | `.num-cols > .card` (`align-items: start`) | The two cards in a row are 210 vs 266 and 154 vs 184 |
| c | Today, desktop | `.today-grid` | Main column 983 px tall beside a side column holding only My day, 192 px. That leaves a large empty right column |
| d | Person, 900 to 1279 | `.person-cols` | Three columns of 267, 373 and 240 px. The right column is 1478 to 1544 px tall. `.kv dd` spills 14 px out of `section.card` at 1024 |
| e | Board | `.lane-cards > .bcard` | Cards are 96 to 164 px. Names are ellipsised at 89 to 95 px ("Catriona Paton-Fotheringham") |
| f | Everywhere | box insets | Banner 10/14, Ring next 14/16 or 18/20, tile 12/14, row 10/14, card 16, hcard 12/14, bcard 8/10 with radius 10. All other radii are 12. **Seven different insets** |

**Fixes:**
- **a:** `.tiles > [role=listitem] { display: flex } .tiles > [role=listitem] > .tile { flex: 1 1 auto }`. This is CSS only, and it applies to every tile list.
- **b:** remove `align-items: start` from `.num-cols`, so the pairs stretch to equal height. The bars stay top-aligned inside.
- **c:** on the desktop the side column holds **My day, Lists and the Claude line**; the main column holds the greeting, Ring next, the figures, Finish these, Needs you and Call-backs. The phone order is unchanged. Make the side 300 px at 1280 and wider, and 260 px from 900 to 1279. See §6 Today.
- **d:**
  - At 1280 and wider: three columns, `minmax(240px, .9fr) minmax(0, 1.5fr) minmax(240px, .9fr)`.
  - From 900 to 1279: **two columns**, `minmax(0, 1fr) minmax(0, 1.3fr)`, with the history card (2nd child) set to `grid-row: span 2`. The 3rd child (the side stack) then flows under the left column.
  - `.kv { grid-template-columns: max-content minmax(0, 1fr) } .kv dd { min-width: 0; overflow-wrap: anywhere }`.
- **e:** use one card anatomy (§6 Board). The name is clamped to 2 lines instead of ellipsised, the meta lines are 12.5/18, and "Move to…" is pinned to the bottom-right. The lane fills its height. Variable card heights remain normal for a kanban, but the anatomy becomes consistent.
- **f:** one inset scale. Card padding `--pad` is 16 px on the phone and 20 px on the desktop. Rows use 12 px × 16 px. Compact boxes such as tiles, banners, hcards and bcards use 14 px × 16 px. Radii are `--r-sm` 6, `--r-md` 10 and `--r-lg` 14 only (§4).

### 1.4 Plain "Loading…" screens, and bare empty states

**Findings:** `usePoll` screens render a bare `<p class="meta">Loading…</p>` on an empty page. The diagnostics confirmed it on every route, with a delayed API: the 1280 shot shows "Loading Today…" alone under the top bar. There are 24 sites, plus two gaps:

| File:line | What it shows today |
|---|---|
| `app.tsx:67` | boot "Loading…" |
| `today.tsx:46` | "Loading Today…" |
| `overview.tsx:49` | "Loading Overview…" |
| `person.tsx:47` | "Loading…" |
| `people.tsx:88` | "Loading…" |
| `board.tsx:24` | "Loading the Board…" |
| `followups.tsx:16` | "Loading…" |
| `messages.tsx:30, 37, 74` | "Loading…" |
| `misc.tsx:42, 97, 130` | Numbers, Team, Claude |
| `settings.tsx:96, 187, 247, 309` | "Loading…" |
| `settings-meta.tsx:37` | "Loading…" |
| `ringnext.tsx:322` | "Finding the next person…" |
| `ringnext.tsx:602` | hidden sheet |
| `common.tsx:182` | "Loading times…" in the call-back picker |
| `common.tsx:462` | "Loading messages…" in the WhatsApp sheet |
| `shell.tsx:267` | "Looking…" in search |

The two gaps:
- **Audit** has no loading state at all: it shows a bare table header ("# TIME WHO ACTION RECORD CHANGE").
- **Numbers' My day** pops in late.

There are also plain one-line empties instead of an empty-state recipe:
- `today.tsx:162` "No call-backs booked for today."
- `followups.tsx:40` "No more call-backs booked for today."
- `misc.tsx:28` (empty bars)
- `person.tsx:485` "Nothing here yet."

**Fixes:**
1. Add a `<Skeleton kind label>` component in `ui/kit.tsx` (§5.17). It is static, appears after 300 ms, keeps `aria-busy="true"` and `role="status"`, and has a screen-reader-only label ("Loading Today…" and so on, so the words survive for assistive technology).

   Use it at the 24 sites:

   | Kind | Sites |
   |---|---|
   | `today` | Today |
   | `overview` | Overview |
   | `person` | Person |
   | `list` | People, Follow-ups, Messages, Settings, Team, Claude |
   | `table` | Audit, People on desktop |
   | `board` | Board |
   | `call` | Ring next; keep its visible "Finding the next person…" meta line above the shapes |
   | `card` | Numbers, Settings › Meta |

   Inline spots (call-back picker, WhatsApp sheet, search) use `kind="line"`, which is two short bars.
2. Audit shows `kind="table"` while `busy && !items.length`.
3. The boot screen (`app.tsx:67`) shows the `logo-icon` monogram at 6% inside `main.auth`, with screen-reader-only "Loading…".
4. Polish the empty-state recipe `.empty` (§5.18). Turn the four plain one-liners into `.empty-line`: a well strip with a ○ glyph and the same sentence. The wording is unchanged.

---

## 2. Other problems the diagnostics found (fix during the restyle)

| Problem | Selector / where | Fix |
|---|---|---|
| Touch targets under 44 px at 390 | `.section-head > a.small` "All lists" (46 × 20, Today); "Team" (36 × 20, Overview); `.filters > button` "All" (42 wide, Person history); `button.link` "Take it" (43 × 20, owner person page) | On the phone, `.section-head a`, `.link` and `.filters button` get `min-height: 44px; min-width: 44px; display: inline-flex; align-items: center` |
| Inline text links under 44 px | Rules "What to say", Settings › Claude "Claude & rules" | These are allowed as inline links. Give them `padding-block: 6px` |
| Names on board cards are 18 px links (390) | `.bcard .l1 > a` | Already a stretched link (`::after { inset: 0 }`), so the card is the target. Keep it, and make the card at least 64 px |
| Colour-only alert numbers | `.tile .n.alert`, `.listline .num.alert` (red count only) | CSS glyph: `.n.alert::before`, `.num.alert::before` draw an 8 px ■ in `currentColor` |
| Error text without a glyph | `.err` | `.err::before` draws a ■ 8 px square, `margin-top: 6px`, `flex: none` (CSS only; no text added) |
| Word-only state pills | `board.tsx:56` "X on call"; `overview.tsx:84, 97` "on a call"; `ringnext.tsx:304` "X is on this call" (all `st-chrome`); `messages.tsx:47` "approved"; `misc.tsx:135` "paused"; `misc.tsx:146` "locked / on / off"; `settings.tsx:314` "revoked"; `settings-meta.tsx:130` "not checked yet" | Add a `<Glyph>`: `live` ● for chrome pills (§11.5 lock state), `in` ✓ for approved, `late` ▲ for paused and not checked, `error` ■ for revoked. For rules: `<Icon name="lock" size={16}>` for locked, `got` ● for on, `missing` ○ for off |
| Stopped board cards faded to `opacity: .6` | `.bcard.stopped` | This pushes `--ink-2` meta below 4.5:1. Instead use a `--surface-2` fill, `--ink-2` text and a 4 px `--stop` inset bar, the same as `.prow.stopped` |
| A name truncated on a phone row | `a.prow.late .row-name.ellipsis` "Derek Moffat · 63" (115/128 px) | `.prow .between { flex-wrap: wrap }`. The name may wrap, and the next-step words drop below it |
| Sideways strip on the Board at 1024 | `.board` 976/912 | Covered by §1.2 fix 4 |

---

## 3. What changes and what does not

**Changes:**
- `src/styles/tokens.css`: values, new tokens and the font faces.
- `src/styles/app.css`: rewritten section by section with the **same selectors**.
- `src/assets/fonts/`: Playfair 800 swapped for Playfair 400 regular and italic.
- Small JSX changes:
  - `ui/kit.tsx`: `Skeleton`, the `Empty` watermark size, and the glyphs in pills.
  - `screens/today.tsx`: the Ring next card markup, the side column, the ledger class and the greeting.
  - `screens/people.tsx`: the phone list select.
  - `screens/audit.tsx` and `screens/settings.tsx`: `stackable` and `data-label`.
  - Loading sites: `Skeleton`.
  - The four `.empty-line` sites.
  - The glyph additions in §2.
  - `scripts/gen-icons.mjs` and `main.tsx`: the sprite moves out (§8).

**Unchanged:** every `api.*` call, `lib/*` logic, every route, permission check, keyboard path, focus trap, `aria-live` region, CSP rule, the service worker logic, the PHP code and any wording.

---

## 4. Tokens (final values)

These are Direction A mapped onto the **existing role names**. Keep the names, because the CSS, the gold lint and the tests use them. Write the dark block in full in **both** places, as now.

### 4.1 Light (`:root`)

| Role token | Old | **New** | Direction A name | Contrast note |
|---|---|---|---|---|
| `--bg` | #F6F2EA | **#F6F2EA** | paper | |
| `--surface` | #FFFDF8 | **#FCFAF5** | vellum (cards, panels) | ink 13.7, ink-2 6.6 |
| `--surface-2` | #EFE9DC | **#EFE8DA** | well (lanes, sunk, current row, skeleton) | ink-2 5.6 |
| `--surface-raised` | #FFFFFF | **#FFFDF9** | sheets, popovers, inputs | ink-2 6.75 |
| `--line` | #E2DACB | **#E3D9C7** | hair (decorative only) | |
| `--line-strong` | #9C927F | **#8E836F** | edge (inputs, outlines, any border that must be seen) | 3.06 on well, 3.34 on paper, 3.58 on vellum. Direction A's #968B77 was 2.75 on well, which fails |
| `--ink` | #262B30 | **#262B30** | | 12.8 on paper |
| `--ink-2` | #5E6266 | **#565B60** | | 6.1 on paper, 5.6 on well |
| `--ink-3` | #8C8476 | **#736C60** (fix pass; dark #9D978B) | placeholder, DOB "/", chevrons | 5.1 on raised, 5.0 on vellum, 4.65 on paper (was 3.6) |
| `--chrome` | #30363B | **#30363B** | leather | |
| `--on-chrome` | #F6F2EA | **#F3EEE4** | | 10.6 |
| `--on-chrome-2` | #B9B2A5 | **#B9B2A5** | | 5.8 |
| `--chrome-active` | rgba(246,242,234,.08) | **rgba(243,238,228,.075)** | | |
| **`--chrome-line`** (new) | | **rgba(243,238,228,.12)** | cream hairline on leather; Direction A's gold-tinted line is dropped (§0.2) | |
| `--gold`, `--on-gold`, `--gold-hover`, `--gold-press` | | **#8A6A2C, #FFFFFF, #765A24, #604920** | the jewel | white 5.0, 6.5 |
| **`--gold-hi`** (new) | | **#917130** | top of the polish | white 4.56. Direction A's #977535 gave 4.28, which fails |
| **`--gold-lo`** (new) | | **#7A5D26** | bottom of the polish | white 6.1 |
| **`--gold-ink`** (new, 15 Nov) | | **#806228** (dark #D3B06A) | small gold text and state markers (the phone "4 to ring", Overview's Queue number, current bottom-tab bar, desktop tab underline, More-sheet bar) | 5.09 paper, 5.45 vellum, 4.66 well, 4.06 against `--line`; dark 8.56 / 7.60 / 6.77 / 5.52 |
| **`--gold-num`** (new, 15 Nov fix pass) | | **#9B7629** (dark #D3B06A) | the big numerals only (tiles 24–34 px, the 52 px Ring next count): large text, so 3:1 is AA. #806228 read olive-bronze next to the light-gold lines; this reads as gold | 3.75 paper, 4.01 vellum, 3.43 well; dark 8.56 / 7.60 / 6.77. Too light for a marker (2.99 against `--line`) |
| **`--gold-line`** (new, 15 Nov) | | **#B8964F** (both themes since the fix pass; dark was #9C7D3E) | gold-light: hairlines, diamonds, card borders (decorative) | 2.50 paper, 2.68 vellum; dark 6.31 / 5.61. Never text |
| **`--gold-on-chrome`** (new, 15 Nov) | | **#C3A363** (both themes) | the logo gold, on charcoal ("Dental & Implant Clinic", "TEAM", rail edge, rail current marker) and the 2 px ring on the current phone tab pill | 5.09 chrome, 4.10 chrome-active; dark 7.82 / 6.57. The pill ring against paper: 2.15 light (decorative, the charcoal fill carries the state), 7.34 dark |
| status `--ok`, `--warn`, `--bad`, `--stop`, `--info` and `-soft` | | **unchanged** | | already AA, including on the new surfaces (ok 5.3, warn 5.0, info 5.8 on well) |
| `--scrim` | | **rgba(38,43,48,.40)** | | |
| `--shadow-pop` | | **0 1px 2px rgba(38,43,48,.06), 0 16px 40px -12px rgba(38,43,48,.22)** | | |
| `--shadow-sheet` | | **0 -8px 24px rgba(38,43,48,.12)** (unchanged) | | |
| **`--shadow-card`** (new) | | **0 1px 0 rgba(38,43,48,.03)** | every card | |
| **`--shadow-lift`** (new) | | **0 1px 2px rgba(38,43,48,.05), 0 22px 44px -28px rgba(74,56,22,.30)** | the Ring next card, auth card and toasts **only** | |
| **`--shadow-jewel`** (new) | | **inset 0 1px 0 rgba(255,255,255,.20), 0 1px 2px rgba(74,56,22,.28), 0 10px 22px -12px rgba(107,81,34,.55)** | used inside the allowed gold selectors only | |
| `--focus` | | **0 0 0 2px var(--bg), 0 0 0 4px var(--ink)** (unchanged) | | the cream inner ring is also visible on charcoal and ink |
| `--font` / `--font-display` | | unchanged names. `--font-display` is now used at **weight 400** | | |

Shape, space and motion tokens (new):

```css
--r-sm: 6px;  --r-md: 10px;  --r-lg: 14px;  --r-pill: 999px;
--gutter: 16px;          /* 24px from 900, 32px from 1440 */
--pad: 16px;             /* card inset; 20px from 900 */
--ctl: 48px;             /* control height; 40px from 900 (inputs stay 44px on desktop) */
--row: 64px;             /* list row; 52px from 900; table row 48px */
--topbar: 60px;          /* was a literal 56px: also used by .dt th, .call-queue, .call, .call-script, .lists-rail, scroll-padding */
--caps: .12em;           /* eyebrow tracking */
--t-press: 120ms; --t-ui: 150ms; --t-slide: 240ms;   /* DESIGN §11.4 timings, unchanged */
```

### 4.2 Dark (both blocks; still a preview)

Keep every existing dark value. Add or adjust:

```css
--surface-raised: #2A3035;
--gold-hi: #D3B06A;  --gold-lo: #B8934C;          /* #1A1508 label: 8.8 / 6.3 */
--gold-ink: #D3B06A; --gold-num: #D3B06A;          /* gold accents (15 Nov, §4.3); --gold-line and --gold-on-chrome are not redefined */
--chrome-line: rgba(237, 231, 219, .10);
--shadow-card: 0 1px 0 rgba(0, 0, 0, .25);
--shadow-lift: 0 1px 2px rgba(0, 0, 0, .40), 0 22px 44px -28px rgba(0, 0, 0, .70);
--shadow-jewel: inset 0 1px 0 rgba(255, 255, 255, .18), 0 1px 2px rgba(0, 0, 0, .40);
```

The gold test set already includes the dark gold, `rgb(201, 164, 92)`. Since 15 Nov it also holds the dark hover, press and lo shades and every accent value, and it scans `::before`/`::after`.

### 4.3 Gold accents (15 Nov, owner's request)

Hamza: "I want gold in there." Gold is now a line, a marker or a numeral as well as the one fill, never a background:
1. the logo, the practice name and "◆ TEAM" in the rail (`--gold-on-chrome`; the logo files were already gold). The logo's own "DENTAL & IMPLANT CLINIC" line is about 5 px tall at 1x, so "Dental & Implant Clinic" is also set as live gold text under it (Playfair 15 px, `aria-hidden`: the logo's alt already names the clinic). Both lines hide below 780 px tall, so they show on a 1280 × 800 laptop. The folded rail (900–1279 px and call mode) shows the gold KD monogram only;
2. a 1 px line with a 6 px diamond under every `h1.page-title`, `h1.display` and `h1.person-name` (`--gold-line`; drawn with borders and `border-image`; replaces Today's grey greeting rule). The diamond stays solid: it is part of the line, and Claude's ◆ is always slate and always next to the word "Claude";
3. a 2 px gold rail edge and a 2 px gold current-page marker, also in the folded rail (`--gold-on-chrome`);
4. the big numerals: tile numbers (Today, Overview, Numbers) and the Ring next count (`--gold-num`), plus the small "4 to ring" on the phone card and Overview's Queue number (`--gold-ink`). An alert count stays `--bad` with its ■ (drawn as a 4 px border, so forced colours keep it); a tile with no data shows a grey `–` (`--ink-3`);
5. a 1 px gold border on `.ring-next-card` and `.person-header` (`--gold-line`; the person header became a vellum card and "‹ People" sits above it; the closed `.ring-next-panel` stays neutral);
6. the current tab: a 3 px × 28 px gold bar on the phone bottom tab (`--gold-ink`; on a page reached through More, the More tab carries it with weight 600, and the More sheet marks that page with a 2 px gold bar and the well highlight), a 2 px gold underline on desktop tabs (the other tabs have no border at all, so forced colours show only the current one), and a 2 px gold ring plus weight 600 on the current phone tab pill (`--gold-on-chrome`; it replaced the diamond, which clashed with Claude's ◆ and left the dark pill almost invisible).

The jewel is unchanged and still the only gold fill. Recipe, contrast and tests: [`GOLD.md`](GOLD.md).

---

## 5. Type, spacing and component recipes

### 5.1 Fonts

| File | Size | Use |
|---|---|---|
| `inter-var-latin.woff2` | 48.3 KB, already shipped | everything that does work |
| **`playfair-400-latin.woff2`** | 21.9 KB, from `@fontsource/playfair-display/files/playfair-display-latin-400-normal.woff2` | headings |
| **`playfair-400i-latin.woff2`** | 21.9 KB, from `…-400-italic.woff2` | the italic name in the greeting only, so it loads lazily |
| `playfair-800-latin.woff2` | 23.3 KB | **delete** |

- Fonts go from 69.9 KB to 92.1 KB. `budget.mjs` reports fonts but does not limit them. Update the README line.
- **Fallback:** if the italic is vetoed, the name stays upright 400.
- Keep `font-display: swap` and the metric-adjusted `Playfair Fallback` and `Inter Fallback` faces.
- Inter keeps `font-feature-settings: 'cv11', 'ss01'`. Don't adopt the mockups' `opsz` axis: that font (73 KB) is not shipped.

### 5.2 Type scale (phone / desktop from 900)

| Role | Class | Phone | Desktop | Font and weight | Notes |
|---|---|---|---|---|---|
| Greeting (Today) | `.display` | 32/38 | 40/46 | Playfair 400, -.018em | Name in `<em>`, italic |
| Date (Overview), empty-state headline, auth h1 | `.display`, `.empty .display`, `.auth-card h1` | 28/34 (empty 22/28) | 40/46 (empty 24/30; auth 28/34) | Playfair 400 | |
| Page title | `.page-title` | 26/32 | 32/38 | Playfair 400, -.01em | All screen h1s |
| Section heading | `.section-title`, **`.sec-h`** (new) | 20/26 | 22/28 | Playfair 400 | `.section-title.tnum` → **Inter 600 17/24** (numbers rule: Overview queue line, paused stats) |
| Sheet title | `.sheet-head h2` | 20/26 | 22/28 | Playfair 400 | |
| Person name, person page | `.person-head .person-name` | 28/34 | 36/42 | Playfair 400 | Its `.muted` age and `.meta` household stay Inter (`font-family: var(--font)`) |
| Person name, **call screen** | `.call-center .person-name` | 24/30 | 28/34 | **Inter 700** | DESIGN §11.3 |
| Eyebrow (card label) | `.eyebrow` | 11.5/16 | 11.5/16 | Inter 600, caps, `var(--caps)`, ink-2 | |
| Body | body | 16/24 | 15/22 | Inter 400 | |
| Small | `.small` | 14/20 | 13.5/20 | Inter | |
| Meta | `.meta` | 13/18 | 12.5/18 | Inter, ink-2 | |
| Row name | `.row-name` | 16/22 | 15/20 | Inter 600 | |
| Button | `.btn` | 16/20 | 14/20 | Inter 600 | jewel +.01em |
| Count, figure (Today strip) | `.tiles.today .n` | 24/28 | 30/34 | **Inter 400**, -.02em, tabular | |
| KPI number (Overview, Numbers) | `.tile .n` | 30/36 | 34/40 | Inter 400, -.02em, tabular | |
| Ring next count | `.rn-n` | hidden | 52/52 | Inter 400, -.03em, tabular | |
| Call-screen phone number | `.call-phone` | 22/28 | 26/32 | Inter 600, tabular, .02em | |
| Approved answer | `.answer-text` | 20/28 | 20/28 | Inter 500 | |

### 5.3 Spacing, radius, depth and motion

- **Grid:** 4 · 8 · 12 · 16 · 20 · 24 · 32 · 40 · 48.
- **Block rhythm:**
  - `.stack-lg` is 24 px on the phone and 32 px on the desktop for the main page stacks.
  - `.stack` is 12 px; `.stack-sm` is 8 px.
- **Radius:**
  - `--r-sm` (6): buttons, inputs, keycaps (4), outcome tiles.
  - `--r-md` (10): cards, `.rows`, tiles, banners, hcards, bcards, lanes, toasts.
  - `--r-lg` (14): the Ring next card, the auth card, sheets (top corners on the phone; left corners for the side sheet) and popovers.
  - `--r-pill`: chips, pills, badges, segmented tabs.
- **Depth:** a hairline first, then `--shadow-card` on every card. `--shadow-lift` goes only on the Ring next card, the auth/curtain card and toasts; `--shadow-pop` on popovers and the centre dialog; `--shadow-sheet` on bottom sheets. **Amend DESIGN §11.4 to match.**
- **Motion:**
  - press 120 ms (`translateY(1px)`)
  - sheets and toasts 150 ms
  - the next person slides in over 240 ms
  - skeleton fade 200 ms after a 300 ms delay
  - the live dot in the calling pill "breathes" for 2.8 s
  - The existing reduced-motion rule turns all of it into instant swaps.

### 5.4 App shell: rail (desktop, 232 px; 64 px folded and in call mode)

- **Rail:** `--chrome` background, a 2 px `--gold-on-chrome` right border (15 Nov, §4.3; was `--chrome-line`), and padding 22 px 12 px 14 px.
- **Brand block:**
  - `.logo` is 172 px wide.
  - `.product` ("Team") is 10.5/14 px, weight 500, letter-spacing .22em, caps, `--on-chrome-2`, with a 4 px diamond before it. Since 15 Nov both are **gold** (`--gold-on-chrome`; the diamond is a 2 px border in `currentColor`, rotated), see §4.3.
  - Under the brand block: a `--chrome-line` divider with 18 px padding below.
- **Group label `.rail-group`:** 10.5/14 px, weight 600, .16em, `--on-chrome-2`, padding 16 px 12 px 6 px.
- **Items `.rail a, .rail button.rail-item`:**
  - 40 px tall, `--r-sm`, a 12 px gap, 14/20 px at weight 500, colour `--on-chrome-2`.
  - Hover: `--chrome-active` background with `--on-chrome` text.
  - **Current:** `--on-chrome` text on `rgba(243,238,228,.075)`, with `::before` a 2 px **gold** bar (`--gold-on-chrome`) inside the left edge, inset 10 px top and bottom (15 Nov, §4.3; it replaced the 5 px cream diamond).
  - `.count`: 12.5 px, tabular, `--on-chrome-2`; `--on-chrome` when current.
- **Foot:** a `--chrome-line` top border.
  - Heartbeat: 12.5 px, `--on-chrome-2`. The ◆ glyph is `#9EC3DB` on chrome; add `--info-on-chrome: #9EC3DB` as a token (6.6:1).
  - Me line: a 28 px initials disc, then name · role.
- **Folded (64 px):** unchanged rules. The icon-only links are centred, and the current item keeps its background and its gold bar (since 15 Nov).

### 5.5 Top bar (desktop) and phone chrome

- **`.topbar`:**
  - Height `var(--topbar)` (60 px), sticky.
  - Background `rgba(246,242,234,.88)` with `backdrop-filter: blur(10px)`, falling back to solid `--bg` through `@supports not (backdrop-filter: blur(1px))`.
  - A 1 px `--line` bottom border, padding 0 32 px 0 `var(--gutter)`, and a 10 px gap.
- **Search:**
  - `flex: 0 1 430px`.
  - `.search .input` is 40 px tall on `--surface`, with a `--line-strong` border (3:1 for an input; not the mockup's #D5CAB5) and `--r-sm`.
  - The `/` keycap sits on the right.
- **"They rang us" and "Add someone":** quiet buttons in the bar, by CSS (`.topbar .btn-secondary { border-color: transparent; background: transparent }`). There is no JSX change, and hover is `--surface-2`.
- **Calling pill** (`CallingPill` inside `.topbar`):

  | State | Look |
  |---|---|
  | Open | 30 px pill on `--ok-soft`, colour `--ok`, 12.5 px at weight 600; ● glyph |
  | Warn | `--warn-soft`, ▲ |
  | Closed | neutral 1 px outline, clock icon |

  The open pill's dot breathes (`box-shadow` keyframes).
- **Needs count:** 40 px, tabular count, ■/alert colour only together with the circle-alert icon. Keep the icon; do not add a bell (no new sprite bytes).
- **Account:** quiet button with the name and a chevron.
- **`.ph-header` (phone):**
  - 56 px plus the top safe area, `--chrome`, a 1 px `--chrome-line` bottom border.
  - The logo icon is 30 px.
  - `.ph-title` is Inter 600 17/22.
  - Icon buttons are 44 px in `--on-chrome`.
- **`.tabbar` (phone):**
  - 64 px plus the bottom safe area.
  - Background `rgba(252,250,245,.94)` with `blur(12px)` and a 1 px `--line` top border.
  - `.tab` is 11.5/14 px at weight 500 in `--ink-2`.
  - **Current:** `--ink` at weight 600, with `::before` a 3 px × 28 px **gold** bar (`--gold-ink`) on the bar's top edge (15 Nov, §4.3; it replaced the 5 px ink diamond). On a page reached through More (`.tab.in-more`), More gets the same.
  - **`.tab-disc`:** a 56 px charcoal disc raised by -18 px, with `box-shadow: 0 0 0 4px var(--bg), 0 10px 20px -10px rgba(38,43,48,.6)` and a count badge (vellum with a hairline). **No gold fill** (test).
- **Offline and quiet bars:** a 40 px chrome strip at 14 px with an icon (unchanged copy).

### 5.6 Page header and the Ring next card (Today)

**Page header (every screen):**
- `.page-title` on the left; actions on the right (`.between`); a 24 px gap below.
- Today uses `p.eyebrow` (`date_label`), then `h1.display` "{greeting}, <em>{name}.</em>", then `.greet-meta` with the calling pill. On the desktop, the "Updated 14:02" meta sits at the right.
- Under the greeting: since 15 Nov the gold heading rule of §4.3 (a 6 px diamond and a 1 px `--gold-line` line), on every page heading. The grey 320 px `.greet-rule` is gone.

**Ring next card. Markup** (`today.tsx`; replaces the current `<a class="ring-next-card …">`):

```tsx
<a class={`ring-next-card${desktop ? ' rn-desk' : ''}`} href={href('/next')}>
  <div class="rn-count">
    <p class="eyebrow">Ring next<span class="rn-sep"> · <span class="tnum">{n}</span> to ring</span></p>
    {desktop ? <><p class="rn-n tnum" aria-hidden="true">{n}</p><p class="meta" aria-hidden="true">to ring</p></> : null}
  </div>
  {first ? <div class="rn-first"><p class="eyebrow">First up</p><p class="rn-name">{first.name}</p><p class="rn-why">{first.why}</p></div> : null}
  <span class="rn-cta"><Icon name="phone" />Start ringing{desktop ? <span class="kbd">N</span> : null}</span>
</a>
```

- The card is **one link**. `.rn-cta` is a `span`, not a nested button.
- `getByText('Ring next ·')` still matches the visible `p.eyebrow`, because the `.rn-sep` text belongs to it. On the desktop `.rn-sep` is visually hidden (`.rn-desk .rn-sep { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0) }`). On the phone it shows: "RING NEXT · 4 TO RING".

**CSS:**
- **Card:** `.ring-next-card` is vellum, with a 1 px `--gold-line` border (15 Nov, §4.3; was `--line`), `--r-lg`, `--shadow-lift`, `color: var(--ink)`; the count is `--gold-num` (the phone eyebrow count `--gold-ink`); no gold fill of its own.
- **Desktop grid:** `.rn-desk { display: grid; grid-template-columns: 148px minmax(0, 1fr) auto; align-items: center }`. Each `> *` gets padding 20 px 24 px.
  - `.rn-count` has a `--line` right border and stretches to full height.
  - The CTA cell has `padding-left: 0`.
- **Text:**
  - `.rn-name`: Inter 600 19/26.
  - `.rn-why`: 14/20 `--ink-2`, with `::first-letter { text-transform: uppercase }`. The API's `why` is a lower-case fragment ("call-back she asked for, 09:30"), so this capitalises it for display only.
- **The jewel:**

  ```css
  .ring-next-card .rn-cta {
    display: inline-flex; gap: 10px; align-items: center; min-height: 54px; padding: 0 24px 0 26px;
    border-radius: var(--r-sm); color: var(--on-gold); font: 600 15.5px/20px var(--font);
    background: var(--gold) linear-gradient(180deg, var(--gold-hi), var(--gold) 30%, var(--gold) 70%, var(--gold-lo));
    box-shadow: var(--shadow-jewel);
  }
  ```

  The text band stays on pure `--gold`, at 5.0:1 or better.
  - Hover: `filter: brightness(.94)`. Active: `translateY(1px)`.
  - `.kbd` inside: white at 45% border.
- **Phone (under 900):**
  - One column. `.rn-count` shows the eyebrow only, with padding 16 px 18px 0. `.rn-first > .eyebrow` is hidden.
  - `.rn-name` is 18/24 and `.rn-why` is 14.5/20.
  - `.rn-cta`: `display: flex; width: calc(100% - 36px); margin: 14px 18px 18px; min-height: 56px; font-size: 16px; justify-content: center`.
- **Inert:** `[inert] .ring-next-card .rn-cta` becomes `background: var(--surface-2); background-image: none; color: var(--ink); box-shadow: none`. This replaces the old `[inert] .ring-next-card` rule.
- **Closed or empty:** `.ring-next-panel` is the same vellum card **without** the lift and without gold. It shows the eyebrow "Ring next · N", the server sentence at 16/24, and a clock icon. Copy is unchanged ("Calls open at 08:00. …").

### 5.7 Figures strip (Today's tiles)

Keep `div.tiles.today > a.tile` (tests use `.tiles` on Overview only, but keep the classes anyway).

- `.tiles.today`: `display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0`, with `--line` top and bottom borders.
- `.tiles.today .tile`: no box (`border: 0; background: none; border-radius: 0`), padding 14 px 18 px 14 px 0.
  - Each tile after the first gets padding-left 18 px and a `--line` left border.
  - Desktop: `display: flex; align-items: baseline; gap: 10px`.
  - Phone: stacked, with padding 12 px 8 px 12 px 0 (the 2nd to 4th get padding-left 10 px).
  - Hover: `rgba(239,232,218,.6)`.
- `.n` and `.l`: as §5.2. `.n.alert` turns `--bad` **with a ■ glyph** (§2).

### 5.8 Cards, rows and the ledger

- **`.card`:** `--surface`, a 1 px `--line` border, `--r-md`, `--shadow-card`. With `.pad`, the inset is `var(--pad)`.
- **Card header** (`.card > h2.eyebrow:first-child`, or `.card-h` where markup allows): label in eyebrow style, an optional right link, 12 px below it.
- **`.rows` (boxed list):** a card container with `overflow: hidden`, and children separated by a 1 px `--line`.
- **`.rows.ledger` (open list, new modifier):**
  - No box. `border-top: 1px solid var(--ink)`, hairlines between rows, `border-bottom` on the last row.
  - `border-radius: 0; background: none; box-shadow: none`.
  - Used for **Today › Call-backs today** (the "clean call list") and the Follow-ups lists. Add `ledger` to those `div.rows` in the JSX.
- **`.prow` row anatomy:**
  - `min-height: var(--row)`, padding 12 px 16 px, `display: flex; gap: 12px; align-items: center`.
  - Leading cell: `.when` (time; Inter 600 15 px, tabular, 52 px) or a glyph.
  - Main: `.row-name` plus one `.meta` line, wrapping to at most 2.
  - Trailing: a status, a secondary-small action or `.chev` (`--ink-3`).
  - Hover: `--surface-2`, or `rgba(239,232,218,.55)` inside the ledger.
  - **Late or overdue:** `box-shadow: inset 3px 0 0 var(--bad)` together with the ■ word that is already there.
  - **Stopped:** `inset 4px 0 0 var(--stop)`, `--surface-2`, `--ink-2`.
  - **Current queue row** `.qrow.current`: `--surface-2` and `inset 2px 0 0 var(--ink)`.
- **`.listline`:** 44 px (48 on the phone), padding 0 16 px, label on the left, tabular count on the right. Inside a side card it is a hairline row.
- **`.kv`** (Sign-up, My day `dl`):
  - `grid-template-columns: max-content minmax(0, 1fr)`.
  - `dt` and `dd` get padding 8 px 0 and a `--line` top border, at 13.5 px.
  - `dt` is `--ink-2`; `dd` is right-aligned, tabular and `overflow-wrap: anywhere`.
  - `.myday` uses the same rows.

### 5.9 Tables (`table.dt`)

- **Table:** `border-collapse: separate; border-spacing: 0; width: 100%; background: none; border: 0; border-top: 1px solid var(--ink)`.
- **`th`:** 11/14 px, weight 600, `var(--caps)`, caps, `--ink-2`, padding 10 px 12 px, `background: var(--bg)`, `text-align: left`, `white-space: nowrap`. Sticky from 900 with `top: var(--topbar)`.
- **`td`:** `height: 48px; padding: 8px 12px; border-top: 1px solid var(--line); vertical-align: middle`. Numbers are right-aligned and tabular (`td.tnum`).
- **Rows:** `tr.clickable:hover td` gets `rgba(239,232,218,.55)`. `tr.stopped` gets `--surface-2` and `--ink-2`, and its first cell gets `inset 4px 0 0 var(--stop)`.
- **Inside the table:** `.dt .pill` and `.dt .status` wrap (§1.1). `.dt a` is weight 600 with no underline, and underlined on hover.
- **People columns:** §1.1. Implement them as `.people-layout .dt th:nth-child(2) { width: 48px }` and so on.
- **Stacked below 900** (`.dt.stackable`):

  ```css
  @media (max-width: 899px) {
    .dt.stackable thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
    .dt.stackable, .dt.stackable tbody, .dt.stackable tr, .dt.stackable td { display: block; width: auto; }
    .dt.stackable tr { padding: 12px 16px; border-top: 1px solid var(--line); }
    .dt.stackable td { height: auto; padding: 2px 0; border: 0; }
    .dt.stackable td[data-label]::before { content: attr(data-label) ' · '; color: var(--ink-2); font-size: 12.5px; }
    .dt.stackable td:first-child::before { content: none; }
  }
  .table-wrap { overflow: visible; }   /* no sideways strip anywhere */
  ```

  The first cell (the name) has no label.

### 5.10 Chips, pills and status (glyph + word, always)

- **Base `.pill`, `.chip`, `.status`, `.badge`, `.claude-badge`:** one selector list, all `display: inline-flex; align-items: center; gap: 6px; height: 24px; padding: 0 10px; border-radius: var(--r-pill); font: 500 12px/1 var(--font); white-space: nowrap`.
  - `.status.st-plain` has `padding: 0` and `height: auto; min-height: 20px`.
- **Variants:**

  | Element | Look |
  |---|---|
  | `.pill` (stage) | 1 px `--line-strong`, `--ink`, transparent. Neutral, per §11.1 rule 2 |
  | `.chip` (info) | `--surface-2` with `--ink-2` |
  | `.st-*-soft` | tinted background with status colour text |
  | `.st-chrome` (lock) | `--chrome` with `--on-chrome` and the ● glyph (§2) |
  | `.st-stop` | solid `--stop`, white, weight 700, .04em, ■ |

- **`NeedChips`:** the ○ glyph is 12 px, at 12.5/18 px weight 500 in `--info`, with gaps of 4 px 12 px.
- **`.badge`** (counts): 18 to 22 px, tabular, weight 600, `--ink` on `--bg`, or `--on-chrome` on chrome.
- **`.claude-badge`:** `--info-soft` with `--info` and the ◆ glyph. Unchanged copy.

### 5.11 Buttons

All buttons share `min-height: var(--ctl)` (48 on the phone, 40 on the desktop), `--r-sm`, padding 0 16 px, 600 weight, an 8 px gap, the 120 ms press and `:focus-visible { box-shadow: var(--focus) }`.

| Kind | Recipe |
|---|---|
| `.btn-primary` (**the jewel**) | `background: var(--gold) linear-gradient(180deg, var(--gold-hi), var(--gold) 30%, var(--gold) 70%, var(--gold-lo)); color: var(--on-gold); border: 0; box-shadow: var(--shadow-jewel); letter-spacing: .01em`. Hover: `filter: brightness(.94)`. Active: `background-color: var(--gold-press); background-image: none`. Inside `[inert]` it is neutral (§5.6). `.btn-lg`: 56 px on the phone, 48 on the desktop |
| `.btn-secondary` | `--surface`, 1 px `--line-strong`, `--ink`. Hover `--surface-2` |
| `.btn-quiet` (ghost) | transparent, `--ink`. Hover `rgba(38,43,48,.05)` |
| `.btn-danger` | `--surface`, `--bad` border and text. Hover `--bad-soft`. `.btn-danger-solid` only inside a confirm |
| `.btn-ruled` (disabled by a rule) | `--surface-2`, `--ink-2` (5.6:1), `--line` border, lock or clock icon plus the reason. Never a silent grey |
| `.textbtn` / `.link` | ink, with a 1 px underline offset 3 px in `--line-strong` (ink on hover). 44 px tall on the phone (§2) |
| `.iconbtn` | 44 px on the phone and 40 on the desktop, `--r-sm`. Hover `--surface-2`, or `--chrome-active` on chrome |
| `.kbd` | 20 px, 1 px `--line-strong`, radius 4, 11 px weight 600, `--ink-2` on `--surface`. Hidden on coarse pointers and on the phone (unchanged) |

### 5.12 Inputs

- **`.input`, `.select`, `.textarea`:**
  - `min-height: 48px` on the phone and 44 px on the desktop.
  - Padding 10 px 12 px, a 1 px `--line-strong` border, `--r-sm`, `--surface-raised`, 16 px text (15 px on the desktop).
  - Placeholder `--ink-3`.
  - **Focus:** `--ink` border plus `var(--focus)`.
  - **Invalid** (`aria-invalid`): `--bad` border with a 1 px `--bad` ring, plus the `.err` line with ■.
- **`.select`:** gets the native arrow. There is no custom SVG (no new bytes).
- **`.label`:** 13.5/20 px at weight 600, 6 px below. **`.hint`:** meta.
- **DOB boxes:** 56 / 56 / 76 px, centred and tabular. **`.dob-words`:** a read-back chip on `--surface-2` with `--ink` and tabular figures (live region unchanged).
- **`.check`:** 48 px rows, with a 22 px box in `accent-color: var(--ink)`.

### 5.13 Segmented controls, tabs and filters (one recipe)

These are `.seg span`, `.filters button`, `.qchip`, `.list-chips a` and phone `.tabs a`. All five near-duplicate recipes become one selector list:
- 36 px on the desktop (40 for `.qchip`), and 48 on the phone or any coarse pointer.
- Padding 0 14 px, `--r-pill` (`.seg span` uses `--r-sm`), a 1 px `--line-strong` border, `--surface`, 13.5 px weight 500.
- **Selected or pressed** (`:checked + span`, `[aria-pressed=true]`, `[aria-current=true|page]`): `--chrome` with `--on-chrome` and a `--chrome` border. Charcoal fill, never a gold fill; the current `.tabs` pill adds a 2 px gold ring and weight 600 on the phone, and the desktop tab underline is gold (15 Nov, §4.3).

Two further variants:
- **`.filters` on Person history:** the mockup's *track* variant. `.filters { display: inline-flex; padding: 3px; gap: 2px; background: var(--surface-2); border-radius: var(--r-pill) }`, with the buttons borderless and transparent. Pressed is `--surface` with `0 1px 2px rgba(38,43,48,.08)`. The minimum width is 44 px on the phone.
- **`.tabs` on the desktop:** underline tabs, 44 px tall. `--ink-2` at weight 600; current is `--ink` with a 2 px `--ink` underline; a 1 px `--line` base line under the row.
  - **Phone:** `flex-wrap: wrap; overflow: visible; border: 0; gap: 8px` with the pill recipe (§1.2).

### 5.14 Sheets and dialogs

- **`.sheet`:** `--surface-raised` and `--shadow-sheet`.
  - Bottom sheet on the phone: `border-radius: var(--r-lg) var(--r-lg) 0 0`, at most 92 vh.
  - **Side** on the desktop: 560 px with `border-radius: var(--r-lg) 0 0 var(--r-lg)`.
  - **Centre** on the desktop: `min(560px, 92vw)`, `--r-lg`, `--shadow-pop`.
  - `.sheet-full` on the phone: full screen with no radius.
- **`.sheet-head`:** 60 px (56 on the phone), padding 8 px 8 px 8 px 20 px, a 1 px `--line` bottom border. The h2 is Playfair 400 22/28 (§5.2).
- **`.sheet-body`:** padding `var(--pad)` (20 px on the desktop).
- **`.sheet-foot`:** padding 12 px 20 px, a 1 px `--line` top border on `--surface-raised`. The primary sits on the right on the desktop and fills the width on the phone. There is at most one gold button per sheet (Save, Book call-back, "They said yes: save", Add).
- **`.scrim`:** `--scrim` with the 150 ms fade.
- **More sheet `.more-list`:** 52 px rows with a 20 px icon and a `--r-sm` hover on `--surface-2`. Theme uses the segmented recipe.
- **Search popover `.search-pop`:** `--surface-raised`, 1 px `--line`, `--r-lg`, `--shadow-pop`, 6 px padding. Options are 52 px; the selected one is `--surface-2`.

### 5.15 Toasts

- `.toast`: `--ink` background (= `--chrome-deep`) with `--on-chrome` text. `--r-md`, `--shadow-lift`, 48 px, padding 6 px 6 px 6 px 16 px, 14 to 15 px.
- `.toast .btn`: transparent with a `rgba(243,238,228,.5)` border.
- Position and the `aria-live` behaviour are unchanged.

### 5.16 Banners

- `.banner`: `--r-md`, padding 12 px 16 px, `min-height: 48px`, 14/20 px, glyph or icon first, actions on the right (wrapping), as now.
- The tones are unchanged. Stop stays solid red and at least 56 px tall.
- **Today's practice card:** an info banner with "Start practice" (secondary small) and dismiss ×. Keep it. On the phone the actions row aligns right, below the sentence.

### 5.17 Skeletons (new `Skeleton` in `ui/kit.tsx`)

```tsx
const SK: Record<string, string> = {
  today: 'h eb rn strip rows', overview: 'h tiles cols', person: 'h cols', list: 'h bar rows', table: 'bar rows',
  board: 'h lanes', call: 'h1 ph why rows', card: 'h card', line: 'l l',
};
export function Skeleton({ kind = 'list', label = 'Loading' }: { kind?: keyof typeof SK; label?: string }) {
  return <div class={`skel skel-${kind}`} role="status" aria-busy="true"><span class="vh">{label}…</span>
    {SK[kind].split(' ').map((k, i) => <i key={i} class={`sk-${k}`} />)}</div>;
}
```

CSS:
- `.skel { display: grid; gap: 16px; animation: fade 200ms 300ms both }`, which shows nothing for the first 300 ms.
- `.skel i { display: block; background: var(--surface-2); border-radius: var(--r-sm) }`.
- The shapes:

  | Shape | Size |
  |---|---|
  | `.sk-h` | 38 × 40% |
  | `.sk-eb` | 12 × 120 px |
  | `.sk-rn` | 132 px tall, `--r-lg`, as a vellum card with a hairline and an inner bar |
  | `.sk-strip` | 64 px, hairlines top and bottom |
  | `.sk-rows` | 280 px. Drawn with `repeating-linear-gradient(var(--surface-2) 0 14px, transparent 14px 52px)` on a vellum card, so a single element looks like five rows |
  | `.sk-tiles` | 110 px, `repeating-linear-gradient(90deg, …)` |
  | `.sk-cols` | 360 px, two columns via a gradient |
  | `.sk-lanes` | 420 px, `repeating-linear-gradient(90deg, var(--surface-2) 0 200px, transparent 200px 208px)` |
  | `.sk-card` | 160 px vellum |
  | `.sk-l` | 12 px × 60% |

- No shimmer. On the phone the same shapes run full width.
- **Tests:** none wait on "Loading…" text, so this is safe.

### 5.18 Empty states

- **`.empty` (the existing `Empty`):**
  - A vellum panel with a 1 px `--line` border, `--r-md`, padding 40 px 24 px, centred.
  - Headline in `.display` (Playfair 400 22/28 on the phone, 24/30 on the desktop). The sentence is `--ink-2`, 15/22 px, max 52ch, centred.
  - One action button with 16 px above it.
  - Watermark: `logo-icon.svg`, 72 px at 6%, 12 px from the top.
  - Inside a card, drop the panel border and background (`.card > .empty`) to avoid a card in a card.
- **`.empty-line` (new; replaces the four plain one-liners):**
  - `display: flex; gap: 10px; align-items: center; min-height: 48px; padding: 12px 16px; background: var(--surface-2); border-radius: var(--r-md); color: var(--ink-2); font-size: 14px`.
  - A ○ glyph via `::before`: a 10 px circle with a 1.5 px `currentColor` border.
  - The words are unchanged.

### 5.19 Focus

~~The global `:focus-visible { box-shadow: var(--focus) }` stays.~~ **Fix pass:** the ring is now `outline: 2px solid var(--ink); outline-offset: 2px` over `box-shadow: 0 0 0 2px var(--bg)`. It looks the same, but the jewel, lift and card shadows (which replaced the box-shadow ring) can no longer hide it, and it shows in forced-colours mode. Inside `.rows` it is drawn 2px inside the row.

---

## 6. Per-screen checklist

For each screen: tick the layout, then the components, then the fixes, then loading and empty, then the selectors to keep.

### auth (`screens/auth.tsx`, plus the `app.tsx` boot)
- [ ] **`.auth`:** paper, full height, centred, padding 24 px 16 px.
- [ ] **`.auth-card`:** max 420 px, vellum, 1 px `--line`, `--r-lg`, `--shadow-lift`, padding 32 px 28 px (24 px 20 px on the phone).
  - [ ] `.logo-stacked` 140 px, centred, 20 px below.
  - [ ] `h1` Playfair 400 28/34, centred.
- [ ] **Login, code step and invite:**
  - [ ] Fields 48 px.
  - [ ] `PasswordInput` eye button 48 px inside the field.
  - [ ] Primary jewel `btn-lg btn-block` (Sign in, Continue, Set password): the **only** gold (test "one gold: login").
  - [ ] `.auth-note` 13 px `--ink-2`, centred, with a hairline above and 16 px of padding.
- [ ] **`.code-input`:** 24 px, .3em, tabular. **QR:** white tile with `--r-md`, a hairline and 8 px of padding. **`.secret`:** tabular, 600.
- [ ] **`.strength`:** four 4 px bars, `--r-pill`, with the word beside them (already glyph-free text, which is fine).
- [ ] **HouseRulesCard** (`.auth-card.card.pad`):
  - [ ] Max 560 px. `h1.section-title` serif 24/30.
  - [ ] `.rules-list` items as hairline rows. Counters are Inter 600 inside a 24 px outline circle (not serif: they are numbers).
  - [ ] "I've read these" is the jewel.
- [ ] **Curtain:** the same card on paper, `h1.section-title` serif, Unlock jewel, "Sign out instead" link.
- [ ] **Re-auth dialog:** centre sheet. Its submit is primary, which is the one gold while it is open (the page behind is inert, so its gold turns neutral).
- [ ] **Boot:** the `logo-icon` monogram at 40 px and 6% in `main.auth`, with screen-reader-only "Loading…".
- [ ] **Keep:** the labels "Email" and "Password"; the button names "Sign in", "I've read these" and "Unlock"; the texts "Email or password not right." and "Locked after 30 minutes. Enter your password to carry on."; `img.qr`; `.secret`.

### today (`screens/today.tsx`)
- [ ] **Grid:**
  - [ ] 1280 and wider: `.today-grid { grid-template-columns: minmax(0, 1fr) 300px; gap: 32px }`.
  - [ ] 900 to 1279: `minmax(0, 1fr) 260px; gap: 24px`.
  - [ ] The side column is **My day, Lists and the Claude line** (JSX: move `lists` and `claude_line` into `.side` on the desktop; keep them in the main stack on the phone).
- [ ] **Header:** `p.eyebrow` date, `h1.display` "{greeting()}, <em>{name}.</em>" (both widths), `CallingPill`. On the desktop, "Updated hh:mm" sits on the right of the header row; on the phone it stays at the bottom. Add the 320 px hairline under the header on the desktop.
- [ ] **Ring next card:** markup and CSS from §5.6. The closed or empty state is `.ring-next-panel` (neutral).
- [ ] **Practice banner:** as §5.16.
- [ ] **Figures strip:** `.tiles.today`, from §5.7.
- [ ] **Finish these:** `section` with `h2.sec-h` serif "Finish these (n)" and meta "· dialled, nothing logged". `.rows.ledger` rows: `prow.overdue` with ■ and "Log it" secondary small.
- [ ] **Owner Needs you:** `h2.sec-h`, then `FlagList` (no gold here: `gold={false}`).
- [ ] **Call-backs today: the clean call list.**
  - [ ] `h2.sec-h` "Call-backs today", with `span.meta` "· times we promised".
  - [ ] `.rows.ledger` with `prow` rows in a 52 px grid of time | name, then one meta line (need chips, the late ■ or after-shift ▲ status, "booked by …") | Take it or chevron.
  - [ ] Late rows get the red bar.
- [ ] **Side cards:**
  - [ ] **My day:** `card` with eyebrow plus a right meta, and `dl` as kv rows (§5.8).
  - [ ] **Lists:** `card` with eyebrow "Lists" and the right link "All lists" (44 px tall on the phone); `listline` rows; alert counts with ■.
  - [ ] **Claude line:** the ◆ heartbeat, 12.5 px, `--info`.
- [ ] **Empty:** `Empty` (unchanged copy). "No call-backs booked for today." becomes `.empty-line`.
- [ ] **Loading:** `Skeleton kind="today" label="Loading Today"`.
- [ ] **Keep:**
  - [ ] the text "Ring next ·" and the "Try it once on the Practice Patient" banner
  - [ ] "Calls open until 21:00"
  - [ ] "Call-backs today"
  - [ ] `.ring-next-card` (clicked on the phone)
  - [ ] the N key
  - [ ] one gold at 1280 and 390
  - [ ] 48 px targets
  - [ ] no sideways scroll

### ringnext, the call screen (`screens/ringnext.tsx`)
- [ ] **Layout:** desktop `.call` 280 px | 1fr (with `300px` for the script pane at 1280 and wider, as now). The rail is 64 px (test). Every `calc(100vh - 56px)` and `top: 56px` becomes `var(--topbar)`.
- [ ] **Queue pane `.call-queue`:**
  - [ ] Paper, a `--line` right border, padding 16 px 8 px.
  - [ ] Header: eyebrow "Ring next · 1 of 4" plus the calling pill.
  - [ ] `.qrow` ledger rows: name 14.5/20 600, `.why` 13 px `--ink-2` (late in `--bad` together with its words).
  - [ ] `.current`: well with a 2 px ink bar. `.locked`: `--ink-2` with the chrome pill and ● (§2).
  - [ ] "Hidden right now: n ›" quiet; "Pause ringing" secondary block.
- [ ] **Centre `.call-scroll`:**
  - [ ] Padding 24 px 28 px. The slide-in is 240 ms.
  - [ ] `h2.person-name` is **Inter 700** 28/34 (24/30 on the phone).
  - [ ] Meta line.
  - [ ] `.call-phone` Inter 600 26/32, tabular.
- [ ] **`.whynow`:** `--info-soft`, `--r-md`, padding 14 px 16 px. Eyebrow in `--info`; `.text` in `--ink` 16/24 500. Late is `--bad` text with its words.
- [ ] Section eyebrows (Still needed, Household, Before, Claude will) get 20 px between them.
- [ ] **Household tokens:** 36 px rings (states unchanged).
- [ ] **"Before":** hairline rows.
- [ ] **`.call-bar`:**
  - [ ] Sticky bottom, `rgba(246,242,234,.92)` with blur and a `--line` top border.
  - [ ] Call is the jewel `btn-lg` with the number and the C key; WhatsApp and Email are secondary; Copy is quiet.
  - [ ] On T5, WhatsApp is the jewel and Call is secondary (one gold, unchanged logic).
- [ ] **Outcome pad `.outcomes`:**
  - [ ] Tiles 3 × 2 on the desktop (48 px) and 2 × 3 on the phone (64 px), with a 12 px gap on the phone and 8 px on the desktop.
  - [ ] Each tile: `--surface`, 1 px `--line-strong`, `--r-sm`, with the kbd and label.
  - [ ] `.got`: 1.5 px `--ok` border and `--ok` label. `.destructive`: `--bad` label.
  - [ ] **`.dim`** (before Call): `--surface-2`, dashed `--line-strong`, `--ink-2` label (5.6:1, still usable).
  - [ ] `.outcome-secondary`: text buttons with keys; "They said stop" in `--bad`.
- [ ] **Script pane `.call-script`:** paper, a `--line` left border, padding 16 px; `ScriptPanel` (see script).
- [ ] **Phone:**
  - [ ] `.callmode-bar`: paper, 56 px, back chevron 44 px, h1 Inter 600 17 px, Skip quiet.
  - [ ] The outcome sheet and the What-to-say sheet are bottom sheets.
- [ ] **States:**
  - [ ] Loading: keep the visible "Finding the next person…" meta, then `Skeleton kind="call"`.
  - [ ] Paused: `card` with `--shadow-lift`, h2 `.display` "Ringing paused", the stats line `.section-title.tnum` (Inter), and "Start ringing again" as the jewel.
  - [ ] Practice done, closed and empty all use `Empty`.
- [ ] **Keep:** `.call-center .person-name`, `.whynow .text`, `.outcomes button`, `.call-queue .qrow.locked`, `.call-scroll`, `.call-queue`, the "Call 07700 …" button name, "Rang from another phone?", rail ≤ 64 and one gold (1280 and 390).

### details, the Got details sheet (`screens/details.tsx`)
- [ ] **Shell:** side sheet 560 px on the desktop, full screen on the phone. The serif title stays the same text.
- [ ] **Main person:** `h3.section-title` serif 20/26 with `span.meta` "(main)" in Inter. First and last name in two columns at 600 px and wider. "on file" rows as `between` with a quiet "Change".
- [ ] **DOB:** 56 / 56 / 76 boxes plus the `.dob-words` chip (§5.12). Errors inline `.err` with ■.
- [ ] **Family rows:** `.hcard` (vellum, hairline, `--r-md`, padding 14 px 16 px) with an eyebrow header and a remove × (44 px).
- [ ] **"Still to name":** the warn status with ▲ (already glyph and word).
- [ ] **Source:** segmented `.seg`.
- [ ] **Read-back panel:** well, `--r-md`, padding 16 px. Eyebrow "Read back: say this", then `.answer-text` **Inter** 20/28 500.
- [ ] **Footer:** the primary "They said yes: save" is the jewel and the only gold; "Back" and "Cancel" are quiet.
- [ ] **Keep:** `[id$="-dob-dd|mm|yyyy"]`, `.dob-words`, `.fam-first`, `.answer-text`, `.err`, "Add a house number or house name.", one gold (Got details and Read back at 1280).

### person (`screens/person.tsx`)
- [ ] **Header ("calling card"):**
  - [ ] `.backlink` 13 px `--ink-2`.
  - [ ] `.person-head`: on the left, h1 `.person-name` Playfair 36/42 (28/34 on the phone), with the age and "household of n" spans in Inter.
  - [ ] Below that: a chips row with the stage select styled as a pill-select (`.select` 36 px, `--r-pill`), days, Next, and "Take it" (44 px on the phone).
  - [ ] Claude line (◆).
  - [ ] Desktop actions on the right: Call (jewel, C), WhatsApp, Email, What happened (secondary).
  - [ ] A 1 px `--line` bottom border, padding-bottom 20 px, margin-bottom 24 px.
- [ ] **Columns:** §1.3 d. 1280 and wider: three columns. 900 to 1279: two columns with history spanning two rows. Phone: folds.
- [ ] **Still needed and Household:**
  - [ ] Eyebrow heads.
  - [ ] `.hcard`: vellum, hairline, `--r-md`, padding 14 px 16 px.
  - [ ] `.hcard.placeholder`: dashed `--line-strong`, transparent.
  - [ ] Masked DOB `••/••/2015` is tabular, with a quiet "Show" (eye) button at 40 px.
- [ ] **Contact:** card rows. The "✓ call ✕ WA" allowed line keeps its words.
- [ ] **History card:**
  - [ ] h2 serif "History", 22/28.
  - [ ] `.filters` in the track variant (§5.13).
  - [ ] Note textarea 88 px.
  - [ ] `.timeline` rows: grid of 96 px | 1fr, hairlines, `.who` 13 px weight 600, `.claude-badge`.
  - [ ] "Nothing here yet." becomes `.empty-line`.
- [ ] **Side cards:** Next step (eyebrow, `row-name`, `patient-words` italic, Change secondary, Clear quiet), Send a text (texts), Claude, Open flags, Sign-up (`.kv` fixed: §1.3 d).
- [ ] **Stop:** a solid red banner at the top; the contact buttons are removed, so there is **no gold** on the page (test).
- [ ] **Phone:**
  - [ ] `.sticky-actions`: `rgba(252,250,245,.94)` with blur, a `--line` top border, three 56 px buttons (Call jewel, WhatsApp or Email, What happened).
  - [ ] `.collapse.card` summaries 52 px with a rotating chevron. Keep the "no card in a card" rules, including `section.texts > h2 { display: none }` in the fold.
- [ ] **Loading:** `Skeleton kind="person"`.
- [ ] **Keep:** headings `/Morag Baird/`; "Born ••/••/2015" and its Show; "STOP · DO NOT CONTACT"; `.sticky-actions`; `section.texts`; `.claude-badge`; no sideways scroll at 390; one gold.

### people (`screens/people.tsx`)
- [ ] **Header:** h1 serif (the list name or "People"), with Add someone secondary (plus They rang us on the phone).
- [ ] **Search:** `.search` at 48 px.
- [ ] **Lists:** phone `<select>` "List" (§1.2 fix 1). 900 to 1439: wrapped chips. 1440 and wider: `.lists-rail` card (sticky `top: calc(var(--topbar) + 16px)`, rows 40 px, current `--surface-2` with a 2 px ink bar).
- [ ] **Filters:** a row of selects, `flex: 1 1 160px`, wrapping; two per row on the phone.
- [ ] **Desktop:** `table.dt` ledger plus the People column widths (§1.1). `LeadCells` keep their markup.
- [ ] **Phone:** `PersonCardRow` `.prow`. The name wraps (§2), the next-step `.meta.tnum` stays, then the stage pill and need chips, then phone · postcode · source.
- [ ] **Pager:** secondary small buttons with a tabular meta. The footer meta lines stay.
- [ ] **Empty:** `Empty` (copy unchanged), with its Add action.
- [ ] **Loading:** `Skeleton kind="table"` on the desktop and `kind="list"` on the phone.
- [ ] **Keep:** `table.dt`, `tr.stopped`, `.prow .meta.tnum`, the "People" and "Stopped" headings, no sideways scroll at 390, 1024, 1280 and 1366.

### board (`screens/board.tsx`)
- [ ] **Header:** h1 serif "Board", meta "Waiting list" on the right.
- [ ] **`.board`:** flex with an 8 px gap (12 px at 1440 and wider). `.lane { flex: 1 1 200px; min-width: 168px; max-width: 260px; background: var(--surface-2); border-radius: var(--r-md) }`.
- [ ] **`.lane-head`:** name 11.5 px caps `var(--caps)` with a tabular count, hint meta, stuck ▲ in warn.
- [ ] **`.bcard`:**
  - [ ] Vellum, hairline, `--r-md`, padding 10 px 12 px, `--shadow-card`, `min-height: 64px`, `display: flex; flex-direction: column; gap: 4px`.
  - [ ] Name 14/20 600, clamped to 2 lines (replacing the ellipsis).
  - [ ] Meta 12.5/18.
  - [ ] `.movebtn` quiet small, `align-self: flex-end`.
  - [ ] `.stopped` per §2.
- [ ] **`.lane-folded`:** 56 px, vertical caps text, `--surface-2` (hover `--line`).
- [ ] **`.drop-ok`:** a 2 px ink inset ring.
- [ ] **Phone:** `.rows.acc` accordion with a 56 px summary (stage name plus count) and `.propbar` 4 px on `--surface-2` with a chrome fill. The cards inside are the same.
- [ ] **Loading:** `Skeleton kind="board"`.
- [ ] **Keep:** `.board` fits 1280 (888 ≤ 1000), three `.lane-folded`, `.acc summary`, `.acc details`, the "Move to…" keyboard path, one gold.

### overview (`screens/overview.tsx`)
- [ ] **Header:**
  - [ ] h1 `.display` = `date_label` (**the text is unchanged**; the test looks for "Monday 16 November"), Playfair 40/46.
  - [ ] Meta row: Updated, the refresh `iconbtn` and the calling pill.
  - [ ] The ◆ heartbeat line (late is `--bad` with its words).
- [ ] **KPI `.tiles.four`:**
  - [ ] Four across on the desktop, 2 × 2 on the phone.
  - [ ] **The listitem fix** (§1.3 a).
  - [ ] Tile: vellum, hairline, `--r-md`, padding 18 px 20 px. `.n` Inter 400 34/40, tabular. `.l` 13 px `--ink-2`. `.sub` meta. `.cmp` ▲/▼ with its words.
- [ ] **`.ov-grid`:** `minmax(0, 1.2fr) minmax(0, 1fr)` with a 24 px gap.
- [ ] **Needs you:**
  - [ ] Keep `h2#ny-h.eyebrow + span.tnum` adjacent; style the count as a `.badge`.
  - [ ] `FlagList` `.flag-item` rows: glyph, sentence, then an actions row. Only the **first** action is gold ("Ring now"); the rest are secondary.
- [ ] **Team now:** desktop ledger table with numeric columns of at least 48 px; phone `.prow`.
- [ ] **Queue card:** eyebrow, then `.section-title.tnum` (Inter, a numbers line), then "See who" secondary.
- [ ] **By source card:** hairline `between` rows.
- [ ] **Empty Needs you:** `.card > .empty` without the double frame.
- [ ] **Loading:** `Skeleton kind="overview"`.
- [ ] **Keep:** `.tiles`, `.tiles.four .tile` (4), "Waiting for ad data", `#ny-h + .tnum`, "Missed call-back · C.R. 08:45 · Amy", and the only gold being "Ring now".

### followups (`screens/followups.tsx`)
- [ ] **`.wrap-narrow`:** 720 px. h1 serif with "Start Ring next" secondary small.
- [ ] **Sections:**
  - [ ] h2 `.sec-h` serif: "Finish these (n)", "Late call-backs (n)" with the ■ glyph and `--bad` colour, and "Call-backs today (n)".
  - [ ] Lists are `.rows.ledger`.
  - [ ] `CbRow` uses the `prow` anatomy (§5.8).
- [ ] **"No more call-backs booked for today."** becomes `.empty-line`.
- [ ] **"Everything else":** a card with three secondary small buttons (wrapping).
- [ ] **Empty:** with people due, `Empty` with a **jewel** "Start Ring next" (the only gold); otherwise "All clear".
- [ ] **Loading:** `Skeleton kind="list"`.

### messages (`screens/messages.tsx`)
- [ ] **Header:** h1 serif ("Messages" or "What to say").
- [ ] **`.tabs`:** underline tabs on the desktop; wrapped pills on the phone, with **no sideways strip** (§1.2, §5.13).
- [ ] **Replies:** `FlagList` with the first card's suggestion gold and the patient's words italic; `Empty` when there are none.
- [ ] **Templates:**
  - [ ] `.wrap-narrow` cards with `h3.row-name` and the "approved" status **with ✓** (§2).
  - [ ] `.tpl-body` 14/21, max 72ch, `white-space: pre-wrap`.
  - [ ] Eyebrow group heads.
- [ ] **What to say:** `ScriptPanel` in a `card pad`.
- [ ] **Confirm and Bounced:** `Empty` "Coming later this week" (copy unchanged).
- [ ] **Loading:** `Skeleton kind="list"` in all three spots.
- [ ] **Keep:** `.tabs`, `.tpl-body`, "Never say".

### texts, the Send a text panel (`screens/texts.tsx`)
- [ ] **`section.texts.card`:** h2 eyebrow "Send a text" (hidden inside the phone fold, as tested).
- [ ] **Controls:** template `select`, `textarea` 136 px, and the `[aria-live]` counter (meta; the over-limit or never-say states use their glyph and word colour).
- [ ] **"Send text":** **secondary**, never gold.
- [ ] **Timeline:** `.timeline` rows with a glyph and word status; Cancel is quiet.
- [ ] **Keep:** `section.texts`, `section.texts textarea`, `[aria-live]`, "Waiting to send", "Cancelled before it went.".

### script (`screens/script.tsx`)
- [ ] **`.script-sec`:** hairline separated, padding 12 px 0. `.t` 14/20 600 with the section number in a 22 px outline circle (Inter 600, not serif). `p` 15/22. A voicemail already left is struck through.
- [ ] **They asked chips:** `.chips` with `.qchip` (the segmented recipe, 40 px / 48 px; pressed is chrome).
- [ ] **`.answer-box`:** well, `--r-md`, padding 16 px. `.answer-text` 20/28 500, Inter.
- [ ] **`.never-say`:** well, `--r-md`, padding 12 px 14px, 13/19 px.

### add, the Add someone / They rang us sheet (`screens/add.tsx`)
- [ ] **Shell:** centre sheet 560 px on the desktop, full on the phone. Serif title.
- [ ] **Body:** fields 48 / 44 px, `.seg` segmented, `.check` rows 48 px, and the `.collapse` "More" fold with a 52 px summary.
- [ ] **Footer:** the primary (Add) is the jewel; Cancel is quiet.
- [ ] **Keep:** labels, `.err`, `input[name="cbq"]` where it is used in the call-back picker.

### audit (`screens/audit.tsx`)
- [ ] **Header:** h1 serif with "Verify the chain" secondary small. The head meta is tabular. The verify result is an `ok` or `bad` Banner (glyph and word).
- [ ] **Table:**
  - [ ] Ledger on the desktop.
  - [ ] Add `class="dt stackable"` plus `data-label` on the tds; stacked rows below 900 (§5.9).
  - [ ] Cells: `.strike` for undone entries; the change column wraps (`overflow-wrap: anywhere`).
- [ ] **Loading:** `Skeleton kind="table"` while `busy && !items.length` (this is new; today it shows a bare header).
- [ ] **Older:** secondary button.
- [ ] **Keep:** `table.dt`, `table.dt tbody tr`, "Chain checked", one gold (none here).

### settings (`screens/settings.tsx`)
- [ ] **Header and tabs:** h1 serif "Settings". `.tabs` (seven owner tabs): underline on the desktop, wrapped pills on the phone. The nested Wording tabs are the same.
- [ ] **Team & logins:**
  - [ ] Intro `small` with "Add a team member" secondary.
  - [ ] `LinkBox` `.linkbox`: well, `--r-sm`, a copy `iconbtn`.
  - [ ] **Table:** `dt stackable` with `data-label`; the actions cell's buttons wrap; the "Turn off" danger stays an outline.
- [ ] **Shifts, Calling hours, Wording, Claude & API, My account:**
  - [ ] `.wrap-narrow` (720) `card pad` sections with h2/h3 `.section-title` serif 20/26.
  - [ ] Fields as §5.12.
  - [ ] At most one jewel per tab, keeping each tab's current primary.
- [ ] **Tokens list:** `.rows` and `.prow`; "revoked" with ■ (§2).
- [ ] **Loading:** `Skeleton kind="list"` at each of the four sites (`kind="card"` for My account).
- [ ] **Keep:** the "Settings" heading, `.tabs`, `.linkbox`, `.linkbox .grow`, `table.dt`, "Too short: at least 12 characters.".

### settings-meta (`screens/settings-meta.tsx`)
- [ ] **Shell:** the same as Settings. The intro meta line is unchanged.
- [ ] **Lights:** `ul[aria-label="Lights"]` rows, each a hairline row with a glyph, the area name and the word (●▲■○ in tone).
- [ ] **Key rows:** keep the `.stack-sm` wrappers. Label, then a password `input`, then Save secondary. "Saved · ends …a9F2" is a meta with ✓. "not checked yet" gets ▲ (§2). Optionally, use the SVG `Glyph` for "✓ checked" and "✕ refused" (the words stay).
- [ ] **Toggles:** Off/On segmented. **`.meta-conn .prow`** rows with the select at `width: auto`.
- [ ] **Loading:** `Skeleton kind="card"`. **No gold** on this screen (tests "one gold: Settings › Meta connection" and "(set up)").
- [ ] **Keep:** every `getByLabel` and button name, `ul[aria-label="Lights"] li`, `.stack-sm`, "Meta 390: no horizontal scroll".

### common and misc (`ui/kit.tsx`, `screens/common.tsx`, `screens/misc.tsx`, `shell/shell.tsx`)
- [ ] **kit:**
  - [ ] `Btn` and `RuledBtn` (§5.11).
  - [ ] `Sheet` (§5.14).
  - [ ] `Toasts` (§5.15).
  - [ ] `StagePill`, `NeedChips`, `DentallyMarks`, `DentallyStatusChip`, `StopPill`, `NextStepText` and `DaysBadge` (§5.10).
  - [ ] `CallingPill` (§5.5).
  - [ ] `Banner` (§5.16).
  - [ ] `Empty` and `LoadError` (§5.18).
  - [ ] `Field` (§5.12).
  - [ ] **new `Skeleton`** (§5.17).
  - [ ] `Initials`: a 28 px disc, outlined for reception and solid charcoal for the owner (unchanged).
- [ ] **common:**
  - [ ] `PersonCardRow` (§6 people).
  - [ ] `LeadCells`, unchanged markup.
  - [ ] **`FlagList`:** `.flag-item` padding 14 px 16 px, glyph plus sentence, actions in a `row-wrap` 10 px below; `gold` is the first item only (unchanged logic).
  - [ ] **`CallbackPicker`:** quick picks as segmented chips; "Loading times…" becomes `Skeleton kind="line"`; Book call-back is the jewel.
  - [ ] **`StopSheet`:** red copy, with `btn-danger-solid` as the confirm (not gold).
  - [ ] **`WhatsAppFlow` and `EmailFlow`:** template bubble preview on well with `--r-md`; "Loading messages…" becomes `Skeleton kind="line"`.
  - [ ] `SentSheet`, `PromptSheet`, `ReasonSheet` and `NotInterestedSheet` use the sheet recipe, each with one primary.
- [ ] **misc:**
  - [ ] **Numbers:**
    - [ ] `.tiles-4`: already equal at 88 px, because `li.tile` is itself the grid item. Keep it that way: never wrap the tiles.
    - [ ] `.num-cols`: stretch (§1.3 b).
    - [ ] `.bar .track` 10 px, `--r-pill`, on `--surface-2` with a `--chrome` fill (never gold, §11.9).
    - [ ] Outcome chips.
    - [ ] My day card: `kv`. While My day loads, show a `Skeleton kind="card"` placeholder so it doesn't pop in.
  - [ ] **Team:** per-person `card pad` with h2 `row-name` and a meta line; the prose lines stay (no restructure); "Yesterday / Today" `.filters` is the track variant.
  - [ ] **Claude & rules:** status card. Rules `.prow` rows with **glyph and word** for locked, on and off (§2).
  - [ ] **House rules page:** `.wrap-narrow` card; numbered `.rules-list` (Inter counters).
- [ ] **shell:**
  - [ ] Rail, top bar, phone header and tab bar (§5.4, §5.5).
  - [ ] More sheet (§5.14).
  - [ ] Search popover; "Looking…" becomes `Skeleton kind="line"`.
  - [ ] Offline and quiet bars.
  - [ ] Every literal `56px` sticky offset becomes `var(--topbar)`.
- [ ] **Not found and owner-only fallbacks:** `Empty` (copy unchanged).

---

## 7. Visual targets

Hold the build against:
- `design-review/2-crm-today-NEW-premium.png` at 1440
- `design-review/3-crm-today-NEW-phone.png` at 390
- the person mock, `direction-a/shots/crm-person-1440x900.png`

Known, intended differences from the mocks:
1. Today has **no "Up next" ledger**. It would need a new API call (§0.1). The Call-backs list carries the ledger look instead.
2. Today shows no "about 2 h 10 min" estimate (that isn't in `/api/today`).
3. ~~There are no gold diamonds or flourishes anywhere: they are cream or ink (§0.2).~~ Superseded 15 Nov: the diamonds and the flourish are gold again (§4.3, `GOLD.md`).
4. The Needs count keeps the circle-alert icon instead of a bell.
5. Outcome tiles get no sub-labels such as "Try again later" (not in the data).
6. There is no paper grain. It costs bytes and paint time; it is optional later as a 128 px PNG asset on the rail only, which is outside the budget.

---

## 8. Budget strategy

**Measured on 15 Nov,** `npm run build` plus exact gzip -9 of `dist/assets` (unchanged hashes `app-DojPYY7e.js` and `style-DcHW9Cpa.css`):

| Part | Raw | Gzip |
|---|---|---|
| JS (`app-*.js`) | 236,872 B | **72,000 B (70.3 KB)** |
| CSS (`style-*.css`) | 42,578 B | **9,152 B (8.9 KB)** |
| **Total vs budget 81,920 B** | | **81,152 B, 768 B of headroom** |
| Fonts (reported, **not** in the budget) | | 69.9 KB, rising to 92.1 KB with this plan |

JS by module, as separate minified gzip. This adds up to more than the bundle because each file compresses on its own; use the figures for proportions:

| Module | Gzip |
|---|---|
| person | 8.8 KB |
| ringnext | 7.9 KB |
| common | 6.7 KB |
| settings | 5.1 KB |
| shell | 5.0 KB |
| details | 4.8 KB |
| preact | 4.5 KB |
| auth | 4.0 KB |
| settings-meta | 3.7 KB |
| kit | 3.3 KB |
| **`sprite.gen.ts`** | **3.0 KB (12.3 KB of raw SVG path strings)** |
| everything else | under 2.5 KB each |

**Where the bytes come from.** Do this first and rebuild before any restyle:

| # | Lever | Saving (measured) | How |
|---|---|---|---|
| 1 | **Move the icon sprite out of the JS** into a hashed static asset | **−3,337 B JS** (bundle measured with an empty `SPRITE`) | `scripts/gen-icons.mjs` writes `src/ui/sprite.svg` and keeps only the `IconName` and `GlyphName` types in `sprite.gen.ts`. `main.tsx` does `import spriteUrl from './ui/sprite.svg'` (a URL, since `assetsInlineLimit: 0`), then `fetch(spriteUrl).then((r) => r.text()).then((t) => document.body.insertAdjacentHTML('afterbegin', t))`. The SVG root keeps `class="sprite"`, so `#i-*` and `#g-*` references and the smoke test's `.sprite` exclusion still work. It lands in `assets/brand/`, gets precached by the generated `sw.js` (which lists every `.svg`), and is allowed by CSP (`connect-src 'self'`). It is cached like the 40 KB logo SVGs. Risk: icons are blank for one round trip on the very first load. Check that the smoke run shows no console errors |
| 2 | Drop 6 unused icons from the generator list: `external-link`, `gauge`, `keyboard`, `pencil`, `phone-off`, `trash-2` (each grep-verified unused) | −315 B (if the sprite stays in JS), otherwise ~300 B off the SVG | Edit the `lucide` array and run `node scripts/gen-icons.mjs` |
| 3 | Delete dead CSS: `.toast-bar`, `.badge-alert`, `.handset-call`, `.as-sheet`, `.st-info-soft`, `.st-missing` (not referenced in `src/`) | ≈ −120 B CSS | Keep `handset-call` in the budget lint's allow-list; it does no harm |
| 4 | **Rewrite discipline for `app.css`** (the restyle itself) | target **net ≤ +1.1 KB CSS** | See the six rules below |
| 5 | JS discipline for the restyle | target **≤ +0.7 KB JS** | One `Skeleton` with string presets (≈ 250 B); the Today markup reuses existing nodes (≈ 200 B); `data-label`s (≈ 80 B); the People phone select (≈ 120 B); glyph additions (≈ 60 B). No new dependencies, endpoints or icons |

Rules for lever 4:
1. One pill base for `.pill`, `.chip`, `.status`, `.badge` and `.claude-badge`.
2. One segmented recipe for `.seg span`, `.filters button`, `.qchip`, `.list-chips a` and phone `.tabs a` (five near-identical blocks today).
3. One row recipe for `.prow`, `.listline`, `.qrow`, `.more-list a/button`, `.search-pop [role=option]` and `.lists-rail a`.
4. Breakpoint differences via the custom properties `--ctl`, `--row`, `--pad` and `--gutter`, set once per breakpoint instead of repeated per component.
5. Merge the four separate `@media (pointer: coarse), (max-width: 899px)` blocks into one.
6. Replace the repeated literals 8, 12 and 999 px, and the `rgba(...)` values, with tokens.

**Expected result:**

| Part | Calculation | Result |
|---|---|---|
| JS | 72,000 − 3,337 + ~700 | ≈ 69.4 KB |
| CSS | 9,152 − 120 + ~1,100 | ≈ 9.9 KB |
| **Total** | | **≈ 79.3 KB of 80 → about 2.3 KB of headroom left** |

- **If lever 1 is vetoed:** the JS comes to about 72,385 B and the CSS must then be **net ≤ +0.4 KB** to fit. That is possible only with an aggressive rewrite. It is not recommended; the next screen would have zero room.
- Don't move Settings › Meta into a lazy chunk again. README W25 measured that it costs 1.3 KB more.
- After the restyle, update the README "Build rules" line with the new JS/CSS/fonts numbers and the fonts list (Inter variable plus Playfair 400 regular and italic).

---

## 9. Verification plan

**Build and suites.** All must pass. Commands:
1. `cd crm/web && npm run build` runs typecheck, Vite, `scripts/budget.mjs` (the 80 KB budget, no `.json` or `.map`, CSP, the gold lint (one fill, accents never a background; was the one-gold lint), the wording lint).
2. `node tests/smoke.mjs` runs against the mock API at 1280 and 390.
3. Start a scratch MariaDB:
   - Under `scratchpad/crm-premium/mariadb/`, run `mariadb-install-db --datadir=…` and then `mysqld_safe --datadir=… --socket=… --port=3307 &`.
   - Create the `kd_test` user and grants as in `api/README.md`.
   - Export `KD_TEST_DB_HOST=127.0.0.1 KD_TEST_DB_PORT=3307 KD_TEST_DB_USER=kd_test KD_TEST_DB_PASS=kd_test_pw` (the names come from `api/tests/lib/Harness.php`).
4. With that database: `node tests/real-api.mjs`, `node ../tests/acceptance.spec.js` and `php ../api/tests/run.php`.
5. `python3 ../tools/package.py`, then `python3 ../tools/verify_upload_zip.py`.
6. **Stop the scratch MariaDB** with `mysqladmin --socket=… shutdown`.

**Diagnostics.** Rerun the scratch scripts against the new `dist/`:
- `scratchpad/crm-premium/diag.mjs` covers overflow, inner scrollers, targets, uneven boxes, cramped tables, truncation and loading. The acceptance bar:
  - zero page overflow
  - zero inner sideways scrollers at 390
  - zero targets under 44 px apart from inline text links
- `probe3.mjs` checks cell and card spill. Expect zero.
- `probe5.mjs` checks uneven same-row boxes. Expect only the Board's content-driven cards.
- Then compare screenshots to §7.

**New tests (optional, strengthening only):**
- smoke at 390: no inner scroller on People, Messages and Settings
- Overview: four `.tile` heights equal at 1280
- People at 1280: no `td > *` wider than its cell

---

## 10. Implementation order

1. **Budget levers 1 to 3**, then rebuild and run the smoke test. The icons must render and the gold and target checks must still pass.
2. **`tokens.css`:** the light and dark values from §4 and the new tokens. Swap the fonts (§5.1).
3. **`app.css` primitives:** base type, buttons, inputs, pills, cards, rows, ledger, tables, sheets, toasts, banners, segmented controls, skeleton and empty. Keep every selector in §0.7.
4. **Shell:** rail, top bar, phone header and tab bar. Replace the `--topbar` literals.
5. **`kit.tsx`:** `Skeleton`, the `Empty` watermark size, and the glyphs in pills (§2). Then replace the 24 loading sites and the 4 plain empties.
6. **Screen JSX:**
   - `today.tsx`: the Ring next card, the side column, the greeting, the ledger class
   - `people.tsx`: the phone select
   - `audit.tsx` and `settings.tsx`: `stackable` and `data-label`, plus the Audit skeleton
   - `followups.tsx`: ledger and `.empty-line`
   - `misc.tsx`, `messages.tsx`, `board.tsx`, `overview.tsx`, `ringnext.tsx`, `settings.tsx` and `settings-meta.tsx`: the glyph additions
   - `person.tsx`: `.empty-line`
7. **Screen CSS** in the order of §6. Check each against the mocks at 1440, 1280, 1024 and 390, in light theme and in dark (preview).
8. **The full §9 run,** then update the docs:
   - **DESIGN.md §11.3:** Playfair 400 for headings, plus the "never numbers, tables, buttons, call screen" rule.
   - **DESIGN.md §11.4:** radius 6/10/14; the shadow list; static skeletons are allowed, with no shimmer.
   - **web/README:** the budget and fonts line, and a new decision W26 "Paper & Jewel restyle".
