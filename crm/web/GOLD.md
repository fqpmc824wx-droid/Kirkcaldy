# Gold accents: implementation recipe (`crm/web`)

**Status:** **built 15 Nov 2026** (README W29) from this recipe, on top of "Paper & Jewel" (`cdd3d74`, `web/PREMIUM.md`), then **reviewed and fixed the same day** (README W30, block below the list). Now: build 79.7 KB; smoke 161, real-api 42, acceptance 236, PHP 165, zip check 80. What the first build added beyond the recipe:
- `golds()` also lists the light `--gold-hi`/`--gold-lo` and the dark hover, press and lo shades (stricter).
- The lint also rejects an accent token copied into another custom property (`.x { --c: var(--gold-line) }`), so an accent cannot reach a background by alias.
- Three more smoke checks (148, not 145): the current phone Messages tab pill carries the gold diamond; in dark the bottom-tab marker is the lighter gold; one gold fill on Today 390 in dark.

**Review fix pass, 15 Nov (README W30).** Three reviews (owner's eye, accessibility, regression) checked the build. What changed from the recipe below; where a later section disagrees, this block wins and the shipped values are in `tokens.css` / `app.css`:
- **Big numerals use a new token, `--gold-num`** (light **#9B7629**, dark #D3B06A): the tile numbers (24–34 px) and the 52 px Ring next count. #806228 read olive-bronze next to the light-gold lines; #9B7629 reads as gold. All of these are large text (24 px and up), so 3:1 is AA: 3.75 paper, 4.01 vellum, 3.43 the desktop hover well; dark 8.56 / 7.60 / 6.77. `--gold-ink` #806228 stays for small gold text (the phone "4 to ring", Overview's Queue number, now gold too: 5.45 on vellum) and for the 2–3 px state markers (#9B7629 is only 2.99 against `--line`). A tile with no data shows its `–` in `--ink-3`, never as a gold key figure.
- **Dark `--gold-line` is the light value, #B8964F** (6.31 paper, 5.61 vellum): #9C7D3E looked khaki beside the bright numerals. One hairline gold in both themes.
- **Touch 1:** the logo's own "DENTAL & IMPLANT CLINIC" line is about 5 px tall at 1x, so the practice name is also set as live gold text under the logo: "Dental & Implant Clinic", Playfair 15 px, `--gold-on-chrome` (5.09 / 7.82), `aria-hidden` (the logo's alt already names the clinic). It and "◆ TEAM" hide below **780 px** tall (measured: the owner's rail fits from 780 px; "TEAM" padding trimmed to 8/16 px). The folded 64 px rail (900–1279 px wide, and call mode) shows the gold KD monogram only: there is no room for words.
- **Touch 3:** the rail edge is **2 px** (1 px of #C3A363 read as a pale seam on the cream, 2.15:1).
- **Touch 6:** the phone bottom-tab marker is **3 × 28 px**. On a page reached through More (Messages, Board, Numbers, What to say, House rules, My account; for the owner also People, Follow-ups, Claude, Settings, Audit), the **More tab carries the marker** and weight 600 (`.tab.in-more`), and the More sheet marks that page (`aria-current="page"`, the well highlight, weight 600 and a 2 px `--gold-ink` bar: 5.59 on the sheet, 4.66 on the well). The current phone tab pill gets a **2 px gold ring** (`--gold-on-chrome`) and weight 600 instead of the diamond: the dark pill was 1.07:1 against the paper (the ring is 7.34), and ◆ is Claude's glyph. In forced colours the 2 px border and the weight still mark it.
- **Desktop tabs in forced colours:** a `transparent` border turns LinkText there, so all five tabs showed an underline. The other tabs now have no border at all (2 px of padding keeps the line-up); only the current tab has one.
- **The ■** on alert counts and errors is drawn with a 4 px border, like the diamonds: forced colours erased the background one.
- **Kept on purpose:** the heading diamond stays solid. It is part of the line flourish, and Claude's ◆ is always slate and always beside the word "Claude".
- **Tests:** smoke 148 → 161. Accent checks on pseudo-elements also require them to be drawn (`content` set, not `display: none`), so removing `content: ''` now fails 15 checks (mutation run). Big numerals use the WCAG large-text rule (computed 24 px or more and 3:1 or more); small gold text keeps 4.5:1. The dark one-gold check scrolls to the top and must find Start ringing. `golds()` drops #9C7D3E and adds #9B7629. The lint knows `--gold-num` as an accent. Budget 79.7 KB (81,652 B, 268 B left).
- **PHP suite:** its virtual clock now starts at a fixed instant (`api/tests/test_20_auth.php`, Sun 15 Nov 12:00 UTC; the installer's wall-clock TOTP step is forgotten first), so the dated Monday tests no longer fail after 15:23 UTC on 15 Nov. 165 passed.

**The request (Hamza, verbatim):** "I want gold in there."

**What changes:**
- Until now gold could only be the fill of the one main action on a screen (DESIGN §11.1, PREMIUM §0.2). That was our own rule, and the owner has overruled it.
- The **fill** part stays: one solid, polished gold button per screen, still the most obvious thing to press.
- What is new are **gold accents**: lines, markers and numerals. They are never a background.

**Prototyped and checked.** The whole recipe was applied to a scratch copy of `web/` (never the repo):
- `npm run build` passes, including the new lint, at 79.6 KB.
- `node tests/smoke.mjs` gives 145 passed, 0 failed.
- The same new smoke file against today's `dist/` fails exactly the 15 gold-presence checks, so they test something real.
- Exact diff, patch script and before/after shots: §12.

> **In one sentence:** the logo, a line down the rail edge, the current-page and current-tab markers, a hairline and diamond under every page heading, a fine border on the Ring next card and the person card, and the key numbers are gold. The one main button stays the only gold **fill**.

---

## 1. The new rule

1. **One gold fill per screen (unchanged).**
   - It is the main action only: `.btn-primary`, `.ring-next-card` (its Start ringing), `.handset-call`.
   - The computed `background-color` stays `--gold`. `golds()` still allows at most one per screen. It now also scans `::before` and `::after` and the accent colours, so it is stricter than before.
2. **Gold accents (new).** These are the only places gold appears besides the fill:

   | # | Accent | Where |
   |---|---|---|
   | 1 | Logo and "◆ TEAM" | rail |
   | 2 | 1 px line with a 6 px diamond | under every page heading |
   | 3 | 1 px line down the rail edge, and a 2 px marker on the current page | rail |
   | 4 | Key numbers | Today, Overview and Numbers tiles; the Ring next count |
   | 5 | 1 px border | Ring next card, person card |
   | 6 | Current-tab marker: a 2 px bar on the phone bottom tabs, a 2 px underline on desktop tabs, a gold diamond on the phone tab pill | tabs |

3. **Accents are never a background.**
   - They are drawn with `color`, `border-*`, `border-image` or an `inset` line, never with `background*`. The lint enforces this (§8).
   - Diamonds are drawn with a border on an empty box, not with `background: currentColor`.
4. **Red and green stay only for warnings and "done".**
   - An alert count keeps `--bad` plus its ■ (`.tile .n.alert` outranks the gold numeral).
   - Status pills, the calling pill, charts, links and chips get **no gold**.
5. **Unchanged:**
   - Every state still shows a glyph and a word. The current page and tab are also shown by the highlight fill or weight and by `aria-current`; the gold marker is extra.
   - The focus outline (2 px `--ink`, global `:focus-visible`) is unchanged and never covered.
   - No new fonts, images, dependencies or CDNs, and no inline style or script.

---

## 2. Tokens

There are three new tokens. Names matter: the lint (§8) and the smoke test (§7) key on them.

| Token | Light | Dark | Use | Why this value |
|---|---|---|---|---|
| `--gold-ink` | **#806228** | **#D3B06A** | Gold **text** (numerals) and **state markers** on paper and vellum (current tab bar, desktop tab underline) | Brand #8A6A2C is only 4.12:1 on the well (`--surface-2`, the tile hover). #806228 is 4.5:1 or more on all three light surfaces and looks the same: 1.13:1 against #8A6A2C. Dark is the existing `--gold-hi` value |
| `--gold-line` | **#B8964F** | **#9C7D3E** | **Decorative** hairlines, the heading diamond, card borders | The classic light gold of the Direction A mock ("gold-light"). At 1 px it clearly reads as gold on cream. DESIGN §11.2 already bans it for text, and it is never text here |
| `--gold-on-chrome` | **#C3A363** | (same, not redefined) | Gold **on the charcoal**: "TEAM", the rail edge, the rail current marker, the phone pill diamond | The exact logo gold (`logo-horizontal.svg` fills `#C3A363`), so the brand line matches the logo. 5.09:1 on `--chrome` |

The fill tokens are unchanged: `--gold`, `--gold-hi`, `--gold-lo`, `--gold-hover`, `--gold-press`, `--on-gold`, and `--shadow-jewel` (treated as a fill by the lint).

**`src/styles/tokens.css`**, three edits:

```css
/* :root, after "--gold-hi: #917130; --gold-lo: #7A5D26;" */
  /* gold accents (web/GOLD.md): numerals and state markers, hairlines, gold on the charcoal. Never a fill. */
  --gold-ink: #806228; --gold-line: #B8964F; --gold-on-chrome: #C3A363;

/* BOTH dark blocks (media query and [data-theme="dark"]): extend the --gold-hi line */
    --gold-hi: #D3B06A; --gold-lo: #B8934C; --gold-ink: #D3B06A; --gold-line: #9C7D3E;
```

---

## 3. Contrast (WCAG 2.x, computed; script at `scratchpad/crm-gold/design/contrast.cjs`)

Surfaces:

| Surface | Light | Dark |
|---|---|---|
| paper `--bg` | #F6F2EA | #16191C |
| vellum `--surface` (cards and the tab bar) | #FCFAF5 | #1F2427 |
| well `--surface-2` (tile hover) | #EFE8DA | #272D31 |
| hairline `--line` | #E3D9C7 | #343B40 |
| `--chrome` | #30363B | #0F1214 |
| `--chrome-active` over chrome | #3F4448 | #212324 |

| Pair | Light | Dark | Needs | Result |
|---|---|---|---|---|
| `--gold-ink` text on paper (Today figures strip) | **5.09** | **8.56** | 4.5 | pass (also passes as small text) |
| `--gold-ink` text on vellum (Overview and Numbers tiles, Ring next count, phone eyebrow "4") | **5.45** | **7.60** | 4.5 | pass |
| `--gold-ink` text on well (tile hover) | **4.66** | **6.77** | 4.5 | pass |
| `--gold-ink` 2 px bottom-tab marker on the vellum tab bar | **5.45** | **7.60** | 3 (state) | pass |
| `--gold-ink` 2 px desktop tab underline on paper / against the `--line` base | **5.09 / 4.06** | **8.56 / 5.52** | 3 (state) | pass |
| `--gold-on-chrome` "TEAM" text (10.5 px caps) on chrome | **5.09** | **7.82** | 4.5 | pass |
| `--gold-on-chrome` rail current marker against chrome-active / chrome | **4.10 / 5.09** | **6.57 / 7.82** | 3 (state) | pass |
| `--gold-on-chrome` phone tab-pill diamond on the charcoal pill | **5.09** | **7.82** | 3 (state) | pass |
| `--gold-on-chrome` rail edge line against chrome / against paper (outer side) | **5.09 / 2.15** | **7.82 / 7.34** | decorative | reads as gold on both sides |
| `--gold-line` heading line and diamond on paper / inside the vellum person card | **2.50 / 2.68** | **4.55 / 4.04** | decorative | reads as gold |
| `--gold-line` card borders (Ring next, person) against the vellum card / the paper page | **2.68 / 2.50** | **4.04 / 4.55** | decorative (the card is identified by its content) | reads as gold |
| Logo #C3A363 on chrome (unchanged asset) | **5.09** | **7.82** | 3 (graphic) | pass |
| The jewel: white on `--gold` / #1A1508 on dark `--gold` (unchanged) | **5.03** | **7.75** | 4.5 | pass |
| Phone pill label `--on-chrome` on `--chrome` (unchanged) | **10.58** | 15.3 | 4.5 | pass |

The smoke test re-measures the gold numerals and "TEAM" in the real page at run time, in light and dark (§7).

---

## 4. The seven touches

### 4.1 Logo and the practice name in the rail

**The logo:** checked, and it is already gold.
- `src/assets/brand/logo-horizontal.svg` (the rail logo, `img.logo` in `shell/shell.tsx` `Rail`) is `<g fill="#C3A363">`.
- So is `logo-icon.svg` (the folded rail and the phone header).
- The practice name ("KIRKCALDY" and "DENTAL & IMPLANT CLINIC") is outlined inside that artwork, so it is gold too.
- **No image change and no new bytes.** There is no need for `logo-stacked-deepgold.svg` (#8E6B2E, made for cream; 2.50:1 on charcoal), so it is not used.

**What is made gold:** the brand line under the logo, `div.product` ("Team") and its diamond.

```css
/* inside @media (min-width: 900px), existing rules edited */
.rail .product { …unchanged…; color: var(--gold-on-chrome); …unchanged… }   /* was var(--on-chrome-2) */
.rail .product::before { content: ''; border: 2px solid; transform: rotate(45deg); }   /* 4 px diamond in currentColor (gold); was a background fill */
```

**Keep it visible on a 1280 × 800 laptop.**
- Today, the short-window block `@media (min-width: 900px) and (max-height: 880px)` hides `.rail .product`. The owner would never see the gold line.
- Measured on the owner's rail, which is the longest:

  | Window | Spare height without TEAM | TEAM (51 px) fits? |
  |---|---|---|
  | 1280 × 800 | 108 px | yes, 57 px left |
  | 1280 × 720 | 28 px | no |

- So hide it only below 760 px tall:

```css
/* remove from the max-height: 880px block:  .rail .product { display: none; } */
@media (min-width: 900px) and (max-height: 759px) { .rail .product { display: none; } }   /* new, right after that block */
```

**Leave as is:**
- The folded rail (call mode, 64 px) still hides `.product` (`.app-main:not(.wide) .rail .product` is in the existing hide list).
- The phone header keeps its gold `logo-icon` and a cream title (no change).

### 4.2 Thin gold line and diamond under page headings

**Which headings** (real markup):
- `h1.page-title`: Audit, Board, Follow-ups, Messages and What to say, Numbers, Team, Claude & rules, House rules, People, Settings.
- `h1.display`: the Today greeting and the Overview date.
- `h1.person-name`: the person page.

**Which are left out, on purpose:**
- the sign-in `h1` (no class)
- the call screen's eyebrow `h1`s
- `h2.display`: empty states and "Ringing paused"

**The look:** a 6 px gold diamond on the left, then a 1 px gold line, 144 px long, solid for its first half and then fading out, 14 px under the heading.
- This is the Direction A mock's flourish, which the owner already saw on 15 Nov.

```css
/* type-scale section, after ".person-head .person-name > .muted { … }" */
h1:is(.page-title, .display, .person-name) { position: relative; padding-bottom: 14px; }
h1:is(.page-title, .display, .person-name)::before, h1:is(.page-title, .display, .person-name)::after { content: ''; position: absolute; left: 1px; bottom: -2.5px; border: 3px solid var(--gold-line); transform: rotate(45deg); }
h1:is(.page-title, .display, .person-name)::after { left: 14px; bottom: 0; width: 144px; border-width: 1px 0 0; border-image: linear-gradient(90deg, var(--gold-line) 50%, transparent) 1; transform: none; }
```

**Geometry:**
- The diamond is a 6 × 6 box (border only), rotated: its centre sits on the line's centre and its left tip sits at x = 0.
- The line starts 6 px after the diamond.

**Why it is safe:**
- `border-image` is not a background, so the lint allows it.
- `:is()` is safe because `app.css` already relies on `:has()`, which needs newer browsers.
- The pseudo-elements have empty `content`, so heading accessible names don't change: smoke's `getByRole('heading', { name: 'People' })` passes.

**Replaces Today's grey greeting rule:**
- delete `.greet-rule { … }` from `app.css`
- delete the `hr` in `today.tsx` (§5)

### 4.3 Rail: gold edge line and gold current-page marker

**Edge:** a 1 px gold line down the whole rail, in both the 232 px and 64 px rails.

```css
.rail { …; border-right: 1px solid var(--gold-on-chrome); }   /* was var(--chrome-line) */
```

**Current page:**
- The cream 5 px diamond at `left: -7px` is replaced by a **2 px gold bar** inside the highlighted item's left edge: 20 px tall (10 px inset top and bottom), on the existing `--chrome-active` fill.
- It also shows in the **folded** rail (call mode). Before, the diamond was hidden there for lack of room.

```css
/* outside the media query: the old shared ".tab[aria-current], .rail a[aria-current]::before" rule is split (§4.6 has the tab half) */
/* inside @media (min-width: 900px), replacing ".rail a[aria-current="page"]::before { top: …; left: -7px; }" */
.rail a[aria-current="page"]::before { content: ''; position: absolute; inset: 10px auto 10px 0; border-left: 2px solid var(--gold-on-chrome); }
/* folded-rail hide list: drop ".app-main:not(.wide) .rail a::before" (the list now ends ".app-main:not(.wide) .rail .hb-text{ display: none; }") */
```

**Non-colour cues** for the current page stay as they are: the highlight fill, the cream text and `aria-current="page"`.

### 4.4 Key numbers in gold

**Which numbers:**
- every tile numeral `.tile .n`:
  - Today `.tiles.today` (2 call-backs today, 2 family to get, …)
  - Overview `.tiles.four` (3 sign-ups, 81 %, 52 min)
  - Numbers `.tiles-4`
- the Ring next count, `.ring-next-card .tnum`:
  - the big 52 px "4" (`.rn-n.tnum`) on the desktop
  - the "4" inside "RING NEXT · 4 TO RING" on the phone

**Type:** stays Inter 400, tabular. DESIGN §11.3 says numbers are never serif, and Inter matches the current tile design.

```css
/* tiles section: insert right before ".tile .n.alert { color: var(--bad); }" */
.tile .n, .ring-next-card .tnum { color: var(--gold-ink); }
```

**Alert numbers stay red:** `.tile .n.alert` (specificity 0,3,0) still wins over 0,2,0, so an action count above 0 stays `--bad` with its ■.

**Not gold:**
- the Overview Queue line ("4 to ring · ≈ 3h 10m", a sentence)
- Lists and My day counts (rows, not tiles)
- rail counts
- chart bars (§11.9: never gold)

### 4.5 Fine gold border on the Ring next card and the person card

**Ring next card:** `a.ring-next-card` on Today keeps its vellum and `--shadow-lift`; its 1 px hairline turns gold.

```css
.ring-next-card { box-shadow: var(--shadow-lift); border-color: var(--gold-line); }
```

- **Closed or empty state:** `.ring-next-panel` (calls closed, nobody to ring) keeps the neutral `--line` border, so a closed state never looks live.
- **Inner divider:** the desktop `.rn-desk .rn-count` divider stays `--line`. One gold frame is enough; a gold inlay was tried and was too busy.
- **Under a sheet:** the border stays when the page is `[inert]`. Only the fill steps aside, which the existing rule already does.

**Person card:**
- `header.person-header` (person page) changes from "a hairline under the header" to a vellum card with a 1 px gold border.
- It holds the name with its heading rule, the actions (desktop), the stage pill, Next and Claude will.

```css
.person-header { padding: 16px var(--pad) 18px; background: var(--surface); border: 1px solid var(--gold-line); border-radius: var(--r-lg); box-shadow: var(--shadow-card); margin-bottom: 12px; }
/* was: padding-bottom: 20px; border-bottom: 1px solid var(--line); margin-bottom: 12px; */
```

- **Shadow:** `--shadow-card`, not lift. PREMIUM §5.3 keeps lift for the Ring next card, auth and toasts.
- **Back link:** "‹ People" moves out of the card, just above it (§5), so the card starts with the name.
- **Stopped person:** the gold border stays. It is the person's card, not an action, and the solid red STOP banner under it is still the loudest thing on the page. The fill test "Stop: no gold fill on the page" still passes.

### 4.6 Gold marker on the current tab

**Phone bottom tab bar** (`nav.tabbar > a.tab[aria-current="page"]`):
- The 5 px ink diamond is replaced by a **2 px × 24 px gold bar on the bar's top edge**, centred over the icon.
- It sits over the tab bar's top hairline, like an indicator.
- The label stays ink at weight 600, so the cue is not colour alone.
- The Ring next disc's own current state stays hidden (the existing `.tab:has(.tab-disc)[aria-current]::before { display: none }`).

```css
.tab[aria-current="page"]::before { content: ''; position: absolute; top: -1px; left: calc(50% - 12px); width: 24px; border-top: 2px solid var(--gold-ink); }
```

**Desktop in-page tabs** (`nav.tabs a[aria-current="page"]`, from 900 px: Messages, Settings): the 2 px ink underline turns gold, and the label stays ink.

```css
/* inside the existing "@media (min-width: 900px)" tabs block */
.tabs a[aria-current="page"] { color: var(--ink); border-bottom-color: var(--gold-ink); }
```

**Phone in-page tabs (pills):**
- The current pill stays charcoal with a cream label. That is the shared segmented recipe, and the fill alone is 10.6:1 against paper.
- It gains a **5 px gold diamond before the label**.
- **Must** live in the existing `@media (max-width: 899px)` block (the "phone touch targets" one). A global rule plus a desktop `content: none` does **not** work: `.tabs a::before` (0,1,2) loses to `.tabs a[aria-current="page"]::before` (0,2,2). The prototype hit exactly this bug.

```css
/* inside "@media (max-width: 899px) { … }" after ".section-head a { justify-content: flex-end; }" */
.tabs a[aria-current="page"]::before { content: ''; border: 2.5px solid var(--gold-on-chrome); transform: rotate(45deg); }
```

**Not tabs, so they stay charcoal:**
- `.seg` segmented controls
- `.qchip`
- People `.list-chips`
- Person history `.filters`

### 4.7 The main button stays the solid, polished gold

**No change** to `.btn-primary` and `.ring-next-card .rn-cta`:
- `background: var(--gold) linear-gradient(…hi…lo)`
- `--shadow-jewel`
- the `[inert]` neutral rule

It is still the only gold **fill** on each screen.

**Why the hierarchy holds:**
- Every accent is a 1 to 2 px line, a ≤ 6 px diamond, or text.
- The numerals use `--gold-ink`, a slightly deeper gold than the button, on cream.
- So the button remains the one solid gold shape and the most obvious thing to press. Compare `scratchpad/crm-gold/design/compare/*.png`.

---

## 5. JSX changes (two, both tiny)

`src/screens/today.tsx`: delete the grey greeting rule (the heading's gold rule replaces it):

```diff
           <div class="between row-wrap"><CallingPill calling={d.calling} />{desktop ? updated : null}</div>
-          {desktop ? <hr class="greet-rule" /> : null}
         </header>
```

`src/screens/person.tsx`: move the back link out of the card, just above it:

```diff
     <header class="stack-sm person-header">
-      {desktop ? <a class="backlink" href={href('/people')}><Icon name="chevron-left" size={16} />People</a> : null}
       <div class="person-head">
 …
     <div class="stack">
+      {desktop ? <a class="backlink" href={href('/people')}><Icon name="chevron-left" size={16} />People</a> : null}
       {header}
```

**Checked against the other suites:** no test references `greet-rule`, `.backlink`, `.person-header` or `.product`.
- Grepped `tests/smoke.mjs`, `tests/real-api.mjs` and `../tests/acceptance.spec.js`.
- None of them checks gold at all, except smoke.

---

## 6. What stays exactly as it is

- **Every selector and text anchor in PREMIUM §0.7:** `.ring-next-card`, `.tiles`, `.tabbar`, `.tab-disc`, `.rail` (64 px in call mode), `.tabs`, `#ny-h + .tnum`, "Ring next ·", "Monday 16 November", "Call-backs today", and the rest.
  - The h1 pseudo-elements add no text.
  - The rail marker keeps the rail at 64 px.
- **Touch targets:** 48 px or more on the phone (smoke "touch targets ≥ 48px on Today" passes).
- **No horizontal scroll, and no hidden sideways strips** at 390 px (smoke passes).
- **The focus outline:** the smoke checks on Sign in and the Ring next card pass.
- **The app.css header comment** (line 2) is updated to state the new rule. Done in the diff:

  ```css
     Gold FILL (--gold, -hi, -lo, -hover, -press, --shadow-jewel) only in .btn-primary, .ring-next-card, .handset-call;
     the accents --gold-ink, --gold-line, --gold-on-chrome anywhere but a background (lint: scripts/budget.mjs; GOLD.md).
  ```

---

## 7. Smoke test changes (`tests/smoke.mjs`): 125 → 145 checks (148 as built, see Status)

No assertion is weakened.
- `golds()` gets **stricter**: it also scans `::before` and `::after`, and it also counts the accent colours used as a background.
- Two check **names** change to say "fill"; their assertions stay as they are:
  - "phone: no gold in the tab bar" becomes "phone: no gold fill in the tab bar"
  - "Stop: no gold on the page" becomes "Stop: no gold fill on the page"

**1. Replace the top of `golds()`:**

```js
/** Visible elements whose background (own, ::before or ::after) is a gold: a fill shade or an accent value.
 *  §11.1 / GOLD.md: at most one per screen, and it is the main action (accents are lines, markers, numerals). */
const golds = (page) => page.evaluate(() => {
  const g = new Set(['rgb(138, 106, 44)', 'rgb(118, 90, 36)', 'rgb(96, 73, 32)', 'rgb(201, 164, 92)',
    'rgb(128, 98, 40)', 'rgb(184, 150, 79)', 'rgb(195, 163, 99)', 'rgb(211, 176, 106)', 'rgb(156, 125, 62)']);
  return [...document.querySelectorAll('body *')].filter((e) => {
    const s = getComputedStyle(e);
    if (s.visibility === 'hidden' || ![s, getComputedStyle(e, '::before'), getComputedStyle(e, '::after')].some((x) => g.has(x.backgroundColor))) return false;
    // …rest unchanged (bounding box in the viewport, map to text)
```

**2. Helpers, inserted before `const shot = …`:**

```js
// Gold accents (GOLD.md), as computed rgb(): [light, dark]. The on-chrome gold is the same in both themes.
const GOLD = { ink: ['rgb(128, 98, 40)', 'rgb(211, 176, 106)'], line: ['rgb(184, 150, 79)', 'rgb(156, 125, 62)'], chrome: ['rgb(195, 163, 99)'] };
const isGold = (kind, c) => GOLD[kind].includes(c);
/** Chosen computed properties of the first match, or of its ::before / ::after. */
const css = (page, sel, props, pseudo = null) => page.evaluate(([s, p, ps]) => {
  const e = document.querySelector(s); if (!e) return {};
  const c = getComputedStyle(e, ps); return Object.fromEntries(p.map((k) => [k, c[k]]));
}, [sel, props, pseudo]);
/** WCAG contrast of an element's text against the first opaque background behind it. */
const goldContrast = (page, sel) => page.evaluate((s) => {
  const e = document.querySelector(s); if (!e) return 0;
  const rgb = (c) => c.match(/[\d.]+/g).map(Number);
  const lum = (c) => rgb(c).slice(0, 3).map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }).reduce((a, v, i) => a + v * [0.2126, 0.7152, 0.0722][i], 0);
  let b = e; while (b.parentElement && rgb(getComputedStyle(b).backgroundColor)[3] === 0) b = b.parentElement;
  const x = lum(getComputedStyle(e).color), y = lum(getComputedStyle(b).backgroundColor);
  return +((Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05)).toFixed(2);
}, sel);
```

**3. New checks (20), placed right after the named existing line:**

| After | New checks |
|---|---|
| `await oneGold(page, 'Today 1280');` (A, reception 1280) | rail current marker is 2 px `--gold-on-chrome`; rail edge is gold; "Team" is gold and displayed; the big "to ring" number is `--gold-ink`; Today tile numbers are `--gold-ink`; the Ring next card border is 1 px `--gold-line`; the heading has the gold line (border-image) and the rotated gold diamond; **gold text ≥ 4.5:1** for `.ring-next-card .rn-n`, `.tiles.today .n:not(.alert)` and `.rail .product` (3 checks) |
| `await shot(page, '08-person-1280');` | the person card border is 1 px `--gold-line` |
| the "Overview: the only gold is the top Needs you action" check (B, owner 1280 × 800) | Overview KPI numbers are `--gold-ink`; Overview number ≥ 4.5:1; the Overview heading diamond is gold; **the owner rail at 1280 × 800 shows "Team" and `scrollHeight <= clientHeight`** |
| `await oneGold(page, 'Settings › Meta connection (set up)');` | the current Settings tab has a 2 px `--gold-ink` underline |
| the "Settings 390: the tabs wrap, no sideways strip" check | the current phone tab pill carries a rotated `--gold-on-chrome` diamond |
| "phone: no gold fill in the tab bar" (C, 390) | the current bottom tab has a 2 px `--gold-ink` marker |
| `await shot(page, '31-today-dark-390');` | dark: tile numbers are the dark `--gold-ink` (`rgb(211, 176, 106)`); dark tile number ≥ 4.5:1 (measured 8.56) |

The exact code for all 20 is in `scratchpad/crm-gold/design/gold.diff` (the `tests/smoke.mjs` hunks). The first block reads:

```js
    // Gold accents (GOLD.md): every promised touch is there and gold; gold text stays readable.
    const railMark = await css(page, '.rail a[aria-current="page"]', ['borderLeftColor', 'borderLeftWidth'], '::before');
    check('gold: the current page in the side menu has a 2px gold marker', isGold('chrome', railMark.borderLeftColor) && railMark.borderLeftWidth === '2px', JSON.stringify(railMark));
    check('gold: a gold line runs down the side menu edge', isGold('chrome', (await css(page, '.rail', ['borderRightColor'])).borderRightColor));
    const brand = await css(page, '.rail .product', ['color', 'display']);
    check('gold: "Team" under the gold logo is gold', isGold('chrome', brand.color) && brand.display !== 'none', JSON.stringify(brand));
    check('gold: the big "to ring" number is gold', isGold('ink', (await css(page, '.ring-next-card .rn-n', ['color'])).color));
    check("gold: Today's tile numbers are gold", isGold('ink', (await css(page, '.tiles.today .n:not(.alert)', ['color'])).color));
    const rnBorder = await css(page, '.ring-next-card', ['borderTopColor', 'borderTopWidth']);
    check('gold: the Ring next card has a fine gold border', isGold('line', rnBorder.borderTopColor) && rnBorder.borderTopWidth === '1px', JSON.stringify(rnBorder));
    const hRule = await css(page, 'h1.display', ['borderImageSource'], '::after'), hDia = await css(page, 'h1.display', ['borderTopColor', 'transform'], '::before');
    check('gold: a gold line with a gold diamond under the page heading', (hRule.borderImageSource || '').includes(GOLD.line[0]) && isGold('line', hDia.borderTopColor) && hDia.transform !== 'none', `${hRule.borderImageSource} ${hDia.borderTopColor}`);
    for (const s of ['.ring-next-card .rn-n', '.tiles.today .n:not(.alert)', '.rail .product']) { const r = await goldContrast(page, s); check(`gold text readable (4.5:1 or more): ${s}`, r >= 4.5, `${r}:1`); }
```

**Proven:**
- Against the prototype build: 145 passed, 0 failed.
- Against the current pre-gold `dist/`: 130 passed and 15 failed. The failures are exactly the presence checks; the contrast checks pass on both builds, as they should.

---

## 8. Lint change (`scripts/budget.mjs`)

**Rules:**

| | Rule |
|---|---|
| (a) | **Fill tokens** may appear only in rules whose every selector contains `.btn-primary`, `.ring-next-card` or `.handset-call`. The fill tokens are `var(--gold)`, `var(--gold-hi)`, `var(--gold-lo)`, `var(--gold-hover)`, `var(--gold-press)` and `var(--shadow-jewel)`. `--shadow-jewel` was not linted before |
| (b) | **Accent tokens** may be used in any rule, but never in a `background`, `background-color` or `background-image` declaration. The accent tokens are `var(--gold-ink)`, `var(--gold-line)` and `var(--gold-on-chrome)` |
| (c) | **Any other `--gold-*` token** fails as unknown, so nobody slips in `--gold-pale` as a fill |
| | The existing "no `var(--gold` in any TS/TSX file" check is unchanged |

The header comment bullet becomes:

```js
// - a gold FILL token (--gold, -hi, -lo, -hover, -press, --shadow-jewel) is used outside .btn-primary, .ring-next-card,
//   .handset-call; a gold ACCENT token (--gold-ink, -line, -on-chrome) is used as a background; any other --gold-* token
//   (DESIGN.md §11.1 "one gold fill, fine gold accents"; web/GOLD.md)
```

Replace the whole `// Gold lint over the source CSS.` loop with:

```js
// Gold lint over the source CSS (GOLD.md §8). (a) Fill tokens only in rules whose every selector is a main action.
// (b) Accent tokens anywhere except background / background-color / background-image. (c) No other --gold-* token.
const FILL = /var\(--(?:gold(?:-hi|-lo|-hover|-press)?|shadow-jewel)\s*[,)]/;
const ACCENT = /var\(--gold-(?:ink|line|on-chrome)\s*[,)]/;
for (const f of walk(join(root, 'src/styles'))) {
  const text = readFileSync(f, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
  const re = /([^{}]+)\{([^{}]*)\}/g;
  let m;
  while ((m = re.exec(text))) {
    const sel = m[1].trim(), where = `"${sel}" in ${relative(root, f)}`;
    for (const t of m[2].match(/var\(--gold[\w-]*/g) || []) if (!/^var\(--gold(-hi|-lo|-hover|-press|-ink|-line|-on-chrome)?$/.test(t)) fail.push(`unknown gold token ${t.slice(4)}: ${where}`);
    if (FILL.test(m[2]) && !sel.split(',').every((s) => /\.(btn-primary|ring-next-card|handset-call)\b/.test(s))) fail.push(`gold fill outside the main-action selectors: ${where}`);
    for (const d of m[2].split(';')) if (/^\s*background(-color|-image)?\s*:/.test(d) && ACCENT.test(d)) fail.push(`gold accent used as a background (${d.trim()}): ${where}`);
  }
}
```

Success line: `checks ok: budget, no .json/.map, no inline script/style, gold lint (one fill, accents never a background), wording lint`.

**Negative tests** (each line appended to `app.css` in the prototype, then `node scripts/budget.mjs`):

| Appended rule | Result |
|---|---|
| `.tile .n { background: var(--gold-ink); }` | FAIL: accent used as a background |
| `.x { background-color: var(--gold-line); }` | FAIL: accent used as a background |
| `.x { background-image: linear-gradient(var(--gold-on-chrome), transparent); }` | FAIL: accent used as a background |
| `.x { background: var(--surface) linear-gradient(var(--gold-line), transparent); }` | FAIL: accent used as a background |
| `.tab { color: var(--gold); }` | FAIL: fill outside main action |
| `.x { box-shadow: var(--shadow-jewel); }` | FAIL: fill outside main action |
| `.btn-primary, .x { background: var(--gold-hover); }` | FAIL: fill outside main action |
| `.x { color: var(--gold-pale); }` | FAIL: unknown gold token |
| `.x { border-color: var(--gold-line); color: var(--gold-ink); box-shadow: inset 2px 0 0 var(--gold-on-chrome); }` | ok |
| `.btn-primary:hover { background-color: var(--gold-hover); }` | ok |

---

## 9. Docs changes

### DESIGN.md

**§11 intro (blockquote, line ~2078).**
- Replace "The rules in §11.1 (one gold, glyph + word, no amber) are unchanged."
- With: "The rules in §11.1 (glyph + word, no amber) are unchanged; the gold rule became **one gold fill, fine gold accents** on 15 Nov at Hamza's request ([`web/GOLD.md`](web/GOLD.md))."

**§11.1 rule 1:** replace the whole bullet, including its list and the "Gold is never used…" paragraph, with:

```markdown
1. **One gold fill, fine gold accents** (Hamza, 15 Nov: "I want gold in there"; recipe and contrast in [`web/GOLD.md`](web/GOLD.md)).
   - **The fill.** Solid polished gold is only ever the fill of the one main action on a screen: Ring next (Today), Call (call screen), Save (sheets), the suggestion on the **first** card in Replies to check, the top Needs you action on Overview (no gold fill when Needs you is empty), Call on the person page, Sign in. It stays the most obvious thing to press.
   - **The accents** (lines, markers and numerals, never a background): the rail logo and the "◆ TEAM" line; a 1px gold line with a 6px diamond under every page heading; a 1px gold line down the rail edge and a 2px gold marker on the current page; the key numbers on the Today, Overview and Numbers tiles and the Ring next count; a 1px gold border on the Ring next card and the person card; a 2px gold marker on the current tab (phone bottom tabs, desktop tab underline) and a gold diamond on the current phone tab pill.
   - Gold is never used for links, chips, status, charts, other buttons, or any warning or "done" state: red and green keep those, so gold never looks like an alert. An alert count stays red with its ■.
   - Contrast: gold text at least 4.5:1 on its own background in both themes (`--gold-ink` #806228 / #D3B06A; `--gold-on-chrome` #C3A363 on the charcoal); gold state markers at least 3:1; decorative hairlines use `--gold-line` (#B8964F / #9C7D3E).
   - **Lint** (`scripts/budget.mjs`): the fill tokens (`--gold`, `--gold-hi`, `--gold-lo`, `--gold-hover`, `--gold-press`, `--shadow-jewel`) only in `.btn-primary`, `.ring-next-card` and `.handset-call`; the accent tokens (`--gold-ink`, `--gold-line`, `--gold-on-chrome`) anywhere except `background`, `background-color` and `background-image`; no other `--gold-*` token. A **Playwright test** asserts that at most one element per route (including `::before`/`::after`) has a gold background, and that each accent is present and gold.
```

(The old text called it a "stylelint rule"; it has always been `budget.mjs`.)

**§11.2:**
- Add after the `/* the one main action */` line:
  `/* gold accents: lines, markers, numerals; never a fill */ --gold-ink:#806228; --gold-line:#B8964F; --gold-on-chrome:#C3A363;`
- In the dark block: `--gold-ink:#D3B06A; --gold-line:#9C7D3E;`
- Contrast table, add rows:
  - `--gold-ink` on `--bg` / `--surface` / `--surface-2`: 5.1 / 5.5 / 4.7 light, 8.6 / 7.6 / 6.8 dark
  - `--gold-on-chrome` on `--chrome` / chrome-active: 5.1 / 4.1 light, 7.8 / 6.6 dark
  - `--gold-line` on `--bg` (decorative): 2.5 light, 4.6 dark
- After "Never use light gold `#B8964F` or `#D9BD82` for text on cream", add: "#B8964F is `--gold-line`: hairlines, borders and diamonds only, never text."

**One-line amendments elsewhere:**

| Where | Change |
|---|---|
| §11.7 RingNextCard | "Gold fill" becomes "Vellum card, 1px `--gold-line` border, count in `--gold-ink`; Start ringing is the one gold fill. Outside hours: the neutral panel (no gold) with 'Calls open at 08:00'" |
| §11.7 CountTile | "Number (32/700)" becomes "Number in `--gold-ink`, Inter 400" (red + ■ for action lists above 0 stays) |
| §11.7 KPI tile | add "number in `--gold-ink`" |
| §11.8 desktop rail row | add "the 'Team' line under it is `--gold-on-chrome` (#C3A363, the logo's gold), shown from 760px tall" |
| line ~116 (D25) | "The phone tab bar has no gold" becomes "no gold fill; the current tab has a 2px gold marker" |
| line ~175 | "3px cream bar … It is never gold" becomes "a 2px gold marker (`--gold-on-chrome`) on the left; the rail has a 1px gold edge" |
| line ~204 | "No gold in the bar" becomes "No gold fill in the bar" |
| line ~477 | "One gold element: the Ring next card. The counts are ink" becomes "One gold fill: Start ringing. The card has a fine gold border; the counts are gold (`--gold-ink`), and a count that needs action turns red above 0" |
| lines ~405, ~756 | "the only gold" / "no gold at all" become "gold fill" |

**Stays as it is:**
- §11.9 "Never gold" for charts, and line ~1003
- the principle "One gold button" (line ~57)

### web/PREMIUM.md

**Status line:** add "Gold accents added 15 Nov at the owner's request: [`GOLD.md`](GOLD.md) (README W29)."

**§0.2:** prefix with: "**Amended 15 Nov (W29):** the fill rule below still holds (one gold fill, `golds()` on the computed `background-color`, now including `::before`/`::after`). Gold *accents* are now allowed, so the filigree is back in gold: see §4.3 and `GOLD.md`."

**§4.1 token table**, three rows:

| Role token | Old | **New** | Direction A name | Contrast note |
|---|---|---|---|---|
| **`--gold-ink`** (new) | | **#806228** (dark #D3B06A) | gold text and state markers | 5.09 paper, 5.45 vellum, 4.66 well; dark 8.56 / 7.60 / 6.77 |
| **`--gold-line`** (new) | | **#B8964F** (dark #9C7D3E) | gold-light: hairlines, diamonds, card borders (decorative) | 2.50 paper, 2.68 vellum; never text |
| **`--gold-on-chrome`** (new) | | **#C3A363** (both) | the logo gold, on charcoal | 5.09 chrome, 4.10 chrome-active; dark 7.82 / 6.57 |

**§4.2:** add `--gold-ink: #D3B06A; --gold-line: #9C7D3E;`.

**New §4.3 "Gold accents"** (short):

> **4.3 Gold accents (15 Nov, owner's request).** Gold is a line, a marker or a numeral, never a background:
> 1. the logo and "◆ TEAM" in the rail (`--gold-on-chrome`);
> 2. a 1 px line with a 6 px diamond under every `h1.page-title`, `h1.display` and `h1.person-name` (`--gold-line`);
> 3. a 1 px gold rail edge and a 2 px gold current-page marker (`--gold-on-chrome`);
> 4. tile numbers and the Ring next count (`--gold-ink`);
> 5. a 1 px gold border on `.ring-next-card` and `.person-header` (`--gold-line`);
> 6. a 2 px gold marker on the current bottom tab and desktop tab, and a gold diamond on the current phone tab pill.
>
> The jewel is unchanged and still the only gold fill. Recipe, contrast and tests: [`GOLD.md`](GOLD.md).

**One-liners:**

| Section | Change |
|---|---|
| §5.4 | product diamond and current-item diamond: "cream" becomes "gold, see §4.3"; rail border `--chrome-line` becomes `--gold-on-chrome` |
| §5.5 | tab current: "5 px ink diamond" becomes "2 px gold bar" |
| §5.6 card | "1 px `--line` border … no gold of its own" becomes "1 px `--gold-line` border; the count is `--gold-ink`; no gold fill of its own" |
| §5.13 | "Charcoal, never gold" becomes "Charcoal fill; the current `.tabs` pill adds a gold diamond (phone), the desktop tab underline is gold" |
| §7 item 3 | "There are no gold diamonds or flourishes" becomes "(Superseded 15 Nov: the diamonds and flourish are gold again, GOLD.md)" |

### web/README.md

| Line | Change |
|---|---|
| line 37 | "The current build is **79.4 KB** (JS 68.0, CSS 11.4; …; about 0.6 KB of headroom)" becomes "The current build is **79.6 KB** (JS 68.0, CSS 11.6; 15 Nov, after the gold accents W29; about 0.4 KB of headroom)" |
| line 38 | becomes "A gold **fill** token (`--gold`, `-hi`, `-lo`, `-hover`, `-press`, `--shadow-jewel`) may only appear in `.btn-primary`, `.ring-next-card` and `.handset-call`; the gold **accent** tokens (`--gold-ink`, `--gold-line`, `--gold-on-chrome`) anywhere except a background; no other `--gold-*` token (§11.1 "one gold fill, fine gold accents")." |
| line 55 smoke row | "125 checks" becomes "145 checks (15 Nov, …, and the gold accents: one gold fill per screen incl. `::before`/`::after`, each accent present and gold, gold text 4.5:1 or more in light and dark)" |
| line 65 | "at most one gold element per screen" becomes "at most one gold fill per screen (pseudo-elements included) … each gold accent present and gold; gold text 4.5:1 or more" |

New decision row:

> | W29 | **Gold accents** (15 Nov, owner: "I want gold in there"; `web/GOLD.md`): our "gold only as the fill of the main action" rule is overruled. The fill rule stays (one solid gold main action per screen; `golds()` now also scans `::before`/`::after` and the accent colours). New accent tokens `--gold-ink` #806228/#D3B06A (numerals, state markers), `--gold-line` #B8964F/#9C7D3E (hairlines, card borders), `--gold-on-chrome` #C3A363 (the logo's gold, on charcoal). Gold now: "◆ TEAM" under the (already gold) logo, shown from 760 px tall; a 1 px line with a 6 px diamond under every page heading (replaces Today's grey greeting rule); a 1 px gold rail edge and a 2 px gold current-page marker (also in the folded rail); tile numbers and the Ring next count; a 1 px gold border on the Ring next card and on the person card (the person header became a vellum card; "‹ People" sits above it); a 2 px gold marker on the current bottom tab and desktop tab, a gold diamond on the current phone tab pill. Diamonds are drawn with borders, never a fill. Lint: fill tokens only in the main-action selectors, accent tokens never as a background, no other `--gold-*`. Smoke +20 checks (145). Budget +167 B (79.6 KB) |

### crm/README.md

| Line | Change |
|---|---|
| line 66 | `# typecheck → vite build → budget, CSP, gold (one fill + accents) and wording checks` |
| line 80 (build row) | `Types, bundle budget (< 80 KB gzipped; 79.6 KB), CSP rules, the gold lint (one fill, accents never a background), the wording lint` |
| line 81 | `(145 checks, incl. Settings › Meta connection, the focus ring and the gold accents)` |

---

## 10. Budget plan

**Measured** with `gzip -9`, exactly as `budget.mjs` measures. "Before" is the current repo `dist/` (same hashes as a fresh build of `cdd3d74`); "after" is the prototype.

| | JS | CSS | Total | Headroom (81,920 B) |
|---|---|---|---|---|
| Before (`app-CKIDWd_g.js`, `style-Xy40_jOO.css`) | 69,645 B | 11,662 B | **81,307 B (79.4 KB)** | 613 B |
| After (prototype) | 69,628 B (−17) | 11,846 B (+184) | **81,474 B (79.6 KB)** | **446 B** |

**+167 B net. No trimming is needed.** The new CSS is mostly paid for by what it replaces:
- the cream rail and tab diamonds
- the `.greet-rule` rule and its `hr`
- the old person header hairline
- the second rail-diamond position rule

The new dark tokens cost almost nothing, because gzip back-references the second copy of the dark block.

**If an implementer's version comes out heavier**, these trims are measured, with no visual regression unless noted:

| Trim | Saving | Note |
|---|---|---|
| Heading line solid instead of fading (drop the `border-image` declaration and keep `border-width: 1px 0 0` with the inherited colour) | −17 B | slightly less refined |
| `.icon-24 { … }`: `Icon` takes `size?: 16 \| 24`, but nothing passes `size={24}` (grep) | ≈ −6 B | verify with a grep first |
| Merge `.tile .n, .ring-next-card .tnum { color }` into the existing `.tile .n` rule, and put `.ring-next-card .tnum` on the `.rn-n` line | ≈ −10 B | |
| Drop the `max-height: 759px` rule and keep "TEAM" hidden below 880 px | ≈ −25 B | **not recommended**: the owner would not see the gold "TEAM" at 1280 × 800 |

**Do not delete `.g-ink`.** It looks unused to a grep, but it is used: the `'ink'` glyph tone comes from data (`DMARK`, `FLAG_GLYPH`).

**Never raise the budget.**

---

## 11. Verification (all must pass) and screenshots

**Order:**
1. `tokens.css`, `app.css`, the two JSX edits.
2. `budget.mjs`, then `smoke.mjs`.
3. The docs.

`scratchpad/crm-gold/design/gold.diff` applies cleanly: `git apply --check` from `crm/` is clean.

**Commands:**
1. `cd crm/web && npm run build`. Expect `79.6 KB` and `gold lint (one fill, accents never a background)`.
2. `node crm/web/tests/smoke.mjs`. Expect **145 passed** (148 as built).
3. **Scratch MariaDB** (as PREMIUM §9):
   - Under `scratchpad/crm-gold/mariadb/`, run `mariadb-install-db --datadir=…`, then `mysqld_safe --datadir=… --socket=… --port=<given port> &`.
   - Create the `kd_test` user and grants as in `api/README.md`.
   - `export KD_TEST_DB_HOST=127.0.0.1 KD_TEST_DB_PORT=<port> KD_TEST_DB_USER=kd_test KD_TEST_DB_PASS=kd_test_pw`.
4. `node crm/web/tests/real-api.mjs`. Expect 42; no gold checks there.
5. `node crm/tests/acceptance.spec.js`. Expect 236.
6. `php crm/api/tests/run.php`. Expect 165.
7. `python3 crm/tools/package.py`, then `KD_TEST_DB_PORT=<port> python3 crm/tools/verify_upload_zip.py`. Expect 80.
8. **Stop MariaDB** with `mysqladmin --socket=… shutdown`.

**Screenshots** are regenerated the way the restyle did it, by the suites themselves:
- `smoke.mjs` rewrites `web/screenshots/01…33c-*.png`
- `real-api.mjs` rewrites `web/screenshots/real-*.png`
- `acceptance.spec.js` rewrites `crm/screenshots/a*.png`
- The `_fail*` files are git-ignored leftovers.

**Visual check:** run `node scratchpad/crm-gold/design/shoot.mjs <dist> <out> <port> [light|dark]`. It covers Today, person, People, Messages, Ring next, Overview and Settings, at 1280 and 390, for both roles, through the real CSP with the mock API, at deviceScaleFactor 1. Compare with `design/after/`.

---

## 12. Prototype evidence (scratch only; the repo was not changed apart from this file)

All under `/tmp/claude-0/-home-user/75096172-03e8-59ae-822c-af6c21f17a2e/scratchpad/crm-gold/design/`:

| File | What it is |
|---|---|
| `patch.py` | Applies this whole recipe to a **copy** of `web/`: tokens, CSS, JSX, lint, smoke. It refuses any path outside the scratchpad |
| `gold.diff` | The resulting unified diff against the repo: 6 files, 356 lines. `git apply`-able from `crm/` |
| `before/`, `after/` | 14 screens each, in light and dark: today, person, people, messages, ringnext, overview, settings, each at 1280 and 390 |
| `compare/*.png` | Side by side, before and after |
| `zoom-*.png` | 3× crops: rail head and heading rule, folded-rail marker, phone tab marker, phone pill diamond, desktop tab underline |
| `contrast.cjs`, `railfit.mjs`, `shoot.mjs` | The contrast maths, the rail-height measurement, and the screenshot script |
