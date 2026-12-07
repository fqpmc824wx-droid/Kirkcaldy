# Lead Desk: final design spec

**Product:** Kirkcaldy Dental · Team, the self-hosted Lead Desk at `https://team.kirkcaldydental.co.uk`
**For:** Kirkcaldy Dental & Implant Clinic (Lang Toun Smiles Ltd), 23–25 Tolbooth Street, Kirkcaldy KY1 1RW
**Replaces:** the claude.ai prototype `lead-desk.html`. It keeps the prototype's stages, outcomes, fields and views and moves them onto our own server, with logins, roles and an audit log.
**Status:** final design, ready to build. Written 14 Nov 2026 for the Monday 16 Nov release.
**Owner sign-off:** Hamza

> **How this spec was made.** Four presentation proposals were written, each from a different angle: receptionist-first, GoHighLevel parity, owner command centre and brand craft. Three judges scored them. The owner command centre ranked first (122), so it is the **shell**. The receptionist proposal (120) supplies the **call loop** inside that shell. Every judge's "must keep" item has been grafted in. Where proposals disagreed, the decision and the reason are in [§2 Decisions](#2-decisions-where-the-proposals-disagreed). The score table is in [Appendix A](#appendix-a-scores).

**Conventions in this document**
- "Amy" stands for the new receptionist. Every patient name and number in the wireframes is invented, and the numbers use the Ofcom drama range 07700 900xxx.
- Times are UK local time (Europe/London), 24-hour.
- "Working day" means Monday to Saturday.
- **MUST** / **SHOULD** / **MAY** have their usual spec meanings.
- On-screen wording is in "quotes". It is the actual copy, not a placeholder.

---

## Contents

1. [Product principles](#1-product-principles)
2. [Decisions: where the proposals disagreed](#2-decisions-where-the-proposals-disagreed)
3. [Navigation and information architecture](#3-navigation-and-information-architecture)
4. [Screens (desktop and phone)](#4-screens)
5. [Core flows](#5-core-flows)
6. [Data model](#6-data-model)
7. [Automation rules](#7-automation-rules)
8. [Claude sync contract](#8-claude-sync-contract)
9. [Reports and KPIs](#9-reports-and-kpis)
10. [Roles, permissions, security and audit log](#10-roles-permissions-security-and-audit-log)
11. [Visual system](#11-visual-system)
12. [Copy guidelines, call script and templates](#12-copy-guidelines-call-script-and-templates)
13. [Build and hosting notes](#13-build-and-hosting-notes)
14. [Scope checklists](#14-scope-checklists)
15. [Questions for Hamza before Monday](#15-questions-for-hamza-before-monday)
- [Appendix A: scores](#appendix-a-scores)

---


> **Decision update (Hamza, 14 Nov ~10:05: "Let's interlink it with dentally so it can send a text"). This overrides every "the tool can never send a text" line below.**
> - Staff may send a text from a person's page, using approved templates (or their own words checked against the house rules), max 160 plain characters (one paid text).
> - The tool never holds Dentally credentials. It puts the text in an **outbox**; Claude delivers it through the Dentally API at its next check (every ~15 minutes, 08:00–21:00 only) and records it in Dentally, the sheet and the history.
> - Claude blocks a text (with a reason shown to staff) if: Stop / wrong number / landline / not going ahead / do-not-contact; not in Dentally yet; over 160 characters or emoji; banned wording; or 3+ texts already sent to that person (owner can override).
> - The person's page shows each text as Waiting to send → Sent (or Not sent + reason), and a count of texts sent.
> - Later option: give the server its own Dentally API key (a Kirkcaldy-only Dentally user) so texts go instantly. Not done yet, because a key on shared hosting could reach every practice's patients.
>
> **Built 15 Nov** (CONTRACT §9.22–§9.23, §12.2.7–§12.2.9, M25): "Send a text" on the person page ([§4.6](#46-person-page)) with the prototype's five templates plus "Write my own" (X1–X6), a live 160-character counter, the reasons in plain English, a Waiting to send → Sent / Not sent + reason timeline, the count and "Texts cost money". The server checks the words and the person when the text is queued and again when Claude claims it; Claude delivers through Dentally 08:00–21:00 only and reports back with Dentally's SMS id or a reason. One text waits at a time; the owner's override of the 3-text limit needs his password or code. The one opener per person (sent by the sign-up form) is unchanged. Open question for the owner: the templates ask people to "reply"; replies to a Dentally text land in Dentally, where Claude reads them (as the live hourly job does). Confirm Dentally's two-way SMS is on for this site.
>
> **Review fixes, 15 Nov** (CONTRACT §9.22–9.23, §12.2.7–9, §12.2.15, M25): "one waiting at a time" and the 3-text cap now hold per person even with two clicks at once on two sign-ups with the same mobile; Claude's claim never hands out a 4th without the owner, or two texts to one mobile at once, or anything in the last 15 minutes before 21:00; a text whose lease ran out comes back marked `previously_claimed_at` (Claude checks Dentally before sending again) and a late "sent" report is accepted, so nobody gets the same paid text twice. The wording check also catches "first-come", a line break in "taking on", "accepting", "opening date" and month abbreviations; the person's own first name (June, April, Jan) is exempt. Accented names (Łukasz, Zoë) are made plain instead of refused, and the counter names any character it can't send. "Write my own" untouched can't be sent. After Dentally says they turned texts off, the panel stays off for that person. At most 20 texts an hour per staff member (L6). The composer refills after Cancel on a reopened page; the phone fold has no card in a card.

## 1. Product principles

The five rules every screen obeys. If a feature breaks one, the feature changes.

1. **One gold button, one next thing.** Each screen has one main action at most, and it is the only thing filled in deep gold: Ring next, Call, Save. The tool always knows who to ring next and says why. A first-day receptionist can follow the gold and get the job done.
2. **Every row explains itself, in plain words.** Each person shows three things:
   - **why** they are here ("Call back she asked for, 09:30")
   - **what is missing**, per person in the household
   - **what happens next**

   A button that a rule switches off still says why ("Calls open at 08:00", "Stop is on"). Nothing is called a contact, pipeline, opportunity, workflow or smart list.
3. **The house rules are built into the tool, not into a training document.**
   - No rule ever sends a text, and the tool itself never sends one. A staff member may queue a text on a person's page; Claude sends it through Dentally, 08:00–21:00, after the server has checked it twice (160 plain characters, the wording rule, Stop, wrong number, landline, Not going ahead, in Dentally, 3 per person unless Hamza overrides).
   - Stop *removes* the contact buttons rather than greying them out.
   - The 08:00–21:00 window is enforced on the server.
   - No opening date is stored or shown anywhere.
   - Nothing about any other practice or a group exists anywhere in the tool.
   - Patient-facing wording comes only from approved templates.
4. **Claude is a visible teammate, and staff and Claude never double up.**
   - Every Claude action carries a ◆ Claude badge in the history.
   - Every person shows what "Claude will…" do next, with a time.
   - A one-text meter shows when the single paid text has been used.
   - A heartbeat shows Claude is running, and a pause switch stops all its messages.
   - **The tool decides what may be sent. Claude delivers it.**
5. **Every number is a door, and every number is honest.**
   - Tapping any figure opens the exact records behind it.
   - Figures are measured from what people do in the tool (Call taps, logged outcomes), not from what they report.
   - Each figure is compared like with like: 11:00 today against 11:00 yesterday.
   - Every figure has a written definition ([§9](#9-reports-and-kpis)).
   - Privacy is the default: lists show age, never the date of birth; public views show initials; revealing a detail is logged.

---

## 2. Decisions: where the proposals disagreed

Engineers build to the **Decision** column.

| # | Topic | The options | Decision | Why |
|---|---|---|---|---|
| D1 | Overall shape | Command centre (owner) · call-loop-first (receptionist) · full GHL module map (ghl-parity) · ledger look (brand-craft) | **The owner command centre is the shell and the receptionist call loop sits inside it.** Hamza lands on **Overview**; reception lands on **Today**, with Ring next one tap away. Same URL, same login. The layout switches at 900px. | It has the top total score. Judges 2 and 3 named owner the winner; judge 1 named receptionist for its call loop. |
| D2 | Tasks | Separate Tasks table (ghl) · one next step per person (owner) | **Each person has exactly one next step**: a follow-up, a timed call-back, a WhatsApp to send or a reply to check. That next step *is* the task. Exceptions that need a person are **flags** (Ask Hamza, Reply to check, Dentally error, Missed call-back, Not reached, Can't reach, Possible duplicate, Claude down), and they feed Needs you. "Remind me" sets the person's next step, with a note. No task floats free of a person. | Tasks can't go stale or be orphaned, and the data model stays small. GHL users still get a task list (Follow-ups), and Hamza still gets "By person". |
| D3 | Automations | Free WHEN/THEN editor with dry run (ghl) · fixed rules with switches (owner, brand, receptionist) | **Fixed rules only.** Each has an on/off switch, owner-editable numbers (hours, minutes), a fired count, "would have fired N times in 7 days", and a label: **Instant** (the server) or **Claude, about HH:MM** (the next hourly run). Safety rules are shown as **locked**. **No free rule editor.** | Two automation engines with free-form rules are the riskiest thing anyone proposed, for a two-person team. Fixed rules give GHL's visibility without the risk. |
| D4 | Calendar | Full calendar (ghl) · Day plan (receptionist) · Day view in To do (brand) · Call-backs screen (owner) | **A "Call-backs" tab inside Follow-ups**, with Day and Week views. The grid is drawn **08:00–21:00 only**, and there is a load row. At opening it adds a read-only strip of free slots from Dentally. **Dentally stays the diary.** | One fewer nav item, and nothing can be booked outside calling hours. |
| D5 | Record lock | 3 min (receptionist) · 5 min (brand) · 10 min (owner, ghl) | **A 3-minute lock**, renewed every 30 seconds while the call screen is visible. **Tapping Call extends it to 10 minutes**, because the tab is hidden while she is in the phone's dialler. Ten minutes after a dial with no outcome, the lock is released and the person goes to **Finish these**. The owner can break any lock, and that is logged. | It recovers quickly if a tab is left open, but never drops someone mid-call. |
| D6 | Voicemail | 1 per person (receptionist) · 2 (ghl) · 1 per 72 h (brand, owner) | **One voicemail per person** while they are on the waiting list. After that the key reads "Voicemail left Mon" and the script says "Don't leave another". The count resets in booking mode. | Fewest messages, and the clearest rule to explain. |
| D7 | Tries per day | Unlimited (prototype) · 2 (ghl, owner) | **At most 2 call attempts per person per day.** The retry ladder is fixed ([§5.2](#52-retry-ladder)). | Stops pestering. |
| D8 | Missed call-back | +15 min (owner, ghl) · +30 min (receptionist, brand) | **Reminder at −10 min. "Late" at +15 min:** red, and at the top of the assigned person's queue. **"Missed" at +30 min:** a Needs you flag, counted in Team. | She gets a nudge before Hamza gets a flag, so the flag is fair. |
| D9 | Cool-off | 3 h on all channels (receptionist) · 2 h (ghl) | **3 hours across every channel**, whoever made the contact: call, WhatsApp, email, or Claude's text or email. **Exemptions:** a call-back time the patient asked for; a reply from the patient (they started it); and Claude's **first-contact email and the one text**, which confirm the person's own request. Claude's later emails (E1, E2, E4) do count. | Nobody is chased twice in a morning, but a fresh sign-up can still be rung minutes after the confirmation arrives, as the team routine in HANDOFF.md expects. |
| D10 | Fonts | Inter + JetBrains Mono (receptionist) · Cormorant Garamond (brand) · Inter + Playfair (owner, ghl) | **Inter for everything that does work.** Phone numbers use Inter with tabular figures, never a monospace font. **Playfair Display 800** is used only for the sign-in heading, the date greeting on Today and Overview, and empty-state headlines. Both are self-hosted. | BRAND.md fonts only. Monospace looks like a developer tool. |
| D11 | Logos | Two-tone (brand-craft) · white (receptionist) · all gold (BRAND.md) | **All gold, as BRAND.md requires.** Light gold `logo-horizontal.svg` and `logo-icon.svg` on charcoal. Deep gold `logo-stacked-deepgold.svg` on cream (sign-in). `logo-icon-white-on-gold.png` for the home-screen icon. `logo-icon-deepgold.svg` for the favicon. **No two-tone files and no white wordmark.** | BRAND.md: "Logo: ALL GOLD (no two-tone)". |
| D12 | Status colour vs brand gold | Amber (receptionist, ghl) · burnt orange (owner) · slate plus rust (brand) | **No amber anywhere.** "Late or ageing" uses **burnt orange** (hue 23° against gold's 40°). "Missing" uses a **slate outline with a hollow ○**. Claude and pending items are **slate**. Overdue, error and Stop are **red**. Done is **green**. Stage pills are **neutral**. Every status is shown as a glyph plus a word, never colour alone. | Missing is the commonest chip, so it must look calm. The status colours can never be mistaken for the brand. |
| D13 | Database | SQLite in WAL mode (ghl) · MySQL (receptionist) | **MySQL/MariaDB (InnoDB) on Hostinger.** | Row-level locking makes the atomic queue claim easy. Backups go through hPanel. There is no SQLite file sitting on a web host. |
| D14 | Outgoing email | Hostinger SMTP (receptionist, owner) · Claude/Google Workspace (ghl, judges) | **Never Hostinger mail. Never touch MX or SPF.** On Monday, staff emails open through `mailto:` from info@ on the device. From week 2, "Ask Claude to send" puts the email in Claude's outbox, and Claude sends it from info@ (Google Workspace). **The 6pm summary is also sent by Claude from info@.** | HANDOFF.md: info@ is a Google Workspace mailbox. |
| D15 | Invites and password resets | Email links (several) | **The owner makes a one-time link in Team and sends it himself**, by WhatsApp or email. The link lasts 24 hours. The server sends no email. | No mail server is needed, and the owner controls who gets in. |
| D16 | Retention | Delete Not going ahead at 6 months (receptionist) · 12 months after opening (owner, privacy notice) | **6 months after Not going ahead, the owner gets a review prompt** ("Erase or keep?"). The **hard limit** is 12 months after the booking switch was flipped, for anyone not yet a patient. Anyone who asks is erased at once. Claude mirrors each erase. | It matches the live privacy notice ("up to 12 months after we open, or until you ask us to remove it"). The switch time is an actual event, not a planned date. |
| D17 | Merge and bulk actions | Reception allowed (ghl) · owner only (receptionist, judges) | **Owner only.** Reception sees the "Possible duplicate" banner and taps "Ask Hamza to merge". | It protects patient data from first-week mistakes. |
| D18 | Board guard for "On the list" | Must be ✓ in Dentally (owner) · household complete (ghl) | **Household details complete** is enough: DOB, first line and postcode for the main person; name and DOB for each member; and the family question answered. Dentally status is shown separately on each person. It is a gate for booking, not for the stage. | Staff stages don't wait on Claude's hourly run. |
| D19 | DOB and address masking | Re-mask after 60 s (brand) · show until leaving (receptionist) | **Masked by default. "Show" reveals it for the rest of that page view, up to 5 minutes**, and writes one audit row. Details being typed are always visible until saved. | Logged and private, without getting in the way mid-call. |
| D20 | Laptop calling | Handset mode (receptionist) · Phone Link (ghl) · tel: + copy | **The Monday default is to run Ring next on the clinic mobile**, where `tel:` and the outcome sheet work natively. The laptop is for People, Board, Messages and long Got details forms. Windows Phone Link is optional. **Handset mode** is a Monday stretch goal; otherwise it ships later in week 1. | It cuts risk on day one. Calls always come from the clinic mobile. |
| D21 | Self-serve details link | Week 1 (owner) · week 2 (receptionist, ghl) · week 3 (brand) | **Rest of week 1, target Thu 19 Nov.** It goes into Claude's one text and email, and is emailed to everyone already texted who is still incomplete. | Each day without it spends about 35 people's only text without a link. |
| D22 | Staff activity view | Per-minute strip and "quiet spell" flags (owner) | **No "quiet spell" label and no per-minute strip.** Team shows counts and calls per hour. **Amy sees exactly the same numbers about herself in My day.** A neutral marker ("outcome with no dial from the tool") lets her answer "Rang from another phone?". | Accountability without surveillance. |
| D23 | Sundays | No calls (owner) · call-backs if rostered (ghl) | **Follow-ups never land on a Sunday.** A call-back the patient asked for may be booked on a Sunday only if someone is rostered then, and still only within 08:00–21:00. | It keeps both house rules and goodwill. |
| D24 | Hold the paid text | Owner switch (receptionist) | **On by default, as an owner switch.** A new sign-up that reaches the tool during staffed hours, or in the hour before a shift starts, gets Claude's free email straight away. The text is held for 60 minutes from when the lead arrives in the tool, or from the shift start if that is later, while the person sits near the top of Ring next (tier T2). If details are taken by then, the text is never sent. The hold counts from arrival because on Monday leads arrive at Claude's hourly run. | It saves money, and the first human contact comes within minutes. It needs Claude's run to cooperate ([§8.6](#86-what-claude-must-do-on-every-hourly-run)). |
| D25 | Gold in the tab bar | Gold centre disc (brand, receptionist) | **The phone tab bar has no gold fill** (15 Nov: the current tab has a 3px gold marker; on a page reached through More, More carries it, [`web/GOLD.md`](web/GOLD.md)). Ring next is a larger charcoal disc with a count. On each screen the gold belongs to that screen's main action. | One gold fill per screen, enforced by a CSS lint. |
| D26 | Extra outcomes | 6 outcomes (prototype) · plus "Wants WhatsApp/email" (ghl) · plus "Asked us to stop" (owner) | **Six primary outcome keys (1–6)**, plus a secondary row: **Prefers messages** (`M`), **Skip** (`→`), **Ask Hamza** (`@`), **They said stop** (`X`) and **"I didn't ring after all"**. | The six outcomes the prototype already used stay as they are. |
| D27 | Templates | Hard-coded (receptionist) · library and editor from week 2 (ghl) | **Six WhatsApp and three email templates are hard-coded for Monday**, already checked against the house rules. The **owner-only editor with a live house-rules underline** lands in week 2. The blocked-names list is owner-only and never shown to staff. | It is safe on day one and editable by week 2. |
| D28 | Roles | Owner and Reception | **Two human roles (Owner, Reception) plus a Claude API token.** The permission table is data, so a "Senior reception" role can be added later without code changes. | Enough for now. |

---

## 3. Navigation and information architecture

### 3.1 Screens and who sees them

| Screen | Generic name | Owner | Reception | Purpose |
|---|---|---|---|---|
| **Overview** | Dashboard | ✓ (home) | – | A 30-second check: four fixed tiles, Needs you, Team now, Queue, Claude heartbeat. |
| **Today** | Home | ✓ | ✓ (home) | Start of shift: the gold Ring next card, counts, Finish these, today's call-backs, lists, My day. |
| **Ring next** | Power dialer | ✓ | ✓ | One person at a time: why now, what's missing, the script, Call, outcome keys, then the next person. |
| **People** | Contacts and saved lists | ✓ | ✓ | Search anyone, plus the Lists (saved filters). It also does "They rang us". |
| **Person page** | Contact record | ✓ | ✓ | The household, details, contact rules, Stop, the timeline, the next step and Dentally status. |
| **Board** | Pipeline | ✓ | ✓ (read; moves allowed) | The 7 waiting-list stages. A **Booking** board appears after the switch. |
| **Follow-ups** | Tasks and calendar | ✓ (+ By person) | ✓ (Mine / Everyone) | Every next step: Overdue / Now / Today / Tomorrow / Later, plus the **Call-backs** day and week view. |
| **Messages** | Conversations and templates | ✓ (edits) | ✓ (reads, uses) | Replies to check, WhatsApps to confirm, bounced emails, Templates, What to say. |
| **Numbers** | Reports | ✓ (all, including money) | My day / My week, and team totals without money | Sign-ups, completeness, ads, speed, best time to ring, data health. |
| **Team** | Staff activity | ✓ | – (she has My day) | Activity per person per day, call-backs kept, call integrity, the 6pm email. |
| **Claude & rules** | Automations | ✓ (switches) | ✓ (read) | Heartbeat, the run log, rule switches, the What Claude did log, Pause all Claude messages. |
| **Settings** | Settings | ✓ | My account only | Team and logins, shifts, calling hours, practice mode, lists and tags, wording, Claude API, data, audit log. |
| **Audit log** | Audit | ✓ | – | Every change before → after, sensitive views, logins, exports and merges. Hash-chained. |
| **Self-serve details** (`/d/{code}`) | Patient form | public, token only | – | The patient enters their DOB, address and family. Week 1. |

### 3.2 Desktop: left rail (charcoal, 232px; collapses to 64px icons; 64px in call mode)

```
OWNER                                   RECEPTION
┌────────────────────────┐              ┌────────────────────────┐
│ [logo-horizontal.svg]  │              │ [logo-horizontal.svg]  │
│ Team                   │              │ Team                   │
│ OWNER                  │              │ WORK                   │
│ ▌Overview              │              │ ▌Today                 │
│  Team                  │              │  Ring next          38 │
│  Numbers               │              │  Follow-ups          4 │  4 = overdue + due now
│ WORK                   │              │  Messages            3 │  3 = replies to check
│  Today                 │              │ PEOPLE                 │
│  Ring next          38 │              │  People                │
│  Follow-ups          4 │              │  Board                 │
│  Messages            3 │              │ HELP                   │
│ PEOPLE                 │              │  What to say           │
│  People                │              │  House rules           │
│  Board                 │              │ ───────────────────    │
│ SYSTEM                 │              │  My numbers            │
│  Claude & rules        │              │ ◆ Claude checked 14:05 │
│  Settings              │              │ (A) Amy · Reception  v │
│  Audit log             │              └────────────────────────┘
│ ───────────────────    │
│ ◆ Claude checked 14:05 │   red "Claude hasn't checked in since 12:05" after 75 min
│ (H) Hamza · Owner    v │
└────────────────────────┘
```

**Rail styling**
- Items are Inter 14/600 in cream.
- The active item gets an 8% cream tint and a 2px gold marker (`--gold-on-chrome`) on the left (15 Nov, [`web/GOLD.md`](web/GOLD.md)); the rail has a 2px gold edge. The highlight and `aria-current` carry the state; the gold marker is extra.
- Counts are tabular and sit on the right.

### 3.3 Top bar (desktop 56px; on every screen)

```
[ Find someone: name, any part of the number, postcode   / ]   [They rang us]  [+ Add someone]   ● Calls open until 21:00   (!) 4   Amy v
```
- **Search** takes `/` (or Ctrl/Cmd-K) to focus. It accepts:
  - a name, email or postcode
  - a Dentally ID
  - a family member's name
  - **any 4 or more digits from anywhere in a phone number, in any format**: 07…, +44…, with or without spaces
- **They rang us** focuses search with the hint "Type the last digits you see on caller ID".
- **Calling-hours pill:**
  - "Calls open until 21:00" (green ●)
  - "15 min left" (burnt orange ▲) from 20:45
  - "Calls open at 08:00" (neutral, with a clock icon) when closed
- **(!) count:** Needs you (owner) or Call-backs today (reception: the same `callbacks_due` number as the Call-backs badge, so the two never disagree; the word "Call-backs" stays on one line).

### 3.4 Phone: header and bottom tabs

```
┌──────────────────────────────┐
│ [logo-icon] Today   ⌕   (!)4 │  charcoal header 56px + safe area; logo-icon.svg (light gold)
├──────────────────────────────┤
│            …                 │
├──────────────────────────────┤
│ Today  People  (◉38)  Follow  More │  64px + safe area. Centre = Ring next: a 56px charcoal disc
└──────────────────────────────┘        with a cream phone icon and the count. No gold fill in the bar.
```

| Role | Tab 1 | Tab 2 | Tab 3 (centre disc) | Tab 4 | Tab 5 |
|---|---|---|---|---|---|
| Owner | Overview | Today | Ring next | Team | More |
| Reception | Today | People | Ring next | Follow-ups | More |

**More** opens a sheet. It holds:
- People (owner) or Overview (never shown for reception)
- Board, Follow-ups, Messages (with badge) and Numbers
- What to say and House rules
- Claude & rules, Settings and Audit log (owner)
- Light / Dark / Auto
- Sign out

On a person page the tabs are replaced by a sticky action bar: **[Call] [WhatsApp] [What happened]**.

### 3.5 Routes (hash routing; the API lives under `/api/`)

| Route | Screen |
|---|---|
| `/#/overview` | Overview (owner) |
| `/#/today` | Today |
| `/#/next` | Ring next |
| `/#/p/{leadId}` | Person page (`?tab=family\|history` on phone) |
| `/#/people?list={key}&q=` | People, filtered |
| `/#/board` · `/#/board/booking` | Board |
| `/#/follow-ups?view=list\|callbacks&who=me\|all\|by-person` | Follow-ups |
| `/#/messages/{replies\|confirm\|bounced\|templates\|script}` | Messages |
| `/#/numbers/{overview\|ads\|team\|quality}` | Numbers |
| `/#/team` | Team |
| `/#/claude` | Claude & rules |
| `/#/settings/{account\|team\|shifts\|calling\|practice\|lists\|wording\|claude\|data}` | Settings |
| `/#/audit` | Audit log |
| ~~`/h`~~ | Handset mode: never built; the path was removed in V1.2 (C9) and answers 404 |
| `/d/{code}` | Self-serve details page, served by PHP with no staff UI |
| `/login`, `/invite/{token}` | Sign-in and set-password |

### 3.6 Lists (system saved filters; counts are live everywhere they appear)

| Key | Plain name | Definition |
|---|---|---|
| `ring-today` | Ring today | Eligible for Ring next now or later today ([§5.1.3](#513-who-is-in-the-queue-and-who-is-hidden)) |
| `callbacks-today` | Call-backs today | Next step is a call-back today |
| `missing-dob` | Missing date of birth | Any person in the household without a DOB |
| `family-to-get` | Family names to get | The form said family or more than one person, fewer people are named than on the form, and the family question isn't closed |
| `three-no-answers` | 3+ no answers | `attempts_since_reached` ≥ 3, not reached since |
| `wrong-number` | Wrong number | `phone_status = wrong` |
| `replies` | Replies to check | Open `reply_to_check` flag |
| `stuck` | Stuck 3+ days | In New, Waiting for reply, To call or Call back for 3 or more days |
| `dentally-errors` | Dentally errors | Any person with `dentally_status = error` |
| `going-in` | ✓ Saved | Any person with `dentally_status = pending` |
| `not-reached` | Not reached (owner decides) | 5 attempts, no reach |
| `cant-reach` | Can't reach | No working phone, and no email and no other contact |
| `duplicates` | Possible duplicates | Open `duplicate` flag |
| `asked-private` | Asked about private (owner) | Tag `asked_private` |
| `stopped` | Stopped | Any Stop flag set |
| `not-going-ahead` | Not going ahead | Stage `lost` |
| `finish-these` | Finish these | Dialled by me, no outcome, lock expired |

The owner can save more lists from any filtered People view ("Save as list"), from week 2.

---

## 4. Screens

Each screen below has a wireframe, its behaviour rules and its empty state. Wireframe numbers are examples.

### 4.1 Sign-in, set password and first login

```
DESKTOP AND PHONE (centred card, max 400px, on --bg cream)
┌──────────────────────────────────────┐
│     [logo-stacked-deepgold.svg 160px]│
│                                      │
│   Team sign-in          (Playfair 800, 26px)
│   Email     [______________________] │
│   Password  [__________________] 👁  │
│   [            Sign in             ] │  gold
│                                      │
│   For Kirkcaldy Dental staff.        │
│   Every sign-in is recorded.         │  ink-2, 13px
└──────────────────────────────────────┘
then, for anyone with 2FA on (and every owner while "owner 2FA required" is on, §10.2):
│   Enter the 6-digit code from your authenticator app  [ _ _ _ _ _ _ ]  [Continue]
```

**Rules**
- No patient data loads before sign-in.
- **There is no "forgot password" link.** Below the form it reads: "No password, or locked out? Ask Hamza for a new link."
- **Signed out on this device** (16 Nov): a one-tap-link device that was signed out (`/login?link=1`: "You've been signed out on this device. Ask Hamza for a new link.") or ran out (`/login?expired=device`: "This device's sign-in has run out. Ask Hamza for a new link.", or the server's words for 30 days unused) shows this card instead of the form; a quiet **Sign in with a password** reveals the usual form.
- After 5 failed attempts in 15 minutes the account locks for 15 minutes, and the owner sees it on Needs you.

**Set password (`/invite/{token}`)**
- A strength meter, at least 12 characters, and a show/hide toggle.
- The token works once and expires after 24 hours.
- While the link is checked the card reads **Checking your link…** (for every kind of link). A dead link: **Link not working**, "This link has expired or was already used. Ask Hamza for a new one."

**Sign in on this device (`/invite/{token}`, a one-tap link; 16 Nov, CONTRACT §2.2)**
```
│   Sign in on this device                                         │
│   Hi Bea. Tap the button below and this phone or laptop stays    │
│   signed in for 90 days. There's no password to remember.        │
│   Only do this on your own phone or laptop.             (small)  │
│   By tapping, you confirm this phone or laptop locks with a      │
│   passcode, fingerprint or Face ID. That's what keeps patients'  │
│   details safe.                                         (small)  │
│   [        Sign in on this device        ]   gold (the one fill) │
│   The link works once and runs out at 17:30.            (meta)   │
```
- No password field, one button (a POST: a link preview can't use it). Then the house rules once, then Today.
- Inside an app's built-in browser (Facebook, Instagram, Android web views) it adds: "This looks like an app's built-in browser. Open the link in Safari or Chrome instead, so the phone remembers you."
- **Someone is signed in here** (a browser with a live session): "{Hamza} is signed in on this device. This link is for {Bea}: open it on their own phone or laptop. Nothing has changed." and **Carry on** only (to their home screen). The link is not used up. The same person opening a new link of theirs just goes home ("You're already signed in on this device."); someone signed in re-tapping an old link just opens the app.
- Too many tries from one connection: the server's words ("Too many tries from this connection. Wait 15 minutes.").

**First login (reception), shown once and logged with the time:**

```
┌ Before you start: our house rules ───────────────────────────────┐
│ 1  Say only "a new NHS dental practice, opening soon". Never     │
│    "NHS patients welcome", "taking on / accepting / registering  │
│    NHS patients", "get you registered", "limited places", "first │
│    come, first served", "find an NHS dentist" or "NHS waiting    │
│    list". Only talk about private treatment if they ask.         │
│ 2  Never give an opening date or month. "As soon as we open."    │
│ 3  Never mention any other practice, or that we're part of a group.│
│ 4  Texts cost money. Never say "text us". Use WhatsApp or email  │
│    first; send a text from the person page only when that hasn't │
│    worked.                                                       │
│ 5  If someone says stop, tap "They said stop". Never contact them│
│    again.                                                        │
│ 6  Calls and messages only 08:00–21:00. Stuck? Tap "Ask Hamza".  │
│                                      [ I've read these ]  (gold) │
└──────────────────────────────────────────────────────────────────┘
```

**Practice run.** After the rules card, Today shows a dismissible card: "Try it once on the Practice Patient. It won't ring anyone or reach Dentally. [Start practice]"
- It opens Ring next on **Practice Patient** (07700 900000), a lead with `is_practice = 1`.
- Every button works, but:
  - `tel:` and `wa.me` are replaced by "Practice: this would ring 07700 900000"
  - nothing goes to the change feed, Claude or the numbers
- The owner can reset the Practice Patient for the next starter.

### 4.2 Overview (owner home)

**Phone (primary)**
```
┌──────────────────────────────────────┐
│ [logo-icon] Overview          (!) 4  │ charcoal
├──────────────────────────────────────┤
│ Monday 16 November        (Playfair 800 24)
│ Updated 14:32 ⟳ · Calls open until 21:00
│ ◆ Claude ✓ ran 14:05 · 9 new · 0 errors   (red line if no run for 75+ min)
│ ┌────────────────┐ ┌────────────────┐│
│ │ 23             │ │ £4.20          ││
│ │ sign-ups today │ │ per complete   ││
│ │ ▲ 5 more than  │ │ person, so far ││
│ │ at 14:32 yday  │ │ £3.80/sign-up  ││
│ └────────────────┘ └────────────────┘│
│ ┌────────────────┐ ┌────────────────┐│
│ │ 81%            │ │ 52 min         ││
│ │ people complete│ │ to answer a    ││
│ │ 92 of 114 ✓ in │ │ reply (median) ││
│ │ Dentally       │ │ oldest 2h 10m  ││
│ └────────────────┘ └────────────────┘│
├──────────────────────────────────────┤
│ NEEDS YOU                          4 │
│ ■ Missed call-back · K.D. 13:30 · Amy│ >
│ @ Amy asks: "can her mum in a care   │ >
│   home join?" · I.W.                 │
│ ■ Reply waiting 2h 10m · S.R.        │ >
│ ⧉ Possible duplicate · 2 records     │ >
├──────────────────────────────────────┤
│ TEAM NOW                             │
│ Amy  ● on a call · 4 min             │
│  dialled 31 · reached 14 · details 9 │
│  call-backs 5 of 6 kept · overdue 3  │
│ Hamza  last action 12 min ago        │
├──────────────────────────────────────┤
│ QUEUE   38 to ring · ≈ 3h 10m        │
│ Shift time left: 2h 30m              │
│ ▲ About 40 min more than the shift   │  burnt orange
├──────────────────────────────────────┤
│ TODAY BY SOURCE                      │
│ Ad A  ▇▇▇▇▇▇▇▇▇▇▇▇▇▇▇ 15             │  charcoal bars, direct labels
│ Ad B  ▇▇▇▇ 4 · Website ▇▇▇ 3 · Leaflet ▇ 1
├──────────────────────────────────────┤
│ Overview Today (◉38) Team  More      │
└──────────────────────────────────────┘
```

**Desktop**
```
┌ rail ┬─────────────────────────────────────────────────────────────────────────────────────┐
│      │ Monday 16 November (Playfair 800)   Updated 14:32 · Calls open until 21:00 · ◆ ✓ 14:05│
│      │ ┌ 23 sign-ups ──┐ ┌ £4.20 per ────┐ ┌ 81% people ───┐ ┌ 52 min to ────┐            │
│      │ │ ▲5 vs 14:32   │ │ complete pers.│ │ complete      │ │ answer a reply│            │
│      │ │ yesterday     │ │ £3.80/sign-up │ │ 92 of 114     │ │ oldest 2h10m  │            │
│      │ └───────────────┘ └───────────────┘ └───────────────┘ └───────────────┘            │
│      │ ┌ Needs you (4) ───────────────────────┐ ┌ Team now ───────────────────────────────┐ │
│      │ │ ■ Missed call-back K.D. 13:30 · Amy  │ │ Name   Status        Dial Rch Det CB  Ovd│ │
│      │ │   [Ring now] [Rebook] [Give to me]   │ │ Amy    ● on call 4m   31  14   9 5/6  3 │ │
│      │ │ @ Amy: care-home question · I.W.     │ │ Hamza  12 min ago      2   2   2  –   1 │ │
│      │ │   [Open] [Reply to Amy]              │ │ Unassigned overdue                    5 │ │
│      │ │ ■ Reply waiting 2h 10m · S.R. [Open] │ └─────────────────────────────────────────┘ │
│      │ │ ⧉ Possible duplicate      [Compare]  │ ┌ Queue ──────────────────────────────────┐ │
│      │ └──────────────────────────────────────┘ │ 38 to ring ≈ 3h10m · shift left 2h30m   │ │
│      │ ┌ Sign-ups per day, 14 days (bars) ────┐ │ ▲ ~40 min over · 7-day: won't clear at  │ │
│      │ │ and £ per sign-up (line)             │ │ this pace: add ~1.5 shift-hours a day   │ │
│      │ └──────────────────────────────────────┘ └─────────────────────────────────────────┘ │
│      │ ┌ Where everyone is ──────────────────────────────────────────────────────────────┐ │
│      │ │ New 4 › Waiting 17 › To call 9 › Call back 3 › On the list 62 › Not going ahead 1│ │
│      │ └──────────────────────────────────────────────────────────────────────────────────┘ │
│      │ Self-serve link today: sent 21 · opened 15 · finished 11 · ≈ 24 calls saved (week 1+)│
└──────┴─────────────────────────────────────────────────────────────────────────────────────┘
```

**Rules**
- **Exactly four tiles, always in the same four places.** On desktop the Queue is a panel, not a fifth tile.
- **Gold:** the only gold fill is the primary button of the top Needs you item. When Needs you is empty, the screen has no gold fill (the gold accents of §11.1 stay).
- **Every number is a door.** Each tile and figure opens People, filtered to the records behind it, with a plain-English header. For example: "23 people signed up today · 15 from Ad A, 4 Ad B, 3 website, 1 leaflet". Back returns to the same scroll position.
- Comparisons are with **the same clock time yesterday**, never with yesterday's total. Better shows ▲ in green and worse shows ▼ in burnt orange, judged by whether the change is good, not by its direction.
- Tile 2 shows "Waiting for ad data" until Claude pushes spend.
- **Initials only** in Needs you, Team now and the source list. Tapping opens the full record.
- **Needs you** contains only flags ([§6.9](#69-flag-needs-you-replies-to-check-and-the-exception-lists)), each with a one-tap resolution.
- Refresh runs every 30 seconds while the page is visible, plus pull-to-refresh. The payload stays under 4 KB. With no signal the banner reads "Offline · showing 14:32".
- **After the booking switch** the tiles swap in the same places ([§5.14](#514-opening-day-switch-to-booking)).

**Empty state:** "Nothing needs you right now. Next call-back: 17:30, Amy."

### 4.3 Today (reception home; also available to the owner)

**Desktop**
```
┌ rail ┬─────────────────────────────────────────────────────────────────────────────────────┐
│      │ Good morning, Amy · Monday 16 November (Playfair 800 26)   ● Calls open until 21:00 │
│      │ ┌──────────────────────────────────────────────────────────────────┐ ┌ MY DAY ─────┐ │
│      │ │ RING NEXT                                            58 to ring  │ │ 0 dialled   │ │
│      │ │ First up: Morag Baird · call-back she asked for, 09:30           │ │ 0 reached   │ │
│      │ │                                     [   Start ringing   N   ]    │ │ 0 details   │ │
│      │ └──────────────────────────────────────────────────────────────────┘ │ CB 0 of 4   │ │
│      │   4 call-backs today   71 new since Saturday   10 family to get   3 replies to check│
│      │ FINISH THESE (1)   dialled, nothing logged                                         │
│      │  ■ Euan Morris · rang 09:12 · [Log it]                                             │
│      │ CALL-BACKS TODAY: times we promised                                                │
│      │  09:30  Morag Baird    ○ DOB ○ Address          booked by you, Sat    [Ring]       │
│      │  12:15  Ewan Keddie    ○ Family ×2              booked by Hamza       [Ring]       │
│      │  17:30  Callum Rennie  ▲ after your shift, going to Hamza                          │
│      │ LISTS                                                                 All lists >  │
│      │  Missing date of birth ...... 15   3+ no answers .......... 0   Wrong number .... 2│
│      │  Stuck 3+ days .............. 6   ✓ Saved .... 5   Dentally errors . 0│
│      │ ◆ Claude, 08:05: added 9 sign-ups, 4 into Dentally, 0 problems                     │
└──────┴─────────────────────────────────────────────────────────────────────────────────────┘
```

**Phone**
```
┌──────────────────────────────┐
│ [icon] Today          ⌕  (!)4│
├──────────────────────────────┤
│ Monday 16 November (Playfair 24)
│ ● Calls open until 21:00     │
│ ┌──────────────────────────┐ │
│ │ RING NEXT · 58           │ │  gold card, 72px, white text
│ │ Morag B · call-back 09:30│ │
│ └──────────────────────────┘ │
│ ┌────────────┐┌────────────┐ │
│ │ 4          ││ 10         │ │  count tiles 88px; tap opens the list
│ │ call-backs ││ family to  │ │
│ │ today      ││ get        │ │
│ └────────────┘└────────────┘ │
│ ┌────────────┐┌────────────┐ │
│ │ 3 replies  ││ 71 new     │ │
│ │ to check   ││ since Sat  │ │
│ └────────────┘└────────────┘ │
│ FINISH THESE (1)             │
│ ■ Euan Morris · rang 09:12  >│
│ CALL-BACKS TODAY             │
│ 09:30 Morag Baird          > │
│       ○ DOB ○ Address        │
│ 12:15 Ewan Keddie          > │
│ LISTS                        │
│ Missing date of birth   15 > │
│ 3+ no answers            0 > │
│ MY DAY 0 dialled · 0 details │
├──────────────────────────────┤
│ Today People (◉58) Follow More│
└──────────────────────────────┘
```

**Rules**
- **One gold fill:** Start ringing. The card has a fine gold border; the counts are gold (`--gold-num`, the large-text gold; the small "4 to ring" on the phone card is `--gold-ink`) and link to their lists. A count that needs action (Finish these, Dentally errors) turns red above 0.
- **Outside 08:00–21:00** the gold card becomes a neutral panel: "Calls open at 08:00. First up: 2 call-backs at 09:30." The lists stay browsable.
- **On Sundays:** "No follow-ups on Sundays. 1 call-back is booked today." Only rostered call-backs show.
- **The owner's Today** is the same screen, with Needs you above Call-backs today.
- **16:45 banner** (when the shift ends at 17:00): "Your shift ends at 17:00. 2 call-backs after 17:00 go to Hamza. [OK]".

**Empty states**
- "Everyone due today has been rung. Next call-back: 17:30, Callum Rennie."
- "Nobody to ring. Try the Family names list on WhatsApp."

### 4.4 Ring next: the call screen

#### 4.4.1 Desktop (≥1280px; three panes; rail folded to 64px)

```
┌──┬────────────────────────┬──────────────────────────────────────────────┬────────────────────────┐
│KD│ RING NEXT · 1 of 58    │ Morag Baird · 41 · household of 3   2nd try  │ WHAT TO SAY        [×] │
│  │ ● Calls open until 21:00│ 07700 900123  mobile · KY1 · Facebook Ad B  │ 1 Hello                │
│▌ │▌Morag Baird      09:30 │ ┌ WHY NOW ─────────────────────────────────┐ │ "Hi, is that Morag?    │
│  │ call-back she asked for│ │ The call-back she asked for: 09:30,      │ │  It's Amy from         │
│  │ Ewan Keddie            │ │ "ring after the school run" (Amy, Sat)   │ │  Kirkcaldy Dental &    │
│  │ signed up 6 min ago    │ └──────────────────────────────────────────┘ │  Implant Clinic…"      │
│  │ Fiona Lumsden          │ STILL NEEDED  ○ Date of birth  ○ Address      │ 2 What we need         │
│  │ afternoon not tried yet│               ○ Family names (form said 3)    │ 3 Family (3 on form)   │
│  │ Isla Wishart           │ HOUSEHOLD (MB) main ○   (+) 2nd   (+) 3rd     │ 4 Read back            │
│  │ (Hamza) is on this call│ BEFORE  ◆ Claude email Fri 08:13 · text Fri 09:13│ 5 Closing           │
│  │ … 53 more              │         You rang Sat 15:10 · no answer (pm)   │ ────────────────────── │
│  │                        │ CLAUDE WILL  nothing queued · Text: used Fri  │ THEY ASKED…            │
│  │ Hidden right now: 6 >  │ ───────────────────────────────────────────── │ [Is it NHS?] [Private?]│
│  │                        │ [  Call 07700 900123   C  ] [WhatsApp W] [Copy]│ [When do you open?]   │
│  │ [ Pause ringing ]      │ WHAT HAPPENED?                                │ [Where are you?]       │
│  │                        │ [1 No answer ][2 Voicemail ][3 Call back… ]   │ [Does this register me?]│
│  │                        │ [4 Got details…][5 Wrong number][6 Not interested]│ [Family join?]     │
│  │                        │ Prefers messages M · Skip → · Ask Hamza @ · They said stop X│ [Leave my dentist?]│
│  │                        │ History (4) v                                 │ [How did you get my no.?]│
│  │                        │                                               │ [Something else → @]   │
│  │                        │                                               │ NEVER SAY              │
│  │                        │                                               │ an opening date or     │
│  │                        │                                               │ month · any other      │
│  │                        │                                               │ practice or a group ·  │
│  │                        │                                               │ "text us" · prices ·   │
│  │                        │                                               │ "first come, first     │
│  │                        │                                               │ served"                │
└──┴────────────────────────┴──────────────────────────────────────────────┴────────────────────────┘
  64          ~300                              ~600                                 ~300
```

**Pane rules**
- **Queue (left):**
  - The current row has a `--surface-2` background with a 3px ink bar.
  - Locked rows show a charcoal pill, "(Hamza) is on this call", and are skipped.
  - **"Hidden right now: 6"** opens a list of who is being skipped and why. For example: "Contacted by Claude 1h ago (cool-off until 11:05)", "Stop", "On Hamza's call", "Already tried twice today", "Not due until Tue".
- **Centre:**
  - **The action bar (Call, WhatsApp, outcomes) is sticky at the bottom of the centre pane**, so it never scrolls off a 720px-tall screen.
  - The outcome pad stays dimmed until Call is pressed. Pressing a key (1–6) without dialling asks "Rang from another phone?" with [Yes, log it] and [Cancel], and logs `dial_source = other_phone`.
- **Script (right):**
  - Merged for this person: `{first}`, `{me}`, the family line (only if the form said family), and `{missing}`.
  - The voicemail line is struck out as "already left Sat" when a voicemail exists.
  - The pane can be closed, and the browser remembers that.
- **"They asked…" chips** show the approved answer in 20px type, so she can read it word for word ([§12.4](#124-they-asked-approved-answers)).
  - Each tap logs the question.
  - "Private?" adds the tag *Asked about private*.
  - "Something else" opens Ask Hamza.
- **Keys** are shown on the buttons; nothing has to be memorised ([§4.4.6](#446-desktop-keys)).
- **Small laptop (1024–1279px):** two panes, and the script opens as a right-hand sheet from a "Say" button.

#### 4.4.2 Phone: before the call

```
┌──────────────────────────────────┐
│ ‹ Ring next · 1 of 58     Skip › │  cream bar (call mode)
├──────────────────────────────────┤
│ ┌ WHY NOW ─────────────────────┐ │  slate soft card
│ │ The call-back she asked for  │ │
│ │ 09:30 · "after school run"   │ │
│ └──────────────────────────────┘ │
│ Morag Baird · 41                 │  Inter 24/700
│ Household of 3 · signed up Fri   │
│ Facebook · Ad B · "Me and family"│
│ STILL NEEDED                     │
│ ○ DOB  ○ Address  ○ Family ×2    │
│ 2nd try · last: no answer Sat pm │
│ ◆ Text used Fri · Claude: nothing│
│   queued                         │
│ ═══ What to say ══════ swipe ↑   │  half-sheet peek 44px
├──────────────────────────────────┤
│ [    Call 07700 900123      ]    │  gold 56px
│ [ WhatsApp ]   [ What happened ] │  outline 56px
└──────────────────────────────────┘
```

#### 4.4.3 Phone: the outcome sheet (it rises by itself when she comes back from the dialler)

```
┌──────────────────────────────────┐
│ How did it go with Morag?        │  Inter 20/600
│ Rang 09:31 · away 3 min          │  ink-2
│ ┌───────────────┐┌─────────────┐ │
│ │ 1 No answer   ││ 2 Voicemail │ │  64px tiles, 12px gaps, neutral
│ ├───────────────┤├─────────────┤ │
│ │ 3 Call back…  ││4 Got details…│ │  Got details: green outline
│ ├───────────────┤├─────────────┤ │
│ │ 5 Wrong number││6 Not interested│ │  red text on a neutral fill, bottom row
│ └───────────────┘└─────────────┘ │
│ Prefers messages · Ask Hamza     │  48px text buttons
│ [ They said stop ]               │  red outline, full width, confirm step
│ I didn't ring after all          │  text link, logs nothing
└──────────────────────────────────┘
 then: toast "No answer logged · next try Tue afternoon [Undo]" (10 s) → the next card slides in
```

**Rules**
- **Destructive outcomes sit at the bottom, away from No answer:** Wrong number, Not interested, Stop.
- Not interested asks for a reason, and Stop asks for confirmation.
- After `1` or `2` (mobile numbers only, WhatsApp allowed) a second sheet offers: "Send the free 'missed you' WhatsApp? [Send WhatsApp] [Skip]". `W` and `Enter` work on desktop.

#### 4.4.4 Handset mode (`/h` on the clinic mobile; a Monday stretch goal)

```
┌──────────────────────────────────┐
│ HANDSET · following Amy's laptop ●│
│ Morag Baird                      │
│ 07700 900123                     │  Inter 28/600 tabular
│ ┌──────────────────────────────┐ │
│ │            CALL              │ │  gold, 120px
│ └──────────────────────────────┘ │
│ [ WhatsApp ]                     │
│ Log on the laptop, or:           │
│ [No answer] [Voicemail] [Call back] [Got details]
│ The next person appears here.    │
└──────────────────────────────────┘
```
- **Pairing:** the clinic mobile is paired once, in Settings › My account › "Use a phone as your handset". It shows a QR code holding a 2-minute pairing code. The pairing is logged, and the device is marked as clinic hardware.
- While its screen is visible, the handset polls `GET /api/me/active` every 2 seconds. It shows the person the laptop currently has locked.
- Outcomes can be logged on either device. The pad on the laptop enables when the handset reports `dial_started`.

#### 4.4.5 What to say as a sheet (phone)

The sheet slides up over the call card, with sections 1–5, the They asked chips and the Never say strip. It opens at 50% height and can be dragged up to 90%. Tapping a chip shows that answer large.

#### 4.4.6 Desktop keys

| Key | Does | Key | Does |
|---|---|---|---|
| `N` | Ring next / the next person | `C` | Call |
| `W` | WhatsApp (suggested template) | `E` | Email (template) |
| `1`–`6` | Outcomes | `M` | Prefers messages |
| `→` | Skip (reason needed) | `@` | Ask Hamza |
| `X` | They said stop (confirm) | `U` | Undo (while the toast shows) |
| `Enter` / `Ctrl+Enter` | Read back / save and next | `Esc` | Close the sheet or call screen |
| `/` or `Ctrl+K` | Search | `?` | Show all keys |

Keys are optional. Each is printed on its button on desktop and hidden on touch screens. There are no `G`-then chords (judge feedback: they are noise for a new starter).

### 4.5 Got details (sheet; full screen on the phone)

```
┌ GOT DETAILS · Morag Baird ─────────────────────────────────────────────────────────────┐
│ Morag Baird (main)                                                                     │
│ Date of birth  [12] / [08] / [1984]   = Sunday 12 August 1984 · age 42                 │
│ First line     [14 Example Road_______________]                                        │
│ Postcode       [KY1 2XX] ✓ (from form, change)                                         │
│                                                                                        │
│ FAMILY: the form said 3 people (Morag + 2)                                             │
│  2  [Rory_______] [Baird______]  [03]/[05]/[2015] = 3 May 2015 · age 11 · child  ✓     │
│  3  [___________] [Baird______]  [  ]/[  ]/[    ]                (surname copied)      │
│  [+ Another person]                        [ That's everyone ]                         │
│  ▲ 1 of 3 people still to name. Fine to save, and we'll ask by WhatsApp.               │
│                                                                                        │
│ Paste a WhatsApp reply to fill the boxes >   (week 2)                                  │
│                                                          [ Read it back   Enter ]      │
├ READ BACK: say this ───────────────────────────────────────────────────────────────────┤
│ "So that's Morag Baird, born the 12th of August 1984, at 14 Example Road, KY1 2XX,     │
│  and Rory Baird, born the 3rd of May 2015. Is that all right?"                         │
│            [ They said yes: save   Ctrl+Enter ]   (gold)     [ Change something ]      │
└────────────────────────────────────────────────────────────────────────────────────────┘
```

**Date of birth**
- Three numeric boxes (DD, MM, YYYY) that move on by themselves. Typing `120884` fills all three; a two-digit year is expanded to the most recent past year.
- The date is shown in words with the weekday and age, so it can be read back. This catches day/month mix-ups.
- Errors appear inline, never as toasts:
  - a date in the future
  - an age over 110
  - an impossible date (31/02)
- If the main person comes out under 16, it asks "Is a parent signing up for them? [Yes, add the parent as main] [No, keep]".

**Address**
- The first line must contain a house number or a house name of two or more words. A line that is only a postcode is refused.
- The postcode must be in UK format. Outside KY, a gentle "Outside the KY area: keep?" appears.

**Family**
- Rows are pre-filled from what the form said ("3 people", "Family").
- The surname is copied from the main person.
- Each row labels the person "child" (under 16) or "adult".
- A member counts only with a name **and** a full DOB.
- **That's everyone** closes the family question (`family_closed = 1`), even if fewer are named than the form said (the form's 4+ is an estimate).

**Duplicates**
- If a name and DOB match another person on any lead, a banner appears: "Rory Baird, 03/05/2015, is already on Fiona Baird's sign-up. [Open] [Still add]". The choice is logged.

**Saving**
- **One detail is enough to save.** Anything not given stays as a remaining need.
- **Gold:** "Read it back" is the gold button until it is pressed. Then the gold moves to "They said yes: save", and "Read it back" disappears.
- "They said yes" stores `confirmed_read_back = 1` on each person saved.
- Each person gets `dentally_status = pending` and "✓ Saved".
- If Claude's text has not gone yet, it is cancelled (`text_skip = 1`).

**Where this sheet is used**
- **After a call:** read-back is required.
- **From the person page** ("Add details" after a WhatsApp or email reply): read-back is optional and `confirmed_read_back = 0`. The details source is set to WhatsApp or email.

### 4.6 Person page

**Desktop (full page; three columns)**
```
┌ ‹ People ─────────────────────────────────────────────────────────────────────────────────────┐
│ Morag Baird · 41 · household of 3        [ Call C ] [ WhatsApp W ] [ Email E ] [What happened]│
│ Stage [Call back ▾] 1 day · Next: call-back Mon 09:30 · Amy (Take it) · ◆ Claude will: nothing│
├───────────────────────────────┬──────────────────────────────────────┬─────────────────────────┤
│ STILL NEEDED                  │ HISTORY      [All][Calls][Claude][Replies]│ NEXT STEP           │
│ ○ DOB ○ Address ○ Family ×2   │ [Add a note… type @Hamza to flag]   │ Call-back Mon 09:30     │
│ HOUSEHOLD (3 on form)         │ Today 09:31  Amy                     │  "after school run"    │
│ ┌ Morag Baird · 41 · main ──┐ │   Call · no answer (am) · 1 min      │ [Change] [Clear]        │
│ │ Born ••/••/1984  [Show]   │ │ Sat 15:10  Amy                       │ Tries 2 · am, pm        │
│ │ ••  Example Road   [Show] │ │   Call · no answer (pm)              │ Try next: evening       │
│ │ Dentally ✓ #51234         │ │ Fri 09:13  ◆ Claude                  │─────────────────────────│
│ └───────────────────────────┘ │   Text sent (the one text)           │ CLAUDE                  │
│ ┌ Rory Baird · 11 · child ──┐ │ Fri 08:13  ◆ Claude                  │ Text: used Fri 09:13    │
│ │ ✓ Saved│ │   Email "details request" sent      │ Email: sent Fri 08:13   │
│ └───────────────────────────┘ │ Fri 08:12  Facebook form             │ Will: nothing queued    │
│ ┌ 3rd person · name needed ─┐ │   Signed up · 3 people · Family      │─────────────────────────│
│ │ ○ Name and DOB still needed│ │ Earlier notes (before the tracker) > │ SIGN-UP                 │
│ └───────────────────────────┘ │                                      │ Fri 13 Nov 08:12        │
│ [+ Add family member]         │                                      │ Facebook · Ad B         │
│ CONTACT                       │                                      │ "Who is this for": Family│
│ 07700 900123 mobile ✓ [Copy]  │                                      │ Registered elsewhere:   │
│ m.baird@… ✓ [Copy]            │                                      │  Not sure               │
│ Other contact: –  [Add]       │                                      │ Consent: lead form 08:12│
│ Prefers: –                    │                                      │ Marketing opt-in: No    │
│ Allowed: ✓ call ✓ WA ✓ email  │                                      │ TAGS [Asked about private]│
│ ─────────────────────────────  │                                      │ [+ tag from fixed list] │
│ [ They said stop ]  red outline│                                      │                         │
└───────────────────────────────┴──────────────────────────────────────┴─────────────────────────┘
```

**Phone:** one column, in this order:
1. Header: ‹, the name (Inter 24/700), ⋯
2. Banners
3. Stage chip and next step
4. Still needed
5. Household cards
6. Collapsible sections: Contact, Sign-up, History (open by default), Claude

A sticky bottom bar carries `[Call] [WhatsApp] [What happened]`. The ⋯ menu holds Move stage, Add family, Set next step, Ask Hamza, They said stop, and Merge (owner). The "Say" button in the header opens What to say.

**Banners (above everything; at most two show; Stop replaces all the others)**
```
┌──────────────────────────────────────────────────────────────────────────────────────────┐
│ ■ STOP · DO NOT CONTACT                                                                  │ solid red
│ Asked by phone · Mon 16 Nov 11:02 · Amy · "asked us not to ring"                         │ white text
│ Calls, WhatsApp and email are off. Claude won't message them. Only Hamza can undo this.  │ 56px+
└──────────────────────────────────────────────────────────────────────────────────────────┘
● Amy is on a call with Morag (2 min). Wait, or ask Amy first.          [Break lock: owner]   charcoal pill
● Contacted 40 min ago (Hamza, WhatsApp). Give her until 13:10.                                slate soft
◆ Claude will email her at about 15:05 ("We tried to ring").                                   slate soft
⧉ Might be the same person as M. Baird (website, 9 Nov): same mobile.   [Compare] / [Ask Hamza to merge]
✕ Wrong number. Call and WhatsApp are off for 07700 900123. Claude has emailed for the right number.
⏾ Quiet hours until 08:00. You can read and add notes.                                         charcoal strip
```

**Rules**
- **Stop:** Call, WhatsApp and Email are **not drawn at all**, and the phone number is masked (`07700 9•••••`). The person leaves every queue and every list except Stopped.
- **Show** on a DOB or address reveals the value for that page view (5 minutes at most) and writes `audit: view_sensitive` once. Lists never show a DOB, only the age.
- **Phone health:**
  - A number starting 01, 02 or 03 is tagged *landline*: the WhatsApp button is hidden and Claude is told to skip the text.
  - An invalid number disables Call with the reason shown.
  - **Other contact** (name and number) covers cases like "use partner's phone". It gets its own Call and WhatsApp buttons, and the history says which number was used.
- **The stage selector** follows the same guards as the Board ([§4.8](#48-board)).
- **Gold:** Call is the gold button on the person page. On Stop there is no gold fill at all (the person card keeps its fine gold border; the solid red Stop banner stays the loudest thing).
- **Concurrency:** every save carries `version`. If someone else changed the record in the meantime: "Hamza just updated this. [Reload]". Nothing is overwritten.
- **Notes:** `@Hamza` in a note creates an Ask Hamza flag.
- **Send a text** (built 15 Nov; the decision update at the top; CONTRACT §9.22). A card under Next step (a fold on the phone), drawn only with `texts.send` and never under a full Stop:
  ```
  ◆ SEND A TEXT
  Goes through Dentally at Claude's next check (about every 15 minutes), 08:00–21:00 only.
  [Ask for date of birth and address ▾]            ← X1–X6: the prototype's templates + Write my own
  ┌────────────────────────────────────────────────┐
  │ Hi Morag, thanks for joining the Kirkcaldy     │
  │ Dental & Implant Clinic waiting list! Please … │
  └────────────────────────────────────────────────┘
  151/160 characters · 1 text                [Send text]      (secondary, never gold)
  Mon 09:20  ◇ Waiting to send · Amy   [Cancel it]
  Fri 11:02  ✓ Sent Fri 11:04 · Amy
  Thu 15:30  ■ Not sent · Amy  — They've turned texts off in Dentally.
  Texts cost money. Most people only need one. Texts sent from here so far: 1 (limit 3).
  ```
  - The counter is live and says the first problem in plain words: "Plain letters only: take out emoji and special characters (they double the cost)", "Too long: 172 of 160 characters (it would cost two texts)", "We never say this (house rules)", "Private only if they ask, and never in a text". The server has the last word.
  - Instead of the box, one plain line says why a person can't be texted: "They said stop, so no texts.", "Wrong number, so no texts. Add the right number first.", "That's a landline: it can't get texts.", "Phone not working, so no texts. Use email.", "Not going ahead, so no texts.", "Texts are off until this person shows ✓ Complete.", "A text is already waiting to go to them. Cancel it first if you want to change it.", "3 texts already sent. Texts cost money: only Hamza can send another." (Hamza sees "Send anyway (owner)" and re-enters his password or code.)
  - The Practice Patient's panel works and sends nothing ("Practice: nothing is sent…").

### 4.7 People (list, search and Lists)

**Finding people, 6 Dec 2026 (owner).** Calls and People share one Sort by (Best order by default, Oldest sign-up, Newest sign-up, A–Z by surname, Most people on the form, Best time to call now) and the same filters: Source (Facebook, Instagram, Website, Leaflet, Other), Signed up (Last 7 days, This month, Older, Pick dates), Not rung yet and, for Hamza only, Has stop. The server checks every value and does the sorting (names in PHP, never in SQL, as names are to be encrypted). Each person's last sort and filters are remembered in their own browser per screen; nothing is shared. On Calls the sort and a Filter button sit at the top of the queue; the filters narrow every tab and its count, and the next person opened follows them. Calls tabs are by need: All · Missing date of birth · Address to fix · Family names (said family, gave no names) · Anyone else in the family? (already gave family members; one quick "anyone else at home?" call, only for people not yet asked) · Never asked about family (said just them, or didn't say, and never asked). A household leaves the two family tabs once the caller presses That's everyone or adds someone. On the Anyone else tab the script is two steps: the family Hello (with the names they gave) and the close, when nothing else is owed; if a date of birth or address is still missing, What we need and Read back stay after the family Hello. On the Never asked tab the script adds one family question after What we need ("is there anyone else at home who'd like to join too?"), gone once That's everyone is pressed. A delete request holds every message (texts, WhatsApp, email, Claude's sends) until Hamza deals with it. A–Z by surname uses the last word of the surname ("Mary Jane Smith" under S, "van der Berg" under V). A They asked box under the script holds the approved answers (no funding chip for the front desk, on Calls or on What to say; the house rules and the never-say line say "never say how care is paid for" rather than naming the word); Delete my details says the approved line and opens Ask Hamza as a delete request: only Hamza can erase, on the person page. The Add family drawer has Relationship (Partner, Child, Parent, Sibling, Other; optional) and a Same phone switch that opens a box for their own number (stored encrypted); the family table shows the relationship.

**Redesign, 6 Dec 2026 (approved, design-mocks/07-people; supersedes the sketch below where they differ):** page head "People · N people on the list" with They rang us and Add person; one big search (/ focuses it); filter chips Category (the Lists) · Source · Signed up · Contact · Missing, Clear all, Sort by (Oldest sign-up first by default); a table with select boxes (Name with age · postcode, Phone, Source, Signed up, Dentally in two words, Contact: OK to contact / best time / Wrong number / Stop, Family, Call); J/K move, X select, Enter open; pages from the server. Selecting shows Add to calls (sets "ring", person by person; Stop refused by the server) and Text (one person at a time). Stopped rows: greyed, red edge, Stop, number hidden, no Call. No Export until a People export exists. Phone: cards.

**Desktop**
```
People   [⌕ Search name, any part of the number, postcode, email, family name           / ]
85 sign-ups · 112 people including family                         [+ Add someone] [Export]*
┌ LISTS ──────────────┬────────────────────────────────────────────────────────────────────────────┐
│ Everyone        85  │ Stage ▾  Missing ▾  Source ▾  Who ▾  Signed up ▾  Contact allowed ▾  [Save as list]*│
│ Ring today      58  ├──┬───────────────────┬────┬──────────────┬──────────────┬───────────┬────────┬──────┬───┤
│ Call-backs today 4  │☐*│ Name              │Age │ Mobile       │ Stage        │ Still needs│Dentally│ Next │Who│
│ Missing DOB     15  ├──┼───────────────────┼────┼──────────────┼──────────────┼───────────┼────────┼──────┼───┤
│ Family to get   10  │☐ │ Morag Baird  +2   │ 41 │ 07700 900123 │ Call back ·1d│ ○DOB ○Fam │ ✓ ◌ ○  │ 09:30│ A │
│ 3+ no answers    0  │☐ │ Ewan Keddie       │ –  │ 07700 900456 │ New ·0d      │ ○DOB ○Addr│ –      │ now  │ – │
│ Wrong number     2  │☐ │ Fiona Lumsden +1  │ 37 │ 07700 900789 │ On the list  │ –         │ ✓ ✓    │ –    │ A │
│ Replies          3  │  │ Shona Reid  ■STOP │ 35 │ ———          │ Not going ahd│           │ ✓      │ –    │ – │
│ Stuck 3+ days    6  └──┴───────────────────┴────┴──────────────┴──────────────┴───────────┴────────┴──────┴───┘
│ Going in         5  │ 40px rows · sticky header · server-side sort and filter · 100 per page
│ Dentally errors  0  │ * owner only. Selected 3: [Assign ▾] [Move stage ▾] [Set next step ▾] [Add tag ▾]
│ Not reached      0  │   "There's no bulk messaging: texts cost money and every message is one person at a time."
│ Duplicates       1  │
│ Stopped          1  │
│ + Save this view*   │
└─────────────────────┘
```

**Phone**
```
┌──────────────────────────────┐
│ [ Search…                 ⌕ ]│  sticky
│ (Ring today 58)(Missing 15)(…)│ chips scroll sideways
├──────────────────────────────┤
│ Morag Baird +2 · 41    09:30 │  64px card
│ Call back · ○ DOB ○ Family   │
│ 07700 900123 · KY1 · Facebook│
├──────────────────────────────┤
│ Ewan Keddie             now  │
│ New · signed up 6 min ago    │
└──────────────────────────────┘
```

**Search**
- **Any 4 or more digits match anywhere** in the main or other-contact number, in any format.
- Names match on first or last name and on family members.
- Postcode matches with or without the space.

**No match:** "No one matches '0770 090'. Try the last 6 digits of their number, or their postcode." plus **[Add someone with 07700 900321]**, prefilled with Source = phone.

**Columns**

| Who | Columns |
|---|---|
| Reception (fixed set) | Name (+N family), Age, Mobile, Stage + days, Still needs, Dentally (one mark per person: ✓ in, ◌ going in, ■ error, ○ not yet), Next, Who |
| Owner can add | Source, Ad, Signed up, Last contact, Registered elsewhere, Tags |

**Stop rows:** greyed, with a 4px red left border, a ■ STOP pill and the number hidden.

**Export (owner only):**
- It asks "Why are you exporting?" and logs the answer.
- DOBs are left out unless a separate box is ticked; that tick is logged too.

### 4.8 Board

**Desktop: folded "done" lanes, so all 7 stages fit 1280px without sideways scrolling**
```
Board  [Waiting list] [Booking: after the switch]       [Everyone ▾] [Missing ▾] [Source ▾]  Sort: Due first ▾
┌ NEW  4 ──────┬ WAITING 17 ──┬ TO CALL  9 ──┬ CALL BACK 3 ─┬────┬────┬────┐
│ signed up,   │ Claude asked │ no reply,    │ asked for a  │ O  │ B  │ N  │
│ nobody yet   │ for details  │ give a ring  │ set time     │ n  │ o  │ o  │
│ 2 stuck 3d+  │ 5 stuck 3d+  │ 1 stuck      │ next 09:30   │    │ o  │ t  │
│┌────────────┐│┌────────────┐│┌────────────┐│┌────────────┐│ t  │ k  │    │
││Ewan Keddie ││││Isla W.  4d▲││┃Fiona L. 2 tr│││Morag B 09:30│ h  │ e  │ g  │
││6 min · FB A││││○DOB ○Addr  ││┃○Fam · pm    │││○DOB +2  A  ││ e  │ d  │ o  │
││○DOB ○Addr  ││││◆ email 15:05│┃             │││            ││    │    │ i  │
│└────────────┘│└────────────┘│└────────────┘│└────────────┘│ 62 │ 0  │ n  │
└──────────────┴──────────────┴──────────────┴──────────────┴────┴────┴ g 1┘
 4 working lanes × 260px + 3 folded lanes × 56px. Click a folded lane to open it; only one opens at a time.
```
**Lane hints**

| Lane | Hint |
|---|---|
| New | "signed up, nobody yet" |
| Waiting for reply | "Claude asked for details" |
| To call | "no reply, give a ring" |
| Call back | "asked for a set time" |
| On the list | "details complete" |
| Booked in | "appointment made (after we open)" |
| Not going ahead | "not interested, moved away or duplicate" |

**Cards**
- Line 1: name, family badge, and a days-in-stage badge (neutral 0–2 days, burnt orange ▲ 3–6, red ■ 7+).
- Line 2: source or ad, plus Still needs markers.
- Line 3: tries and next band, owner initials, a lock pill if locked, and a ◆ "Claude will…" line if something is queued.
- Stopped cards stay in their stage, dimmed to 60% with a ■ STOP chip, and cannot be dragged.

**Guards on moves (drag or stage selector)**
- **→ On the list:** refused while anything is missing. "Still missing Rory's DOB. [Open Got details]".
- **→ Not going ahead:** needs a reason from the fixed list, plus "Do they want no more contact?". Yes sets Stop.
- **→ Booked in:** not allowed in waiting-list mode (it is hidden). It is only set through Book next in booking mode.
- Every move is logged.

**Phone:** an accordion of stages, each with its count, a thin proportion bar and the age of the oldest card. Opening a stage shows its cards. **No dragging on the phone:** cards move through the person page's ⋯ › Move to…

**The Booking board** is in [§5.14](#514-opening-day-switch-to-booking).

### 4.9 Follow-ups (each person's next step, plus Call-backs)

**List view (desktop)**
```
Follow-ups   [Mine] [Everyone] [By person*]                         [List] [Call-backs]   [+ Remind me]
■ OVERDUE (3)
   Sat   Shona Reid     WhatsApp for son's DOB          Amy         [WhatsApp] [Open]
   Fri   Derek Moffat   ring · 2 tries                  Unassigned  [Ring] [Assign ▾]*
● NOW (next 30 min)
   09:30 Morag Baird    call-back · "after school run"  Amy         [Ring]
LATER TODAY (35) · these feed Ring next                             [Start Ring next]
   12:15 Ewan Keddie    call-back · family names        Hamza → Amy (on shift)
   Afternoon tries: 14 people who didn't answer this morning
TOMORROW (Tue) 31 · WED 12 · LATER THIS WEEK 40 · Sundays are skipped
ASK HAMZA (shown at the top for the owner)
   Isla Wishart  "asks if her mum in a care home can join"  Amy, 10:42   [Open]
```

**By person (owner only)**

| Person | Due today | Done | Overdue | Call-backs kept | Missed | Skips |
|---|---|---|---|---|---|---|
| Amy | 40 | 31 | 1 | 3 of 4 | 0 | 2 |
| Hamza | 6 | 2 | 1 | – | – | 0 |
| Unassigned | – | – | 5 | – | – | – |

The Unassigned row has **[Assign all to… ▾]**.

**Call-backs view (Day | Week)**
```
Call-backs · Mon 16 Nov    ‹ ›   [Day] [Week]          call-back times only · appointments are in Dentally
         Amy ████████████████████ 09:00–17:00          Hamza ░░░░░ 18:00–20:00
 08:00 ─────────────── calls open ────────────────────────────────────────────
 09:30 │▌Morag Baird · Amy
 12:15 │▌Ewan Keddie · Amy (booked by Hamza)
 14:06 ━━━━━━━━━━━━━━━━━ now ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━  charcoal line
 17:30 │▌Callum Rennie  ▲ nobody on shift  [Give to Hamza 18:00] [Move]
 20:45 ─ last time a call-back can be booked
 21:00 ███ calls close: nothing can be placed below this line ████████████████
 LOAD  Mon 48 to ring · 8h on shift ≈ 190 dials of capacity ✓  · Tue 31 · Wed 22 (Week view)
```
- Quiet hours are hatched in `--surface-2`, and there are no clickable slots there.
- Dragging a call-back reschedules it (logged). If the person asked for that time: "Let them know? [WhatsApp: call-back moved]".
- Sundays are greyed with "no follow-ups". A call-back can be booked on a Sunday only if someone is rostered.
- **At opening:** a read-only strip, "Free in Dentally: next 10 days", from Dentally availability.

**"Remind me"** sets the next step of one person: type, date and time band or exact time, and a note. It is never a free-floating task.

**Phone:** the same groups as stacked lists. Call-backs shows a Day view only.

### 4.10 Messages

**Tabs:** Replies to check (badge) · WhatsApps to confirm · Bounced emails · Templates · What to say

#### 4.10.1 Replies to check (Claude raises these; this replaces an inbox)
```
REPLIES TO CHECK (3)                                   oldest 2h 10m (contact hours)
┌──────────────────────────────────────────────────────────────────────────────────────┐
│ Fiona Lumsden · email reply · 08:52                                                   │
│ "Can you ring me after 5? I'm at work. My son is 9."      (italic, the patient's words)│
│ ◆ Claude read this as: wants a call-back after 17:00 · one child, age 9, no name yet  │
│ [ Book call-back 17:15 ]  (gold)   [ Open Fiona ]   [ Done, nothing needed ]          │
│ 17:15 is outside Amy's shift: it goes to Hamza (on 18:00–20:00) → suggest 18:05        │
└──────────────────────────────────────────────────────────────────────────────────────┘
┌──────────────────────────────────────────────────────────────────────────────────────┐
│ Ewan Keddie · email reply · 07:40                                                     │
│ "is it NHS for kids as well?"                                                         │
│ ◆ Claude suggests: answer "Is it NHS?" by WhatsApp                                    │
│ [ WhatsApp the answer ]   [ Open ]   [ Done ]                                         │
└──────────────────────────────────────────────────────────────────────────────────────┘
```
- Response time runs from the reply arriving (as reported by Claude) to the first staff action. Only contact hours count.
- Each card's primary action is Claude's suggestion, accepted in one tap. Only the first card's button is gold; the rest are secondary, so the screen keeps one gold thing.
- Replies Claude has fully handled (details found and complete, or STOP) don't land here. They appear in the person's timeline.

#### 4.10.2 WhatsApps to confirm and Bounced emails

**WhatsApps to confirm** holds WhatsApps opened from the tool that never got a "Sent?" answer. Each row offers [Yes, sent] [Not sent] [Not on WhatsApp].

**Bounced emails** are reported by Claude. The person's `email_status` becomes `bounced` and the email button is disabled with the reason.

#### 4.10.3 Templates (owner edits from week 2; everyone uses them)
```
TEMPLATES    WhatsApp (6) · Email (4) · Script · Voicemail            [+ New]*
┌ Missed you (after no answer) ───── approved · Hamza, 15 Nov · used 41 ┐ ┌ Edit "Family names" ────────────────┐
│ Family names ───────────────────── approved · used 12                 │ │ Hi {first}, it's {me} from Kirkcaldy│
│ Call-back set ──────────────────── approved · used 8                  │ │ Dental & Implant Clinic. … We open  │
│ All done ───────────────────────── approved · used 30                 │ │ in J̰a̰n̰ṵa̰r̰y̰ …                       │
│ Details by message ─────────────── approved                           │ │   ↑ "No dates or months. Say 'as    │
│ Your question (approved answers) ─ approved                           │ │   soon as we open'."                │
└───────────────────────────────────────────────────────────────────────┘ │ Type (•) Service ( ) Marketing      │
                                                                          │ Use  [x] after no answer            │
 Preview as a chat bubble for: [Morag Baird ▾]                            │ CHECK  ✕ 1 to fix · ✓ fits one screen│
                                                                          │ [Save draft]  [Approve] (disabled)  │
                                                                          └─────────────────────────────────────┘
```
- **The live house-rules underline** is a 2px red wavy line with the reason written under the field, not in a tooltip, so it works on a phone. **Approve stays disabled until nothing is flagged.**
- **The blocked-names check** says only "This mentions a name we don't use." It never repeats the matched word ([§12.6](#126-house-rules-checker)).
- Each template has a version history. Who approved it and when is shown on the card.

#### 4.10.4 What to say

What to say is the full script ([§12.3](#123-call-script-what-to-say)) with names filled in. It is opened from the call screen and from the rail. The owner edits it, with the same checker.

### 4.11 Numbers

**Redesign, 6 Dec 2026 (approved, design-mocks/08-numbers; supersedes v1 below):** "Good morning, Name · date", Example figures (off the live server only), Set targets (owner: a drawer saving the targets as settings, audited). Range tabs Today · This week · This month · Since launch change only the cards marked with the range. Waiting list (all time): Patients in Dentally (+today, target a day), Complete in Dentally (% with the target tick), Family members added, Projected by the goal date (at this week's pace) — each On target / Close / Behind / No target. Calls in the range (made, answered, details got, family added; whole desk by caller), New patients a day (14-day line, dashed target), Ads (all time; money columns for the owner only), Where people drop out (now; each opens its list). The owner's Needs you (flags) sits at the top of Numbers since Overview moved here.

**Built 15 Nov: Numbers v1** (CONTRACT §9.24), for the owner and reception, matching the prototype's Numbers tab: four tiles (Sign-ups · People incl. family · Details complete % · Calls, last 7 days), then bars for sign-ups by day (last 14 days, from the first day with a sign-up), where everyone is (people per stage), where they came from (by source), and calls by person (last 7 days) with chips for how every call ended, and My day below. Bars are plain CSS (no chart library), charcoal on warm grey, with direct labels. The Practice Patient isn't counted. Everything below is the later design (week 2 onwards).

**Tabs:** Overview · Ads (owner) · Team (reception sees only her own row) · Data quality

```
Numbers   [Today] [7 days] [30 days] [Since launch]                                 as of 14:05
┌───────┬───────┬───────┬────────┬───────┬────────┬────────┐
│  85   │  112  │  81%  │ 3h 10m │  38   │ 1.6 d  │ £4.20* │
│sign-ups│people│complete│ median │to ring│sign-up→│per     │
│        │incl. │in      │to first│       │complete│complete│
│        │family│Dentally│ person │       │ median │person  │
└───────┴───────┴───────┴────────┴───────┴────────┴────────┘
FUNNEL (people, placeholders counted)
 Signed up 114 › Contacted by a person 98 › Reached 71 › All details 94 › In Dentally ✓ 92
SIGN-UPS PER DAY   charcoal bars + 7-day average line (warm grey); direct labels; no gold in charts
BEST TIME TO RING  reached % by hour × weekday (Mon–Sat, 08–20)
         08 09 10 11 12 13 14 15 16 17 18 19 20
   Mon   ░  ▒  ▒  ░  ▒  ▒  ░  ░  ▒  ▓  █  █  ▓     → "Best: 17:00–19:59 (44%). Worst: 09:00–10:59 (12%)"
STAGE AGEING   To call: 0–1d 20 | 2–3d 15 | 4–7d 5 | 7d+ 1
SELF-SERVE LINK (week 1+)  sent 410 · opened 290 · finished 230 (56%) · ≈ 480 calls saved
```

**Ads (owner only)**
```
Ad / source     Spend   Sign-ups  £/sign-up  People  Complete in Dentally  £/complete person (so far)  % complete
Ad A            £182      48       £3.79       61          71%                  £4.20                    71%
Ad B (family)   £60       11       £5.45       29          82%                  £2.51                    82%
Website           –        9         –         12          89%                    –
Leaflet (QR /l) £x*        2       £y          3           67%                  £z
Banner (QR /b)  £x*        1       …
FB groups         –        1         –          2         100%                    –
* print costs entered by hand in Settings › Data › Offline costs
```
**Data quality:**
- Dentally errors and possible duplicates
- invalid phones and landlines
- addresses without a house number
- people more than 3 days in "✓ Saved"
- people with no consent record

The heat-map uses a single-hue charcoal ramp. Charts follow the dataviz rules: direct labels, no legends, and no status colours except where they mean done or error.

### 4.12 Team (owner)

```
Team   [Today] [Yesterday] [7 days]                         6pm summary email: On ✓ [Preview]
┌ Amy · Reception · first action 08:58 · last 14:31 · rota 09:00–17:00 ───────────────────────┐
│ Dialled 31 · reached 14 (45%) · details taken for 9 people · family added 4                 │
│ WhatsApps 6 · emails 2 · notes 4 · replies handled 5 (median 41 min)                        │
│ Call-backs kept 5 of 6 · missed 1 (K.D. 13:30)                                  [open]      │
│ Overdue she owns 3                                                              [open]      │
│ Dialled, no outcome 1 · outcome logged with no dial from the tool 2 (she said: other phone)│
│ Skips 2 (Needs Hamza 1 · Not now 1) · DOB/address views 14                                  │
│ Calls per hour  09 ▇▇▇▇▇  10 ▇▇▇▇▇▇  11 ▇▇  12 ▇▇▇  13 ▇▇▇▇▇▇  14 ▇▇                         │
│ [See Amy's full log]                                                                        │
└─────────────────────────────────────────────────────────────────────────────────────────────┘
┌ ◆ Claude · 6 runs today, all OK · 37 added · 33 into Dentally · 31 texts · 37 emails ────────┐
```
- "Outcome with no dial" is neutral, never red. The receptionist sees exactly the same block about herself in **My numbers**.
- **The 6pm email preview** is in [§9.4](#94-the-6pm-summary-email).

**Phone:** one card per person, the same lines stacked.

### 4.13 Claude & rules

```
Claude & rules                                       ● Running normally
Last run 14:05 (took 3 min) · next about 15:05
This run: 9 new sign-ups · 9 added to Dentally · 9 texts (one each) · 9 emails
          3 replies read (2 handled, 1 to check) · 4 people pushed to Dentally · 0 errors
[ Pause all Claude messages ]   owner · asks for your code · logged · records still sync; nothing is sent
RULES (plain sentences; switches are owner only)                    runs            fired, 7 days
 [on]     New sign-up → Claude sends one email now and one text, then waits 2 days    Claude ~15:05   212
 [on]     During staffed hours, hold the text 60 min [60▾] and ring them first        Claude          88
 [on]     No reply in 48 h [48▾] → To call                                             Instant          64
 [on]     3 no answers → Claude sends one email with the details link (never a text)   Claude           11
 [on]     5 no answers → stop ringing; Hamza decides                                   Instant           2
 [on]     Wrong number → Claude emails for the right number; no email → Can't reach    Claude/Instant    3
 [on]     Got details → Claude puts each person into Dentally and ticks them           Claude           58
 [on]     Call-back late 15 min → red; missed 30 min → Needs you                       Instant           1
 [on]     Not going ahead for 6 months → ask Hamza: erase or keep                      Daily             0
 [locked] Stop silences everything: calls, WhatsApp, email and texts, Claude included  –                 –
 [locked] Calls, WhatsApp and texts only 08:00–21:00 UK time                           –                 –
 [locked] One opener text per person (from the sign-up form). Staff texts only        –                 –
          through Claude and Dentally: 08:00–21:00, 160 plain characters, 3 per person
 [locked] At most 2 call tries a day · one voicemail · no follow-ups on Sundays         –                 –
 Each switch shows "would have fired N times in the last 7 days [See who]" before you change it.
WHAT CLAUDE DID   [All] [Errors] [Dentally] [Messages]     filter by person ▾
 14:05  run · 9 new · 9 into Dentally · 9 texts · 9 emails · 0 errors                         [open]
 13:05  run · 4 new · 1 Dentally error (Isla W.: DOB missing)                                 [open]
```
- Locked rules are drawn with a solid track and the word "locked". Nobody can switch them off.
- **Heartbeat:** "Claude hasn't checked in since 12:05" turns the rail line and the Overview line red **75 minutes** after the last run started. It also raises a Needs you flag.

### 4.14 Settings (owner, except My account)

| Section | Contents |
|---|---|
| **My account** (everyone) | Name, password change, 2FA (TOTP) set-up (owners also see the switch "owner 2FA required": **Ask every owner for the code** / **Stop asking owners for it**, §10.2), active sessions ("Sign out other devices"), "Use a phone as your handset" (pairing QR), theme. Passkey unlock from week 3. |
| **Team & logins** | People: name, role, **Sign-in** ("One-tap link" / "Password" / "Password + code"; 16 Nov), last seen ("Not signed in yet"), status ("Invite / Reset / Sign-in link open until 17:30"). Password logins: [Make invite link] [Make password reset link] [Sign out everywhere] [Switch to one-tap link] (Reception; confirm, then the sign-in link) [Turn off]. One-tap-link logins: [Make sign-in link] [Devices (n)] [Turn off]; **Devices** is a sheet listing each phone or laptop ("Safari on iPhone", "Signed in … · last used … · until …") with **Sign out** each and **Sign out all devices**, empty state "Bea isn't signed in anywhere. Make a sign-in link to add a phone or laptop."; opening it clears that person's "signed in on a new device" flags. **Add a team member** asks **How they sign in**: One-tap link (default for Reception; "No password. They tap your link once on their own phone or laptop and stay signed in for up to 90 days. Their email is only a name tag for the log.") or Password ("Best for a shared computer."); Owners always use a password. The sign-in link box says to WhatsApp it, not email it, how long the device stays signed in (the server's `device_days` and `device_idle_days`), and not to open it yourself ("it would sign your device in as {name}"). **Sign out** next to a device, and **Sign out all devices**, also cancel that person's unused link. My account for a one-tap-link user hides Change password, 2FA and **Sign out other devices** (only Hamza signs devices out) and shows **How you sign in** (until when this device stays signed in, and "Keep your phone locked… Lost it? Tell Hamza straight away"); Sign out asks first ("You'll need a new link from Hamza to sign back in."). Never delete a person, so the audit stays readable. The Claude token shows as a row named "Claude", with its scopes in words. |
| **Shifts** | Weekly rota per person, for example "Amy Mon–Fri 09:00–17:00 · Hamza Mon–Thu 18:00–20:00". Used for call-back routing, "staffed hours", capacity and the evening band. |
| **Calling hours** | Shown as 08:00–21:00 UK time. The owner can **narrow** it (for example 08:30–20:30) but never widen it. Sundays: no follow-ups. Last bookable call-back: 20:45. |
| **Practice mode** | (•) Waiting list ( ) Booking appointments, plus [Check readiness ›] ([§5.14](#514-opening-day-switch-to-booking)). |
| **Stages & reasons** | Stage labels and hints (the structure is fixed), Not going ahead reasons, Skip reasons. |
| **Lists & tags** | Fixed tags: *Wrong number*, *Asked about private*, *Moved away*, *Duplicate*, *Phone not working: use email*. Owner tags can be added. Choose which Lists show on Today. |
| **Wording** | Templates, script, voicemail and **blocked names** (owner-only, never sent to a reception browser). |
| **Claude & API** | Tokens with scopes, last used, rotate/revoke, change-feed cursor, the last 50 API calls. Pause all Claude messages. |
| **Meta connection** (owner; built 15 Nov, CONTRACT §17, META_INTEGRATION §6.3 and §11) | Lights (glyph + word): Server, App and webhook, Instant sign-ups, Keys, Lead quality to Meta, and WhatsApp / Messenger / Instagram "Coming later". **Keys** are write-only: a password field and [Save] (re-auth), then "Saved · ends …a9F2", never shown again and no "show" button, with "Paste it here only. Never send it by email, WhatsApp or chat, not even to Claude." [Make a new verify token] shows it once with [Copy]. **Page and forms:** app id, [Find my Page and forms] (only the Kirkcaldy Page, its forms and the clinic's ad account; others are counted, never kept), each form Live / Test / Ignore ("New form: Live, Test or Ignore?"), [Save], [Connect Page]. **Switches, all Off at first:** Instant sign-ups; "The sheet still texts a team member 'call now'" (H18); the safety check every 5/10/15 minutes; **Share lead quality with Meta** with the dataset id, last sent · waiting · last error, and [Send test event]. "Welcome text and email: sent by the sign-up sheet (not by Lead Desk)." Reception never sees the tab. |
| **Dentally** | Read-only status from Claude: "Connected to this practice's site only", last sync, error queue. **No site picker.** |
| **Data** | Retention ([§10.5](#105-retention-and-erasure)), Erase person (owner, typed confirmation, Claude mirrors it), Exports (logged, with a reason), Offline costs (leaflet and banner print runs), consent text versions. |
| **Audit log** | See [§10.4](#104-audit-log). |

### 4.15 Self-serve details page (`kirkcaldydental.co.uk/d/{code}`; patient-facing; rest of week 1)

```
┌──────────────────────────────────┐
│   [logo-stacked-deepgold 140px]  │
│   A new NHS dental practice      │
│   in Kirkcaldy                   │
│ ──────────────────────────────── │
│   Hi Morag, please add your      │  Playfair 800, 24px
│   details to our waiting list    │
│   Date of birth [DD][MM][YYYY]   │
│   = 12 August 1984               │
│   First line of address [      ] │
│   Postcode [KY1 2XX]             │
│   Anyone else joining?           │
│   [Name……] [DD][MM][YYYY]  + Add │
│   ( ) It's just me               │
│   [      Send my details      ]  │  gold
│   We'll be in touch as soon as   │
│   appointments are available.    │
│   23–25 Tolbooth Street, KY1 1RW │
│   Privacy policy                 │
└──────────────────────────────────┘
```
- **Hosting:**
  - The link in the text and email is `kirkcaldydental.co.uk/d/{code}`, the familiar domain.
  - A one-line `.htaccess` rewrite on the main site forwards it to `team.kirkcaldydental.co.uk/d/{code}`.
  - That page is PHP-rendered, with no staff UI, no JavaScript framework and no third-party requests.
- **The code:**
  - 10 characters of base32, single use, expires after 14 days.
  - Rate-limited to 10 tries per IP per hour.
  - Shows the first name only.
- **No date, no mention of private treatment, no other practice or group.**
- **After it's used or expired:** "This link has already been used. To change anything, just reply to our email."
- **On submit** the details land as `pending` with `details_source = self_serve`. Claude pushes them to Dentally ([§5.12](#512-self-serve-details-link)).

### 4.16 Add someone and They rang us (sheet; full screen on the phone)

```
┌ ADD SOMEONE ───────────────────────────────────────────────────────────────┐
│ For people who phone or walk in. Claude adds them to Dentally at the next   │
│ check, and won't text them if you already have everything.                  │
│ Full name   [_________________]   Mobile [07700 900321]   Email [_________] │
│ Postcode    [________]   How did they hear about us? [Phone ▾]              │
│   (phone · walk-in · leaflet · banner · word of mouth · facebook · website) │
│ Who is it for?  ( ) Just them  ( ) Them and family: how many people? [ 3 ]  │
│ [x] They asked to join the waiting list           (service contact; required)│
│ [ ] They'd also like news and offers (marketing)  (never pre-ticked)        │
│ ── Their details now? (optional) ─ DOB [ ][ ][ ] · First line [ ] · Family …│
│ ⧉ Same mobile as Ewan Keddie (Facebook, today 08:40). [Open Ewan instead]  │
│                                                     [ Add to the list ]     │
└────────────────────────────────────────────────────────────────────────────┘
```

### 4.17 System states (everywhere)

| State | Look | Words |
|---|---|---|
| Offline / stale | Charcoal strip at the top | "No signal. Showing the list from 14:02. We'll keep trying." |
| Saving with a poor signal | Inline spinner on the button, then a toast | "Saving… poor signal, we'll keep trying." The button stays disabled; nothing is lost. |
| Quiet hours | Charcoal strip; contact buttons as neutral outline with a clock icon | "Quiet hours until 08:00. You can read and add notes." |
| Claude late | Red heartbeat line in the rail and Overview | "Claude hasn't checked in since 12:05." |
| Session idle lock | Full-screen cream curtain with the logo | "Locked after 30 minutes. Enter your password to carry on." (Passkey from week 3.) |
| Version conflict | Inline banner | "Hamza just updated this. [Reload]" |
| Lock held by someone else | Charcoal pill | "Hamza is on this call (2 min)." |
| Server down | Full-page card | "The tracker can't reach the server. It will try again every 30 seconds. If it lasts more than 10 minutes, tell Hamza." (There is no paper fallback, so patient data never gets printed.) |

---

## 5. Core flows

### 5.1 The call loop

**Targets:**
- a no-answer loop takes **60 seconds or less**, including logging
- a reached call with family takes **4 minutes or less**

#### 5.1.1 Step by step

1. **Ring next.** She taps the gold "Start ringing" button (or presses `N`). The browser calls `POST /api/queue/claim`.
   - The server works out the eligible list in queue order ([§5.1.3](#513-who-is-in-the-queue-and-who-is-hidden)).
   - It then tries a conditional update on each candidate in turn, and the first one that succeeds is hers:
     ```sql
     UPDATE lead SET lock_user_id=:me, lock_token=:t, lock_expires_at=NOW()+INTERVAL 3 MINUTE, version=version+1
     WHERE id=:id AND (lock_expires_at IS NULL OR lock_expires_at<NOW() OR lock_user_id=:me)
     ```
     Two people pressing at the same moment therefore always get different people.
   - Outside the calling window the server refuses with `422 outside_window`. It uses its own clock, so a wrong browser clock makes no difference.
2. **The call screen opens.** While it is visible, a heartbeat (`POST /api/locks/{id}/renew`) runs every 30 seconds.
   - Anyone else opening this person sees "Amy is on this call".
3. **She reads Why now and Still needed, and taps Call.**
   - The browser sends `POST /api/dials {lead_id, number_used}`. This records `dial_started_at`, extends the lock to 10 minutes and enables the outcome pad.
   - It then opens `tel:+447700900123` (or the handset follows).
4. **She comes back to the app.** On `visibilitychange` → visible, the outcome sheet opens by itself, showing "Rang 09:31 · away 3 min". The time away is stored as `returned_at`.
5. **She logs the outcome with one tap.** `POST /api/leads/{id}/outcome {outcome, extra, version, dial_id}` makes **one transaction**:
   - the activity row
   - stage, next step, attempts and bands
   - any flags
   - outbox items for Claude
   - the change-feed row and the audit row
   - the lock release
6. **A toast says what happens next.** For example: "No answer logged · next try Tue afternoon [Undo]", for 10 seconds.
   - Undo calls `POST /api/activity/{id}/undo`, which writes a reversing entry in one transaction. The audit log keeps both entries.
   - Undo is refused once Claude has already acted on the change (for example, the email was sent). The toast then says "Too late to undo: Claude has already emailed."
7. **The follow-on offer.**
   - After No answer or Voicemail: "Send the free 'missed you' WhatsApp?" ([§5.11](#511-whatsapp-and-email-sending)).
   - After Got details: read back, then save.
8. **Auto-advance.** The next person slides in after 1.5 seconds, or straight away on `Enter`.
   - **Pause ringing** ends the run with a summary card: "18 rung · 7 reached · 5 details taken · 2 call-backs booked."
9. **Safety net.** If 10 minutes pass after a dial with no outcome:
   - the lock is released
   - the person goes to **her** "Finish these" list
   - Team counts it as "dialled, no outcome"

#### 5.1.2 Who gets which call

- Call-backs are offered only to the person they are assigned to, or to "anyone on shift".
- Everything else is shared across everyone on shift through the atomic claim, so a second receptionist needs no setup.
- The owner can claim at any time.

#### 5.1.3 Who is in the queue, and who is hidden

**Eligible.** A person is in the queue only if **all** of these are true:

| Rule | Detail |
|---|---|
| Stage | New, Waiting for reply, To call or Call back |
| Stop | `stop_all = 0` and `stop_call = 0` |
| Phone | `phone_status ≠ wrong`, and `phone_type ∈ {mobile, landline}` (or the other contact is usable) |
| Lock | Not locked by someone else |
| Time | Now is inside the calling window (Europe/London) |
| Sunday | Not Sunday, unless it is a rostered call-back |
| Due | `next_step_at ≤ now`, or it is a call-back within its window |
| Tries | `attempts_today < 2` |
| Reach | `attempts_since_reached < 5` |
| Skip | `skip_until` is empty or in the past |
| Ask Hamza | No open `ask_hamza` flag, unless the viewer is the owner |
| Cool-off | No contact by **anyone, on any channel**, in the last 3 hours (`last_contact_at`). The exemptions are the three in D9 |
| Record | `is_practice = 0` (except during a first-login practice run), not merged, not erased |

**Order: the first tier that has anyone wins**

| Tier | Who | Order within the tier | "Why now" line |
|---|---|---|---|
| T1 | **Call-backs due**, from 10 min before the time until any time after (late ones stay at the top, in red) | Earliest time first | "Call-back she asked for, 09:30" / "Call-back 15 min late" / from 90 minutes late "Call-back missed, was Mon 09:30" |
| T2 | **Fresh sign-ups**: the text is currently held (`text_hold_until > now`, D24) and no person has contacted them yet | Newest first | "Signed up 6 min ago" / "Signed up before the shift, 08:12" |
| T3 | **Replies turned into a call** (a Claude suggestion accepted as "Ring", now due) | Oldest reply first | "Asked us to ring after 5" |
| T4 | **Follow-ups due today or overdue** | 1. never reached by a person · 2. a **time band not yet tried** for them is the current band · 3. **more people still missing** (a household of 4 counts as 4) · 4. oldest sign-up | "Afternoon not tried yet" / "No reply since Thu" / "3 of 4 people still missing" |
| T5 | **Family to get** (only when T1–T4 are empty). The main button is **WhatsApp**, not Call | Oldest first | "2 family names to get: WhatsApp them" |

**"Hidden right now"** lists everyone excluded by a rule other than "not due". Each row gives the reason and the time they come back, for example "Contacted by Claude 1h ago · back at 11:05". It is shown so nobody wonders where someone went.

#### 5.1.4 What each outcome changes automatically

**Bands:**
- **A** Morning, 08:00–11:59
- **B** Afternoon, 12:00–16:59
- **C** Evening, 17:00–20:59. The evening is used only when someone is rostered in it.

Working days are Monday to Saturday.

| Key | Outcome | Extra input | Stage after | Next step | Attempts | Flags and lists | Claude (outbox) | Offer |
|---|---|---|---|---|---|---|---|---|
| `1` | **No answer** | – | New or Waiting → **To call**. A Call back stays Call back | The retry ladder ([§5.2](#52-retry-ladder)). A call-back is moved to the next working day at the same time: the first such day after now, so one missed by a day or more never lands in the past (review fix, 15 Nov) | `attempts_today` +1, `attempts_since_reached` +1, band added | 3+ no answers at attempt 3. **Not reached** (Needs you) at attempt 5 | At attempt 3: `send_email` E1 "We tried to ring" with the link, **once** and **never a text** | W1 WhatsApp (mobile, WhatsApp allowed) |
| `2` | **Left voicemail** | – | As No answer | As No answer | As No answer, plus `voicemail_left_at` | As No answer | As No answer | W1 (the voicemail promised it) |
| `3` | **Call back…** | Quick picks: *Later today 17:30 · This evening 18:00 · Tomorrow morning · Tomorrow after work (17:15) · Pick*. Times 08:00–20:45 only; Sunday only if rostered. A note: "what they said" | **Call back** | `callback` at the chosen time, assigned to whoever is **rostered then**, otherwise Hamza. She is told: "17:30 is after your shift, so it goes to Hamza." | Reached: `attempts_since_reached` = 0, `reached_at` = now | Reminder at −10 · late at +15 · missed flag at +30 | – | W3 "Call-back set" |
| `4` | **Got details…** | The Got details sheet ([§4.5](#45-got-details-sheet-full-screen-on-the-phone)) | **On the list** if the household is complete ([§6.11](#611-derived-values-the-server-computes-these)); otherwise unchanged | Cleared if complete. If family is still owed: `whatsapp` "Family names" at +2 working days (Family to get list) | Reached (reset) | – | For each saved person: `push_dentally`. If the text hasn't been sent: `text_skip = 1` | W2 if family is still owed; nothing otherwise |
| `5` | **Wrong number** | "Who answered?" (optional note) | **Waiting for reply** | `check_reply` at +3 working days | – | `phone_status = wrong`. Tag *Wrong number*. If there is no email and no other contact: **Can't reach** flag (owner). If there is another contact: prompt "Try Janet on 07700 900456?" | With an email: `send_email` E2 "Wrong number" | – |
| `6` | **Not interested** | Required reason: *Already has a dentist · Moved away · Too far · Signed up by mistake · Doesn't want to wait · Other (note)*. Plus "Do they want no more contact?" ( ) Yes ( ) No | **Not going ahead** | All cleared. Retention review at +6 months | – | If Yes: **Stop (all)** ([§5.8](#58-stop)) | Open outbox items cancelled. If in Dentally: `dentally_note` "Not going ahead: {reason}" | – |
| `M` | **Prefers messages** | WhatsApp or email | **Waiting for reply** | `check_reply` at +2 working days | Reached (reset) | `preferred_channel` saved | – | W5 or E3 opens straight away |
| `→` | **Skip** | Required: *Not now · Line busy · Needs Hamza · Language or hearing: someone else · Other* | Unchanged | Unchanged; `skip_until` = now + 2 h | – (not an attempt) | Counted in Team. "Needs Hamza" also makes an Ask Hamza flag | – | – |
| `@` | **Ask Hamza** | A one-line note | Unchanged | Unchanged; hidden from the reception queue until resolved | – | `ask_hamza` flag → Needs you. Hamza answers with a note (shown to her) and a next step | – | – |
| `X` | **They said stop** | ( ) Stop everything ( ) Only calls ( ) Only WhatsApp ( ) Only email · How they asked (phone / WhatsApp / email / in person) · note | Unchanged (they may still want to stay on the list) | All cleared (for "everything") | – | Stop banner, Stopped list | Every open send cancelled. `dentally_note` "Do not contact" | – |
| – | **I didn't ring after all** | – | – | – | – | The dial is marked `abandoned`; it is not counted as a dial | – | – |

**What a call-back "kept" means:** any outcome logged on that person by the assigned person within −10 to +30 minutes of the call-back time.

#### 5.1.5 Changes that don't come from a call

| Event | Result |
|---|---|
| Claude adds a lead | Stage **New**. First contact is queued ([§7](#7-automation-rules)) |
| Claude reports its first email and text as sent (lead still in New) | **Waiting for reply**, next step `ring` at +48 h (rule R4) |
| 48 h in Waiting for reply with no reply | The next step falls due, and the stage becomes **To call** |
| A reply with complete details, read by Claude | The details are pending, then pushed to Dentally, then **On the list** |
| A reply that needs a person | A **Replies to check** flag with Claude's suggestion |
| A STOP reply | Stop is set by "Claude" |
| The self-serve link is completed | The details are pending, then pushed to Dentally, then **On the list** if complete |
| A Dentally push fails | That person is `error`, plus a **Dentally errors** flag and list |

### 5.2 Retry ladder

The next try is the **earliest time that meets all of these**:
- at least **3 hours** from now (the cool-off)
- in a **band not yet tried** in this person's last three attempts; if every band has been tried, the band with the best reach rate in Numbers
- never a third try in one day
- Monday to Saturday, 08:00–20:45

| After no-answer number | Next try | Also |
|---|---|---|
| 1 | Later today if an untried band is still ahead and it is at least 3 h away; otherwise the next working day, in a different band | W1 offered |
| 2 | The next working day, in the band not yet tried (evening if staffed) | W1 offered |
| 3 | +2 working days, in an untried or best band | Claude sends E1 (one email, with the details link from week 1). Joins **3+ no answers** |
| 4 | +3 working days | – |
| 5 | **No more automatic tries.** Stage → **Waiting for reply**. **Not reached** flag to Hamza, with options *Try once more in 7 days · Email only · Not going ahead (Couldn't reach)* | – |

A reach (Call back, Got details, Prefers messages) resets the ladder.

### 5.3 Details capture → Dentally via Claude

```
 Staff (Got details) ─┐
 Self-serve link ─────┼─► person.pending (dentally_status=pending, details_source, confirmed_read_back)
 Claude (reply read) ─┘        │  outbox: push_dentally(person_id)        change feed row
                               ▼
                    Claude hourly run: claim push_dentally
                               │  create or update the patient in Dentally (this site only):
                               │  name, DOB, first line, postcode, phone/email (main person),
                               │  family linked as Dentally allows
                               ▼
     POST /api/v1/persons/{id}/dentally {status: in_dentally, patient_id} ──► ✓ "In Dentally #51234"
     or {status: error, error: "DOB missing" | "possible duplicate in Dentally" | …} ──► ■ + Dentally errors flag
```

**Rules**
- A person shows **"✓ Saved"**. The time is the next expected run start, from `claude_run.next_expected_at`.
- If a person is already ✓ in Dentally and new details differ, the server **does not overwrite**. It raises a flag: "Details differ from Dentally: Amy took 12/08/1984, Dentally has 21/08/1984 [Use new] [Keep Dentally]". Only after a staff choice does a `push_dentally` with `update` go out.
- `confirmed_read_back` travels with the push. Claude adds a Dentally note: "Details confirmed by phone, read back, 16 Nov 09:33 (Amy)" or "from the patient's own form".
- A Dentally error is fixed by staff on the person page ([Fix] opens Got details on that person). Saving creates a fresh `push_dentally`.

### 5.4 Family members

- **What the form told us** comes in on the lead: `form_people` (1, 2, 3 or 4+) and `form_who_for` (Adult / Child / Family).
- **Placeholders** = `max(form_people, 1) − named persons`, while `family_closed = 0`. They show as "3rd person · name needed" cards and count in "% complete" ([§9](#9-reports-and-kpis)).
- **Ways to add a member:**
  - Got details (on a call)
  - the person page's "+ Add family member"
  - the self-serve link
  - Claude (from a reply)
  - paste-to-parse (week 2)
- **Closing the family question:** "That's everyone" or "It's just me" sets `family_closed = 1`, and the placeholders disappear.
- **The WhatsApp round (T5):** the same call screen, but the gold button is **WhatsApp W2**. "Sent?" logs it and sets the next step `check_reply` at +2 working days.
- **Moving a member out:** a grown-up child with their own phone can be moved to their own sign-up ("Move to own sign-up", owner and reception, logged). A separate sign-up can be turned into a member of an existing household (owner only, week 2, logged as a merge).
- **Under-16 main person:** prompted in Got details ([§4.5](#45-got-details-sheet-full-screen-on-the-phone)).

### 5.5 Call-backs

1. Booked from outcome `3`, from Replies to check ("Book call-back 17:15"), or from the person page (Next step › Call-back).
2. **Assignment:** whoever is rostered at that time (with ties going to the person who booked), otherwise Hamza. The person booking is told who got it.
3. **Reminder:**
   - at −10 min: toast and badge for the assignee ("Call-back with Morag at 09:30")
   - from week 3: a web push, lock-screen safe ("Call-back due in 10 min")
4. **In the queue:** T1 from −10 min.
5. **Late at +15 min:** red row, the top of the assignee's queue, red in Follow-ups and on Today.
6. **Missed at +30 min with no outcome:** a `missed_callback` flag on Needs you with [Ring now] [Rebook] [Give to me], counted in Team as missed.
7. **Rebooking** offers W3 "Call-back moved" if the patient was expecting the original time.

### 5.6 Wrong number

1. Outcome `5`:
   - `phone_status = wrong`
   - Call and WhatsApp are disabled for that number, with the reason shown
   - tag *Wrong number*
   - stage Waiting for reply
2. **If there is an email:** outbox `send_email` E2 ("we tried to ring the number on your form, it doesn't seem to connect. Could you reply with the best number…").
3. **If there is another contact:** a prompt to try it; it gets its own Call and WhatsApp buttons.
4. **If there is neither:** a **Can't reach** flag for Hamza.
5. **A new number** from a reply or by hand:
   - replaces `phone` (the old one is kept in the history)
   - resets `phone_status = ok`
   - moves the stage back to **To call**, with the next step due now
   - **does not** trigger another text; the one text has been used or skipped

### 5.7 Not interested

1. Outcome `6` needs a reason from the fixed list (above).
2. "Do they want no more contact?"
   - **Yes** sets Stop (all) as well.
   - **No** means they can still be told about opening news only if `marketing_opt_in = 1`, and never by text.
3. The stage becomes **Not going ahead**, every next step is cleared and open outbox items are cancelled.
4. If they are already in Dentally, Claude adds a Dentally note. **Nothing is deleted** without the owner.
5. A retention review flag appears at +6 months ([§10.5](#105-retention-and-erasure)).

### 5.8 Stop

1. Set from the call screen (`X`), the person page, an outcome (Not interested → Yes) or **Claude** (a STOP reply). The choices:
   - **Stop everything:** `stop_all`
   - **per channel:** `stop_call`, `stop_whatsapp`, `stop_email`
   - plus how they asked and a note
2. **The effect is immediate, in one transaction:**
   - the solid red banner
   - every contact button for that channel (all channels for a full Stop) is **removed**
   - the person leaves every queue, and every list except Stopped
   - open outbox items for that channel are **cancelled**
   - the change-feed row is written
3. **Claude** sees the change in the feed and adds `dentally_note` "Do not contact". The server refuses any later send for a stopped channel (`422 stop_on`), whoever asks.
4. **Undo:** **owner only.** It needs a reason and the owner's password or 2FA code. It is logged.
5. **The text is never sent** to anyone with `stop_all`, even if it was held (D24).

### 5.9 They rang us, walk-ins, and adding someone by hand

**They rang us (inbound call)**
1. She taps **They rang us** (or presses `/`) and types the last digits from caller ID, for example `900321`.
2. **One match:** the person page opens with a slate banner: "They rang us · 10:42 [Log the call]".
   - The outcome sheet offers *Got details · Call back · Prefers messages · Not interested · They said stop · Just a question (note)*.
   - It is logged as an inbound call; it is not an attempt, but it counts as a reach.
   - The cool-off doesn't apply.
3. **Several matches:** a pick list showing name, age and postcode.
4. **No match:** **[Add someone with 07700 900321]**.

**Add someone ([§4.16](#416-add-someone-and-they-rang-us-sheet-full-screen-on-the-phone))**
1. The required fields are name and a phone or email. Source is required: phone, walk-in, leaflet, banner, word of mouth, facebook, website.
2. "They asked to join the waiting list" must be ticked. It is stored as `consent_source = staff_phone` or `staff_in_person`, with who and when. The marketing tick is optional and never pre-ticked.
3. **Duplicate check on save:** a normalised mobile, email, or name plus postcode. A match shows a banner with [Open them instead] [Still add].
4. Details may be entered straight away, as in Got details.
5. **On save:** the stage is **On the list** if complete, otherwise **New**. `manual = 1`, and the activity reads "Added by Amy (phone)".
6. **What Claude does:**
   - adds the person to the sheet and to Dentally
   - **sends no text** if the details are complete
   - sends the confirmation email only if an email address was given
   - if details are missing, normal first contact applies; the text is still sent only once

### 5.10 Replies to check

1. Claude reads replies to its email (and text replies, if the text was sent from a number that accepts them) and posts each one: `POST /api/v1/leads/{id}/replies` with the text, Claude's reading and a suggested action.
2. **If Claude acted** (complete details, or STOP), there is a timeline entry only.
3. **Otherwise** a `reply_to_check` flag is raised, with the patient's words, Claude's reading and a one-tap suggestion:

| Suggestion | Button |
|---|---|
| A call-back | "Book call-back 17:15", shift-aware |
| An answer | "WhatsApp the answer" (W6 with an approved answer) |
| Partial details | "Add details" (opens Got details, pre-filled) |
| Anything else | "Ask Hamza" |

4. "Done, nothing needed" closes the flag with a note.

### 5.11 WhatsApp and email sending

**WhatsApp**
1. She taps **WhatsApp**. The template picker shows **approved templates only**, previewed as a chat bubble with the merge fields filled.
2. "Open WhatsApp" opens `https://wa.me/447700900123?text=…`.
   - It is only offered for mobiles, never landlines, and never with `stop_whatsapp` or `stop_all`.
   - It is only offered inside 08:00–21:00.
3. **On return to the tab:** "Sent?" with **[Yes, sent] [Not on WhatsApp] [Didn't send]**.
   - **Yes** logs the WhatsApp with the template key, sets `last_contact_at`, and sets the next step (+1 working day `check_reply`, unless one is already set).
   - **Not on WhatsApp** sets `whatsapp_ok = 0` and hides the button for that person.
   - **No answer at all** puts the item in Messages › WhatsApps to confirm.
4. **Clinic identity:**
   - WhatsApp must be the **clinic's WhatsApp Business** account: the app on the clinic mobile, or WhatsApp Desktop on the reception PC linked to it.
   - On first use on each device: "Use the clinic phone's WhatsApp Business, never a personal number. [This is a clinic device] [Not a clinic device]". The answer is stored on the session.
   - On a device not marked as clinic hardware, the WhatsApp button shows a warning: "This isn't marked as a clinic device."
5. **Double-contact guard:** if Claude has an email queued for this person in the next 60 minutes: "Claude is emailing Morag at about 15:05. Still send WhatsApp? [Send anyway] [Cancel Claude's email] [Don't send]".

**Email**
- **Monday:** `mailto:` from info@ on the device, with the subject and body from E1–E3, then "Sent?".
- **Week 2:** "Ask Claude to send" puts `send_email` in the outbox, and Claude sends it from info@ at its next run. The person shows "◆ Claude will email at about 15:05".

**Texts:** **no button or action anywhere** can send a text. Staff may *log* "Text sent (from another system)" for the record, owner only.

### 5.12 Self-serve details link

**Creating the link:** at lead creation, the server makes a `link_token`: 10 base32 characters, stored as a SHA-256 hash, expiring after 14 days.

**Getting it to the patient:**
- Claude's **one text** carries `{link}` ([§12.7](#127-claudes-messages-for-the-record)), as does its first email.
- Everyone already texted (without a link) who is still incomplete gets it **by email**: outbox `send_email` E4, once.
- Staff can resend it in W1 or W5, which makes a new token and expires the old one.

**Using it:**
1. The patient opens it: `opened_at` is set, which counts as "opened" in Numbers.
2. They submit. The token is used up, and the persons are created or updated with `details_source = self_serve`, `confirmed_read_back = 0`, `dentally_status = pending`, plus a `push_dentally` for each.
3. If the household is complete, the stage moves to **On the list**.
4. Any open next step is cleared, and the person leaves Ring next.

**"Calls saved"** = links finished × the average dials per completed person over the last 14 days of call data (minimum 1.0).

### 5.13 Undo, concurrency and offline

- **Undo** lasts 10 seconds and covers any outcome, stage move, next-step change or details save. It reverses everything as one transaction, and both entries are kept. It is refused once Claude has acted on the change.
- **Optimistic concurrency:**
  - every write sends `version`
  - on a mismatch the server returns `409` with the current record
  - the UI shows "Hamza just updated this. [Reload]" and never overwrites silently
- **Offline:**
  - reads show the last data with an "as of" stamp
  - writes are **not** queued offline in v1; the button waits, with "poor signal, we'll keep trying" for up to 30 seconds, then says "Not saved. Try again."
  - an offline outcome queue may come in week 3, with a "Not sent yet" marker
  - patient data is never written to `localStorage`, IndexedDB or the service-worker cache

### 5.14 Opening-day switch to booking

**No opening date is stored or shown anywhere.** Hamza flips the switch when he decides. The only date recorded is `booking_mode_started_at`, the moment it was flipped. It is used for retention and never appears in any template or patient-facing text.

**Readiness check** (Settings › Practice mode › Check readiness). **Switch to booking** stays disabled until there is no ✕, and it needs Hamza's 2FA code.

```
Switch to booking appointments
 ✓ Dentally free slots readable · next 14 days: 212 new-patient slots (≈ 15/day)
 ✓ Booking templates approved (3) · house-rules check passed
 ✕ Dentally errors: 3 people → fix first [open]
 ▲ Households with people still to name: 41 (can be booked; finish on the call)
 ▲ Release size 40 households/day ≈ 70 people/day > ≈ 15 slots/day → you'd over-promise
   Suggested: 8 households/day → whole list offered in about 60 working days
 ☐ Staff walked through Book next (owner ticks)
[ Switch to booking ]   needs Hamza's code · switching back is allowed (logged)
```

**What changes at the switch**

| Area | Waiting-list mode | Booking mode |
|---|---|---|
| Overview tile 1 | Sign-ups today | **People booked today** |
| Overview tile 2 | £ per complete person | **£ per booked patient** |
| Overview tile 3 | % people complete in Dentally | **% of diary filled, next 14 days** (from Dentally) |
| Overview tile 4 | Reply response time | **Release → booked** (median days) |
| Call loop | Ring next | **Book next**: the same card, lock and script panel |
| Outcomes | 1–6 | **Booked…** · Call back… · No answer · Not now (stays in the queue) · Not interested · They said stop |
| Board | Waiting list | **Booking:** To book → Offered → Booked → Attended (from Dentally) → No-show / cancelled → Rebook |
| Queue | Tiers T1–T5 | Call-backs first, then **released households in sign-up order** |
| Voicemail count | One per person | Reset to zero |

- **Booked…** opens a slot picker that reads Dentally availability (`GET /api/v1/dentally/availability`, relayed by Claude or read directly once verified). "Book family back-to-back" picks consecutive slots. **The booking is made in Dentally.** The tool stores only the Dentally appointment reference and time, shown on the card.
- **One card per household** on the Booking board, with member tokens.
- **Release:** each day the owner sets **how many households to release**. The release is checked against Dentally's free slots, and the gauge warns before he over-promises. Released households join Book next in sign-up order, with each household kept together.
  - **Staff and templates never say "first come, first served".** The order is internal only.
- **Rebook** is a list fed by Dentally no-shows and cancellations (via Claude).
- **Numbers and Team** add bookings made per person and release → booked.
- **Rehearsal:** a dry run on a copy of the data, before the real switch.

---

## 6. Data model

**Conventions**
- **Engine:** MySQL 8 or MariaDB 10.6+, InnoDB, `utf8mb4`.
- **IDs:** `BIGINT UNSIGNED AUTO_INCREMENT` internally. Public IDs are ULIDs (`CHAR(26)`) in URLs and the API.
- **Times:** stored as `DATETIME(3)` in UTC and shown in Europe/London.
- **Mutable tables** have `version INT` (optimistic concurrency), `created_at`, `updated_at` and `updated_by` (user id, or `claude`).
- **Sensitive columns** (`dob`, `address_line1`, `phone`, `email`, `body`) are encrypted at rest with libsodium `secretbox`. The key is in `config/secret.php`, outside `public_html`. Search uses separate **blind indexes**:
  - Search on any 4 or more digits has **no index** (17 Nov, security hardening B3): the stored numbers of people who are not erased are decrypted and checked in PHP, newest first, at most 20,000 a search. (The first build kept an HMAC of each 4-digit window, `phone_gram`; with only 10,000 possible windows a database reader could turn those back into numbers, so it was dropped in migration 0013.) Exact matches and duplicate checks use `phone_hmac`.
  - `email_hmac`
  - **Patient names are encrypted** (6 Dec, CONTRACT M40; `docs/NAME_ENCRYPTION.md`): `lead.name_enc`, `first_name_enc`, `person.first_name_enc`, `last_name_enc` as bound values (the red-team R3 scheme below: format `0x03`, `Crypto::BOUND`/`Crypto::NAMES`, bound to the table, column and row; names are padded to 64 bytes so the stored length hides the name's length; a `0x01` value is never accepted in a name column). Migrations 0017 (add) and 0018 (drop the plain columns, after `cron.php backfill`). One exact-match `name_hmac` (keyed hash of the normalised full name, blind-index purpose `name`) serves the duplicate checks; name search has **no index**: the names of live sign-ups and their family are decrypted and checked in PHP (word starts, accents aside), and A-Z sorting is done in PHP on the normalised name worked out after decryption. (Until 6 Dec, `name_norm` was kept plain for search.)
  - Postcodes are kept plain.
  - **The short notes staff type are encrypted too** (17 Nov, B2): the next-step note, what they said for a call-back, the Stop note, the Not going ahead note, the other contact's name, and a flag's resolution note (`*_enc`). None of them is searched or sorted.
  - **Search text never goes in an address** (17 Nov, B4): the app sends it in the body of a POST, and keeps the People search box in memory only, so it never reaches the web server's access log or the browser's history.
  - **Each personal value is bound to its place** (6 Dec, red-team R3; migration 0016): the phone, email, other contact's number and name, the notes, the earlier notes, each person's DOB and first line, the details waiting to be confirmed and what Dentally said (since the integration review, CONTRACT M42) are sealed with XChaCha20-Poly1305 (format `0x03`) using the table, the column and the row's public id as associated data (`Crypto::BOUND`). Someone with database write access but no key can no longer copy one patient's sealed number into a record they can see and have Lead Desk decrypt it for them: a moved value fails to open and shows "(unreadable)" with an owner flag. 0016 re-seals older values; after it, the old unbound format is refused in those columns (a marker file in the storage folder records that, so it can't be undone from the database). A DOB that won't open never takes a list down: it shows as unreadable with the owner flag, and nothing goes to Dentally for that person until it is taken again. A family member's own number has no keyed index (it would link them to any sign-up with the same number in a database copy; migration 0024). Restoring a database backup means restoring the storage folder from the same backup, or running `cron.php restored --yes` (DEPLOY).
  - **Residual risk of the blind indexes, accepted (6 Dec, red-team R4/R5).** `keys.hmac` is as sensitive as keys.enc: the indexes are keyed hashes of low-entropy values (a DOB is one of about 46,000 dates, a UK mobile one of about 10^9 numbers), so anyone with `keys.hmac` and a copy of the database can recover DOBs and phone numbers by trying every value, without `keys.enc`. And because equal values have equal indexes, a database copy alone (no key) shows which records share a phone, email or DOB, so who is related to whom (the relationship graph), though not the values. Exact-match search and the duplicate checks need this; main and other-contact numbers share the `phone` subkey on purpose (a sign-up's number is matched against another's other contact). Both keys live only in `config/secret.php` (outside the database and `public_html`, mode 0600), are backed up together (DEPLOY C4) and must be protected and, if ever exposed, replaced together.

  If encryption threatens Monday, it **MAY** slip to week 2 for `dob` and `address_line1` only, with full-disk encryption covering the gap. The database itself is never web-reachable.

### 6.1 `user`

| Field | Type | Notes |
|---|---|---|
| id, public_id | | |
| name | varchar(80) | First name shown in the UI ("Amy") |
| email | varchar(190) unique | Login |
| role | enum(`owner`,`reception`) | Permissions come from the `role_permission` table, so more roles can be added later |
| password_hash | varchar(255) | `password_hash(PASSWORD_ARGON2ID)` |
| totp_secret_enc, totp_enabled | | Required for the owner while the switch `owner_2fa_required` is on (off for now, 15 Nov; §10.2) |
| active | bool | Users are never deleted |
| rules_ack_at | datetime null | The house-rules card |
| failed_logins, locked_until, last_login_at | | |

### 6.2 `session`

| Field | Notes |
|---|---|
| id_hash | SHA-256 of the cookie value |
| user_id, created_at, last_seen_at, expires_at | |
| ip, user_agent, device_label | |
| is_clinic_device | bool. Set by the first-use question, or by the owner |
| is_handset, paired_with_session_id | Handset mode |
| csrf_token | |

### 6.3 `shift_pattern`

`user_id, weekday (1–7), start_time, end_time, valid_from, valid_to`. This is the rota, used for "staffed hours", call-back routing, the evening band and capacity.

### 6.4 `lead` (one sign-up = one household and its contact point)

| Group | Fields |
|---|---|
| Identity and source | `public_id`, `source` enum(facebook, instagram, website, banner, leaflet, fbgroups, phone, walk_in, word_of_mouth, other), `ad_id`, `ad_name`, `meta_lead_id` unique null, `sheet_row` null, `signed_up_at`, `manual` bool, `created_by` |
| Contact | `name` (full name as given), `first_name`, `phone_enc`, `phone_hmac` (no fragment index since 0013), `phone_type` enum(mobile, landline, invalid, unknown), `phone_status` enum(ok, wrong, unknown), `whatsapp_ok` bool default 1, `email_enc`, `email_hmac`, `email_status` enum(ok, bounced, none), `postcode`, `alt_contact_name_enc`, `alt_contact_phone_enc`, `preferred_channel` enum(call, whatsapp, email) null |
| Form answers | `form_people` tinyint (4 = "4+"), `form_who_for` enum(adult, child, family) null, `form_registered_elsewhere` enum(yes, no, not_sure) null, `family_closed` bool |
| Consent | `consent_source` enum(meta_form, website_form, staff_phone, staff_in_person, import), `consent_at`, `consent_text_version`, `marketing_opt_in` bool, `marketing_opt_in_at` |
| Stage | `stage` enum(new, awaiting, tocall, callback, complete, booked, lost) (UI labels: New, Waiting for reply, To call, Call back, On the list, Booked in, Not going ahead), `stage_entered_at` |
| Next step (the task) | `next_step_type` enum(ring, callback, whatsapp, email, check_reply, none), `next_step_at`, `next_step_band` enum(A, B, C) null, `next_step_note_enc`, `next_step_user_id` null (null = anyone on shift), `callback_said_enc` (up to 140 characters) |
| Attempts | `attempts_total`, `attempts_today`, `attempts_today_date`, `attempts_since_reached`, `bands_tried` set(A, B, C) (last 3 attempts), `voicemail_left_at`, `reached_at`, `skip_until`, `skip_count` |
| Contact log summary | `last_contact_at`, `last_contact_channel`, `last_contact_by`, `first_human_contact_at` |
| Claude first contact | `first_email_sent_at`, `text_hold_until`, `text_sent_at` (**the one-text meter; set once, never cleared**), `text_skip` bool |
| Stop | `stop_all`, `stop_call`, `stop_whatsapp`, `stop_email` bool, `stop_reason_enc`, `stop_how` enum(phone, whatsapp, email, sms, in_person, claude), `stop_by`, `stop_at` |
| Lost and retention | `lost_reason` enum, `lost_note_enc`, `lost_at`, `retention_review_at`, `erased_at` |
| Ownership and locks | `owner_user_id` null ("Looking after it"), `lock_user_id`, `lock_token`, `lock_expires_at` |
| Booking (opening) | `booking_stage` enum(to_book, offered, booked, attended, no_show, rebook) null, `released_at`, `release_batch_id` |
| Other | `tags` (via `lead_tag`), `background_notes` (the prototype's "Earlier notes"), `is_practice` bool, `merged_into_id` null, `version` |

**Constraints**
- `text_sent_at` can only move from NULL to a value, and the API refuses a second `send_text` outbox item per lead. A unique key on `outbox(lead_id, action)` where `action = 'send_text'` enforces the one-text rule in the database.

### 6.5 `person` (each human: the main person and each member)

| Field | Notes |
|---|---|
| id, public_id, lead_id | |
| role | enum(`main`, `member`) |
| first_name, last_name | |
| dob_enc | Plus `birth_year` in plain, for age and child/adult display |
| address_line1_enc, postcode | Members inherit the lead postcode unless set |
| dentally_patient_id | null |
| dentally_status | enum(`not_yet`, `pending`, `in_dentally`, `error`) |
| dentally_error, dentally_synced_at | |
| details_source | enum(`call`, `whatsapp`, `email`, `self_serve`, `claude_reply`, `staff_form`, `import`) |
| confirmed_read_back | bool |
| details_taken_by, details_taken_at | |
| version | |
| booking_appointment_ref, booking_at | Opening; mirror of Dentally, read-only |

### 6.6 `activity` (the timeline)

`id, lead_id, person_id null, at, actor_type enum(user, claude, system, patient), actor_user_id null, kind enum(call_out, call_in, whatsapp, email, text, note, details, stage, next_step, stop, reply, claude, system, question), outcome varchar(40) null, band, template_key null, number_used enum(main, alt) null, text (enc for notes and replies), meta_json, dial_id null, undo_of_activity_id null, undone_at null`

- `question` holds the "They asked…" chips: `meta_json.question_key`.

### 6.7 `dial` (call integrity)

`id, lead_id, user_id, session_id, started_at, returned_at null, outcome_activity_id null, source enum(tool_phone, tool_laptop, handset, other_phone), status enum(open, logged, no_outcome, abandoned)`

- "Dialled" counts `source ≠ other_phone`.
- "Outcome with no dial" counts outcomes whose dial has `source = other_phone`.

### 6.8 `outbox` (everything Claude must do; the tool decides, Claude delivers)

`id, lead_id null, person_id null, action enum(send_email, send_text, push_dentally, dentally_note, erase, summary_email, fetch_availability), template_key null, payload_json, idempotency_key unique, created_at, created_by, not_before, status enum(queued, claimed, done, failed, cancelled), claimed_at, lease_until, attempts, result_json, cancel_reason`

### 6.9 `flag` (Needs you, Replies to check and the exception lists)

`id, lead_id null, kind enum(ask_hamza, reply_to_check, dentally_error, missed_callback, not_reached, cant_reach, duplicate, details_differ, stop_undo_request, claude_down, retention_review, login_lockout), created_at, created_by, text, suggested_action_json, assignee enum(owner, anyone), resolved_at, resolved_by, resolution_note_enc`

### 6.10 The other tables

| Table | Fields / purpose |
|---|---|
| `change_log` | `seq BIGINT AUTO_INCREMENT, at, entity, entity_id, op, fields_json`. This is the change feed Claude reads. Rows are kept for 30 days |
| `audit` | [§10.4](#104-audit-log) |
| `template` | `key, channel enum(whatsapp, email, script, voicemail, text_record), name, use, type enum(service, marketing), subject, body, status enum(draft, approved), approved_by, approved_at, version, used_count` |
| `blocked_term` | `term, kind enum(name, phrase), added_by, added_at`. **Never** serialised to a non-owner client |
| `rule` | `key, enabled, params_json, runs enum(instant, claude, daily), locked bool, version` · `rule_fire(rule_key, lead_id, at)` for fired counts and dry runs |
| `link_token` | `lead_id, token_hash, created_at, expires_at, opened_at, used_at, sent_via` |
| `ad_metric` | `date, ad_id, ad_name, spend_pence, impressions, clicks, meta_leads, pushed_at` (unique `date + ad_id`) |
| `offline_cost` | `source, date, amount_pence, note, entered_by` |
| `claude_run` | `id, started_at, finished_at, next_expected_at, counts_json, errors_json, status` |
| `api_token` | `name, token_hash, scopes, created_at, last_used_at, revoked_at` |
| `setting` | Key-value: `calling_window_start/end` (narrow only), `practice_mode`, `booking_mode_started_at`, `release_size`, `claude_paused`, `hold_text_minutes`, `cooloff_hours` (fixed at 3, owner can raise but not lower), … |
| `lead_tag` | `lead_id, tag_key` (from `tag`: key, label, fixed bool) |
| `login_attempt` | `email_hmac, ip, at, ok` |

### 6.11 Derived values (the server computes these)

| Value | How it is computed |
|---|---|
| **needs** | Per person: `Date of birth` if no DOB; `Address` if no first line; for the household, `Family names` if placeholders > 0. This replaces the prototype's `needs[]`, which is migrated by recomputing |
| **household complete** | The main person has DOB, first line and postcode; every member has a name and DOB; and either `family_closed = 1` or named persons ≥ `form_people` |
| **placeholders** | `family_closed ? 0 : max(0, form_people − named persons)` (4+ counts as 4) |
| **is_child** | Age < 16 on today's date |
| **cool-off active** | `last_contact_at > now − 3 h`, minus the exemptions |
| **contact hours** | 08:00–21:00, Monday to Saturday, used for response-time and overdue maths |

### 6.12 Migration from the prototype (Sunday)

Prototype field → new home:

| Prototype field | New home |
|---|---|
| `name` | `lead.name`, `first_name` |
| `phone` | `phone_e164` |
| `email`, `postcode`, `source`, `ad`, `signedUp` | Same fields on `lead` |
| `familyAnswer` | `form_who_for` |
| `peopleOnForm` | `form_people` |
| `dentallyId`, `dob`, `address` | The main `person` |
| `members[]` | Member `person`s |
| `needs[]` | Recomputed |
| `tags[]` | `lead_tag` (for example "Phone not working: use email" → `phone_status = wrong` plus the tag) |
| `stage` | Mapped 1:1 |
| `followUp` | `next_step_at` (with the time if present → `callback`) |
| `owner` | `owner_user_id` |
| `attempts` | `attempts_total` and `attempts_since_reached` |
| `pendingDetails` | A `person` with `dentally_status = pending` |
| `background` | `background_notes` |
| Activity rows | `activity`, with `actor_type` user or claude |

The import runs through `POST /api/v1/import` (a one-off scope that expires on Monday at 12:00), and every row is audited as "Claude (import)".

---

## 7. Automation rules

All rules are **fixed in code**. The owner can switch the unlocked ones on or off and edit their numbers (shown as `[48▾]`). Every firing writes a `rule_fire` row, which drives the fired counts and the dry run.

- **Instant** means the server, inside the same transaction as the triggering event.
- **Claude** means an outbox item, delivered at the next hourly run.
- **Daily** means a cron job at 07:30.

### 7.1 Locked safety rules (always on; shown as "locked")

| ID | Rule | Enforced where |
|---|---|---|
| L1 | **Stop silences everything:** no call, WhatsApp, email or text from anyone, Claude included | The UI removes the buttons. The API refuses `send_*` and `claim` for stopped channels (`422 stop_on`). The outbox is cancelled when Stop is set |
| L2 | **Calls, WhatsApp and texts only 08:00–21:00 UK time** (the owner can narrow it); **texts on a Sunday only from 11:00** (Hamza's rule, CONTRACT M41: enforced when Claude claims a text; the person page's "will send the text after …" line names that time, "after 11:00 on Sunday" on a Saturday night, M42). Emails from Claude also follow the window, except the confirmation email straight after a sign-up | The server clock (Europe/London) on claim, dial, the WhatsApp offer and `outbox.claim` for `send_text` |
| L3 | **One opener text per person** (sent by the sign-up form; "she already got the opener"). **Staff texts** (14 Nov decision) only through Claude and Dentally: max 160 plain characters, the wording rule, one waiting at a time, 3 per person unless the owner overrides | A unique key on `send_text` and write-once `text_sent_at` for the opener. Staff texts (`staff_text`) are checked when queued and again at claim (`KD\Domain\Texts`): Stop, wrong number, landline, Phone not working, Not going ahead, in Dentally, the words. The server never sends anything itself |
| L4 | **At most 2 call tries per person per day; one voicemail; no follow-ups on Sundays** | The queue and outcome logic |
| L5 | **A 3-hour cool-off across all channels** (exemptions in D9) | The queue and the WhatsApp offer (a warning, not a block, for WhatsApp) |
| L6 | **No bulk messaging of any kind** | No such endpoint exists |
| L7 | **Nothing about any other practice or group is ever shown to staff** | The blocklist stays server-side, Dentally is filtered by site on Claude's side, and there is no site or location switcher |

### 7.2 Switchable rules (trigger → action)

| ID | When | Then | Runs | Default |
|---|---|---|---|---|
| R1 | Claude creates a lead (upsert, new) | Stage New; `link_token` created; outbox `send_email` C1 (first email with link) with `not_before = now`; outbox `send_text` T1 with `not_before = text_hold_until` or now (see R2), unless landline, `text_skip` or Stop. **Amended 14 Nov ("she already got the opener"):** the sign-up form's own script texts and emails every sign-up at once, so R1 queues **no text** (it takes the one-text slot) and C1 only when the form's email did not go and no other sign-up with the same mobile or email had an opener (CONTRACT §12.2.4) | Instant → Claude | on |
| R2 | R1 fires **during staffed hours, or within the hour before a rostered shift starts** | `text_hold_until = max(created_at, shift_start) + [60▾] min`; next step `ring` due at `max(now, shift_start)`. The lead goes to queue tier T2 | Instant | on |
| R3 | A details save makes the household complete **before** `send_text` is claimed | `text_skip = 1`, and the `send_text` outbox item is cancelled ("Not needed: details taken") | Instant | on (locked to R2) |
| R4 | Claude reports the first email and text as sent (or the text skipped), and the lead is **still in New** with no staff-set next step | Stage → Waiting for reply; next step `ring` at +[48▾] h, moved to the next working day if it lands on a Sunday. If staff have already tried (the stage is To call or later), R4 changes nothing | Instant | on |
| R5 | Next step `ring` falls due for a lead in Waiting for reply | Stage → To call | Instant (evaluated on read and by cron every 5 min) | on |
| R6 | No answer number 3 (`attempts_since_reached = 3`), with an email, and E1 not yet sent | outbox `send_email` E1 (with link) | Claude | on |
| R7 | No answer number 5 | Stage → Waiting for reply, next step none, `not_reached` flag | Instant | on |
| R8 | A person saved with details (any source) | `dentally_status = pending`; outbox `push_dentally` | Instant → Claude | on (locked) |
| R9 | Claude reports a Dentally error | `dentally_error` flag; Dentally errors list | Instant | on (locked) |
| R10 | Outcome Wrong number | Email: outbox `send_email` E2. No email and no other contact: `cant_reach` flag | Claude / Instant | on |
| R11 | Call-back time −10 / +15 / +30 min with no outcome | Reminder / Late / `missed_callback` flag | Cron, every minute | on |
| R12 | Claude posts a reply | Complete details: pending → R8. STOP: Stop (L1). Otherwise: `reply_to_check` flag with a suggestion | Instant | on (locked) |
| R13 | Self-serve link submitted | Persons pending → R8; stage update; next step cleared | Instant | on (locked) |
| R14 | Already texted without a link, still incomplete, and E4 not sent | outbox `send_email` E4 (your details link), once | One-off on Tue 17 Nov, then Claude | on |
| R15 | Lead in Not going ahead for [6▾] months | `retention_review` flag: "Erase or keep?" | Daily | on |
| R16 | 12 months after `booking_mode_started_at`, for anyone not booked or attended | Erase (owner confirms in bulk; Claude mirrors it) | Daily | on (locked once set) |
| R17 | No `claude_run` start in 75 min, inside 07:00–22:00 | `claude_down` flag; the heartbeat goes red | Cron | on (locked) |
| R18 | Lead created or contact changed, and a duplicate key matches | `duplicate` flag | Instant | on |
| R19 | 18:00 every day | outbox `summary_email` to Hamza ([§9.4](#94-the-6pm-summary-email)) | Claude (the 18:00 run) | on |
| R20 | Got details leaves family owed | Next step `whatsapp` W2 at +2 working days | Instant | on |
| R21 | A Facebook/Instagram instant-form sign-up reaches Lead Desk through Meta's webhook (or the 5-minute safety check) **(15 Nov, META_INTEGRATION Phase A)** | In the tracker, usually within 2 minutes, as a normal sign-up (R1 with the sheet's opener assumed: no text, no C1; the sheet still sends the welcome text and email). Only while the owner's **Instant sign-ups** switch is on | Instant (the minute cron) | on (the switch itself is off until set up) |
| P1 | **Pause all Claude messages** (an owner switch, needing a code) | `outbox.claim` returns no `send_*` items. `push_dentally` and notes still flow | – | off |

**Dry run:** before switching a rule on or off, the owner sees "would have fired N times in the last 7 days [See who]". It is computed from `rule_fire`, plus a replay of the trigger condition over the last 7 days.

---

## 8. Claude sync contract

### 8.1 Principles

1. **The tool decides, Claude delivers.**
   - Claude never decides on its own to text, email or call someone.
   - It sends only what the tool has put in the **outbox**.
   - The tool re-checks every house rule at claim time.
   - The one exception is the initial sign-up import, which Claude creates through upsert. Its first contact is still created by the tool's rule R1.
2. **Everything is idempotent.**
   - Every write carries an `Idempotency-Key` header.
   - Upserts match on stable keys.
   - Replaying a run does nothing twice.
3. **Claude is a user called "Claude".**
   - It uses one scoped API token.
   - Every write is audited with `actor_type = claude`.
   - Its actions show as ◆ Claude.
4. **Field ownership is explicit** ([§8.5](#85-field-ownership-and-conflicts)), so humans and Claude never overwrite each other silently.
5. **The Meta exception (15 Nov; META_INTEGRATION §1.3, CONTRACT §17).** The server itself talks to Meta, and only to Meta: a webhook carries only ids, so the server reads each Facebook/Instagram form sign-up from Graph v27.0 within the minute, and, only if the owner switches "Share lead quality with Meta" on, tells Meta each sign-up's stage by Meta's own lead id (never a name, number, email, date of birth or address). It is contained: one client class builds Graph URLs and one transport file opens connections (the lint enforces both); **nothing replies by itself**; no message is ever sent to a patient from the server (chats are a later phase); off production nothing leaves the server; Claude never holds Meta tokens and keeps its sheet → Dentally → Lead Desk job as the backstop. Email, texts and Dentally stay "the tool decides, Claude delivers".

### 8.2 Authentication and scopes

- `Authorization: Bearer <token>`. The token is stored hashed, and is rotatable and revocable in Settings › Claude & API. It only works over HTTPS.
- **Scopes:**

| Scope | Allows |
|---|---|
| `leads:write` | Upsert, contact changes |
| `leads:read` | Read leads |
| `details:write` | Pending details from replies |
| `dentally:write` | Per-person status |
| `outbox:run` | Claim, complete, fail |
| `replies:write` | Post replies |
| `stop:write` | Set Stop |
| `metrics:write` | Ad metrics |
| `runs:write` | Heartbeat |
| `import:write` | One-off; expires Mon 16 Nov 12:00 |
| `erase:run` | Erasures |

- **A separate intake token** (rest of week 1, SHOULD) has only `intake:create`. It is for the website form's Apps Script, so sign-ups arrive within minutes rather than at the next hourly run. Claude still owns the sheet and Dentally.
- **Rate limit:** 600 requests per 10 minutes per token.

### 8.3 Endpoints (functional; JSON; base `/api/v1`)

| Method and path | Purpose | Key fields and behaviour |
|---|---|---|
| `POST /runs` · `POST /runs/{id}/finish` | Heartbeat, start and finish | Start returns the **run settings**: `paused`, `calling_window`, `staffed_now`, `hold_text_minutes`, the template texts for C1/T1/E1–E4 (approved versions), and the server time. Finish takes `counts`, `errors[]` and `next_expected_at` |
| `POST /leads:upsert` (batch of up to 100) | New sign-ups and sheet sync | Match order: `meta_lead_id` → `sheet_row` → `phone_e164` → `email_hmac`. Returns `{id, result: created\|updated\|duplicate_suspected}`. A create fires R1 and R18. An update follows [§8.5](#85-field-ownership-and-conflicts) |
| `GET /changes?since={seq}&limit=500` | The change feed | `[{seq, at, entity: lead\|person\|stop\|outbox\|erase, id, op, fields}]` plus `next`. Claude stores the cursor. The feed holds 30 days |
| `POST /outbox/claim {limit, actions[]}` | Get work | Returns items with a 15-minute lease. **At claim time the server re-checks** Stop, the window (texts, and emails other than C1), pause, the one-text rule, landline and `text_skip`. Items blocked by Stop, the one-text rule, a landline or `text_skip` are returned as `cancelled` with a `cancel_reason` and are never sent. Items blocked only by the window or by Pause are **deferred** (they stay queued, with `not_before` moved to the next allowed time) and are not returned. Fully rendered message bodies (merge fields filled) are included |
| `POST /outbox/{id}/complete {result, sent_at, provider_ref}` | Report done | Sets `text_sent_at`, `first_email_sent_at` and `last_contact_*` as appropriate, then fires R4 |
| `POST /outbox/{id}/fail {error, retryable}` | Report failure | After 3 failures: a flag on Needs you |
| `POST /persons/{id}/dentally {status, patient_id?, error?}` | Dentally result | `in_dentally` or `error`. Only Claude may set these |
| `POST /leads/{id}/contact-events {kind: email_bounced\|text_failed\|..., at}` | Delivery problems | A bounce → `email_status = bounced` |
| `POST /leads/{id}/replies {channel, received_at, text, reading, extracted?, suggested_action?}` | Inbound replies | `extracted` may hold `persons[{first_name,last_name,dob,address_line1,postcode}]` → pending (R12). `reading: stop` → Stop |
| `POST /leads/{id}/stop {channels, how:'sms'\|'email', note}` | STOP replies | Same effect as staff Stop |
| `POST /ad-metrics [{date, ad_id, ad_name, spend_pence, impressions, clicks, meta_leads}]` | Spend | Upsert per `date + ad_id`. Pushed once a day after 07:00, and Meta's lag is shown as "as of" |
| `GET /dentally/availability` (opening) | Relay of free slots | Claude fills it with `PUT` at each run, or the tool reads it directly once verified |
| `POST /import` | Sunday migration | Leads, persons and activity with their original timestamps |
| `POST /erasures/{id}/complete` | Mirror of an erase | Claude confirms that it has removed the person from the sheet and has noted or archived them in Dentally per policy |

**Errors** use problem+json:
- `400` invalid
- `401`/`403` scope
- `409` version or idempotency conflict
- `422` rule refusal, with a `code`: `stop_on`, `outside_window`, `text_already_used`, `landline`, `paused`, `cooloff`
- `429` rate limit

### 8.4 Event semantics

- **Times** are ISO-8601 with an offset. The server stores UTC.
- `sent_at` is when the provider accepted the message. The cool-off runs from it.
- **Retries after a crash:** if Claude crashes after sending but before `complete`, it must check its own sent log (the Gmail sent folder, or the SMS provider's message list) for the item's `idempotency_key` before re-sending.
  - Emails carry the key in a header (`X-KD-Outbox`).
  - Texts carry it in the provider's client reference.

### 8.5 Field ownership and conflicts

| Fields | Who may write | Rule |
|---|---|---|
| Form answers, source, ad, signed-up time | Claude (create); staff (fix) | Claude updates fill **blank** fields only. A changed non-blank value becomes a `details_differ`-style flag |
| Phone, email | Staff; Claude (from a reply that says "my new number is…") | A Claude change → the history shows "◆ Claude updated the phone from a reply", and the old value is kept |
| DOB, address, family | Staff, self-serve, Claude (reply) | All go to `pending`. If the person is already `in_dentally` with different values, a `details_differ` flag is raised and staff choose |
| `dentally_patient_id`, `dentally_status`, `dentally_error` | **Claude only** | |
| Stage, next step, attempts | **The tool's rules only** | Claude posts events; it never sets a stage. The import is the exception |
| Stop | Anyone sets; **only the owner clears** | |
| `text_sent_at` | Claude, once | Write-once |

### 8.6 What Claude must do on every hourly run

1. `POST /runs`. If `paused`, skip every `send_*` step.
2. **New sign-ups** from the Google Sheet (fed by the Meta form, the website and the QR codes) → `POST /leads:upsert`. During staffed hours the tool itself holds the text (R2). Claude simply claims what the outbox gives it.
3. `GET /changes` → mirror Stop to Dentally notes, prepare Dentally pushes and erasures.
4. `POST /outbox/claim` for `push_dentally` and `dentally_note` → Dentally (**this site only**) → `POST /persons/{id}/dentally` → `complete`.
5. Read the info@ inbox (and any reply-capable SMS) → `POST /leads/{id}/replies` for each reply to a lead.
6. `POST /outbox/claim` for `send_email`, `send_text` and `staff_text` → send (staff texts with Dentally's SMS API to `payload.dentally_patient_id`, exactly `payload.body`) → `complete` (for a staff text with Dentally's SMS id as `provider_ref`) or `fail` (for a staff text with a `reason`). **Never send anything that wasn't claimed.** Staff texts are claimed by the quick checks too (every ~15 minutes, 08:00–21:00); outside those hours the claim gives none.
7. Once a day: `POST /ad-metrics`. At the 18:00 run: claim `summary_email` and send it from info@.
8. `POST /runs/{id}/finish` with the counts.

Steps 4 and 6 may repeat at the end of a run, to clear items created during it.

### 8.7 Keeping the Google Sheet in step

The tracker becomes **the source of truth** for stage, next steps and details. The sheet stays as Claude's import log and Hamza's familiar backup view.
- Claude writes the tracker stage into the sheet's Status column on each run, using the same words ("Waiting for reply", "On the list"). DO NOT CONTACT stays in sync with Stop.
- Staff stop editing the sheet from Monday 08:00, when the prototype goes read-only ([§14.1](#141-monday-16-november-release-1)).

---

## 9. Reports and KPIs

**Shared rules**
- Money is owner-only.
- **Contact hours** are 08:00–21:00, Monday to Saturday. "Overdue" and response times count contact hours only, so overnight replies don't make anyone look slow.
- Every figure links to the records behind it.
- **"Today"** means since 00:00 UK time. Daytime comparisons are always with the **same clock time yesterday**.
- The Practice Patient, merged records and erased records are excluded from everything.

### 9.1 Waiting-list KPIs

| KPI | Definition | Where |
|---|---|---|
| **Sign-ups** | Leads created (`signed_up_at`), all sources, manual adds included | Overview tile 1, Numbers |
| **People incl. family** | Main persons + named members + placeholders, for leads not in Not going ahead and without a full Stop | Numbers, Board header |
| **% people complete in Dentally** | Persons with all required details **and** `dentally_status = in_dentally` ÷ all people (placeholders included). Required details: DOB, first line and postcode for the main person; name and DOB for a member. The figure can't flatter itself | Overview tile 3 |
| **Households complete** | Leads where the household is complete ([§6.11](#611-derived-values-the-server-computes-these)) ÷ leads not lost | Numbers |
| **£ per sign-up (paid)** | Meta spend pushed by Claude for the period ÷ Facebook + Instagram sign-ups attributed to those ads in the period. A "blended" figure (÷ all sign-ups) appears in Numbers only, and is labelled | Overview tile 2 (sub-line), Ads |
| **£ per complete person (headline)** | Per ad: its spend to date ÷ the people from its sign-ups who are now complete in Dentally. Cohort-based and labelled **"so far"**. Leaflet and banner use hand-entered print costs | Overview tile 2, Ads |
| **Reply response time** | Median contact-hours minutes from a reply arriving (Claude's `received_at`) to the first staff action on that lead. The oldest open reply is shown too | Overview tile 4 |
| **First human contact** | Median contact-hours time from `signed_up_at` to the first staff dial or WhatsApp | Numbers |
| **Claude first touch ≤ 1 h** | % of leads whose first email was sent within 60 minutes of sign-up | Numbers › Speed |
| **Sign-up → complete** | Median days from sign-up to household complete | Numbers |
| **Dialled** | `dial` rows with `source ≠ other_phone` and `status ≠ abandoned` | Team, My day |
| **Reached** | Outcomes Call back, Got details, Prefers messages, Not interested or They said stop, plus inbound calls. **Reach rate** = reached ÷ dialled | Team, Numbers |
| **Details taken (people)** | Persons saved with details by that user that day (`details_taken_by`) | Team, My day |
| **Call-backs kept** | Call-backs due in the period with an outcome by the assignee within −10 to +30 min ÷ call-backs due | Team, Follow-ups |
| **Missed call-backs** | Call-backs with no outcome by +30 min | Needs you, Team, 6pm email |
| **Overdue** | Next steps whose time has passed, by more than 30 contact-hour minutes for timed ones, or by the end of the band for banded ones, with no logged action since. Grouped by assignee, with **Unassigned** as its own row | Follow-ups, Team |
| **Dialled, no outcome** | Dials still `no_outcome` after 10 minutes | Team, "Finish these" |
| **Outcome with no dial** | Outcomes logged with `source = other_phone`. Neutral; she gave the reason | Team |
| **Skips** | Count and reasons | Team |
| **Sensitive views** | DOB and address "Show" events per user | Team, Audit |
| **Texts skipped** | `text_skip = 1` leads (details taken before the text went). Money saved = skipped × the cost per text (owner enters it in Settings) | Numbers |
| **Self-serve link** | Sent (tokens delivered) · opened (`opened_at`) · finished (`used_at`) · completion % · **calls saved** = finished × average dials per completed person over the last 14 days | Overview footer, Numbers |
| **Best time to ring** | Reach rate per hour × weekday. Cells with fewer than 10 dials are greyed as "not enough calls yet" | Numbers |
| **Stage ageing** | Leads per stage by days in stage: 0–1, 2–3, 4–7, 7+ | Numbers, Board badges |
| **Data health** | Dentally errors · possible duplicates · invalid phones · landlines · first lines without a house number or name · more than 3 days "✓ Saved" · no consent record | Numbers › Data quality |

### 9.2 Capacity and backlog (the "do I need more hours?" gauge)

| Term | Definition |
|---|---|
| `min_per_attempt` | Rolling 7-day median of (outcome time − dial start) + 0.5 min for logging. The default is 2.5 until there are 50 dials |
| **Today: need** | (people due in the rest of today in tiers T1–T4) × `min_per_attempt` |
| **Today: have** | The remaining rostered minutes today, summed over the staff on shift |
| **Gauge** | "38 to ring ≈ 3h 10m · shift time left 2h 30m · ▲ about 40 min over", or "✓ fits, 1h spare" |
| **7-day: inflow per day** | 7-day average of sign-ups × (1 − the share completed without any call, over 14 days) × average dials per completed person |
| **7-day: capacity per day** | Average rostered minutes per working day ÷ `min_per_attempt` |
| **7-day: backlog** | People due in the next 7 days |
| **7-day: forecast** | If capacity > inflow: "clears in {backlog ÷ (capacity − inflow)} days". Otherwise: **"won't clear at this pace: add about {(inflow − capacity) × min_per_attempt ÷ 60} shift-hours a day, or push the details link"** |

**At opening** the same gauge compares the daily release size with Dentally's free slots.

### 9.3 Booking-mode KPIs (after the switch)

| KPI | Definition |
|---|---|
| **People booked today** | Persons whose Dentally appointment was made today through Book next |
| **£ per booked patient** | Spend to date ÷ people booked so far |
| **% of diary filled, next 14 days** | Booked new-patient slots ÷ all new-patient slots (from Dentally) |
| **Release → booked** | Median days from `released_at` to booked |
| **No-show rate** | No-shows ÷ attended + no-shows (from Dentally) |
| **Rebook list** | Size and age |

### 9.4 The 6pm summary email

**Delivery**
- Rule R19 queues it, and Claude sends it from info@ to Hamza at the 18:00 run.
- **It contains counts and initials only:** no phone number, DOB, address or full name.
- Every item links into the tool, so a login is needed to see more.

```
Subject: Kirkcaldy Team · Mon 16 Nov · 37 sign-ups · 31 dialled · 9 people complete
Sign-ups 37 (Ad A 24, Ad B 7, website 4, leaflet 2) · spend £128 · £4.10 per paid sign-up
People complete 81% (+4 pts) · £4.20 per complete person so far · Dentally errors 1
Amy: dialled 52, reached 23, details 14 people, call-backs 7 of 8 kept (missed K.D. 13:30)
Still waiting: 2 replies (oldest 3h) · overdue 5 (Amy 3, unassigned 2) · Stops set today 1
Claude: 13 of 13 runs OK · texts 30 sent, 7 skipped (details taken first)
Tomorrow: 42 due · 6 call-backs booked (first 09:00) · Queue: won't clear at this pace (+1.5 h/day)
Audit chain: intact · head 3f9c…a21e
Open the tracker: https://team.kirkcaldydental.co.uk/#/overview
```

---

## 10. Roles, permissions, security and audit log

### 10.1 Roles and permissions

| Can… | Owner | Reception | Claude (token) |
|---|---|---|---|
| See every lead, search, log outcomes, add notes | ✓ | ✓ | read via the feed and `leads:read` |
| Claim Ring next / Book next | ✓ | ✓ | – |
| Reveal a full DOB or address (logged) | ✓ | ✓ (counted in Team) | ✓ (logged as Claude) |
| Add details, add or move a family member, change stage within the guards | ✓ | ✓ | pending details only |
| Add someone (They rang us, walk-in) | ✓ | ✓ | upsert |
| Set Stop | ✓ | ✓ | ✓ (STOP replies) |
| **Undo Stop** | ✓ (reason + code) | – | – |
| Break someone else's lock | ✓ (logged) | – | – |
| Resolve Needs you flags, answer Ask Hamza | ✓ | Replies to check, Finish these and their own call-backs only | – |
| Merge duplicates, turn a sign-up into a family member | ✓ | – (Ask Hamza to merge) | proposes only (the duplicate flag) |
| Bulk assign / move / set next step | ✓ | – | – |
| Save Lists | ✓ | – | – |
| Edit templates, script, voicemail, **blocked names** | ✓ | – (read approved templates; never the blocked names) | reads approved templates |
| Rule switches and numbers, Pause all Claude messages | ✓ (code for Pause) | read only | – |
| Practice mode switch (booking) | ✓ (2FA) | – | – |
| Money: spend, £/sign-up, £/complete person, costs | ✓ | – | writes ad metrics |
| Other staff's activity (Team), By person | ✓ | own figures only (My day / My week) | – |
| Audit log | ✓ | – | – |
| Export (logged, with a reason) | ✓ | – | – |
| Erase person | ✓ (typed confirmation + code) | – | mirrors it |
| Users, invites, resets, shifts, calling hours (narrow only), API tokens | ✓ | own account only | – |
| Reset the Practice Patient | ✓ | – | – |

Permissions live in `role_permission (role, permission)`. The UI hides what a role can't do, and **the API checks every permission again on the server.**

### 10.2 Authentication and sessions

**Passwords and 2FA**
- Passwords use `password_hash(PASSWORD_ARGON2ID)`. Minimum 12 characters, checked against a local list of common passwords.
- **Owner TOTP 2FA: one switch, off for now (15 Nov).** The owner: "Forget all this two factor right, that can be done later. I just want it live for the caller." The setting `owner_2fa_required` decides it (CONTRACT §2.1):
  - **Off** (a fresh install, whether Hamza pressed **Skip for now** on the installer's 2-step page or set his code up): an owner without a code signs in with email and password. Anyone who has turned the code on is **always** asked for it; an owner can't turn their own code off.
  - **On** (Settings › My account › **Ask every owner for the code**, with the password or code; logged): as originally specified, every owner must have the code. An owner without one is taken to the set-up at once (or at the next sign-in), never locked out, and nobody can be made an owner until they have a code.
  - The code's own default is **on** (a missing setting counts as on), so the switch can only be off because the installer or the owner said so.
- For reception 2FA is optional on Monday and recommended from week 2.
- **Hardening (17 Nov, security plan B5; CONTRACT M35):**
  - Once someone's code is on, a **re-auth takes only the code**, never the password alone (a password can be watched or reused).
  - **Setting up or moving the code needs a re-auth first**, so someone who steals a signed-in session can't put the code on their own phone. A fresh sign-in counts as that re-auth for 5 minutes.
  - **Ten recovery codes** (12 digits each, single use) are shown once when the code is turned on: on the installer's last page, and in a box to close in the app (moving to a new phone gives new ones). Each works once in place of the 6-digit code, at sign-in or a re-auth. Using one is logged and tells the owner. Only a keyed hash of each is stored.
  - Lost phone: sign in with a recovery code, then **Move to a new phone**. For someone else, the owner's `reset-2fa` (API; for reception, **Switch to one-tap link** does it in the app). For a locked-out owner with no codes left: `php app/reset-2fa.php <email> --yes` on the server (DEPLOY).
  - A wrong current password on **Change password** counts like a wrong re-auth: the 5th signs that session out.

**No-password links (16 Nov, CONTRACT §2.2 and M30).** The owner: "I don't even want there to be a password… Just make the data secure, make it encrypted." He chose one-tap links for the caller, the IT person and the cousin:
- Each person gets their own link from Team & logins. It works once and dies after 24 hours; a new link stops the old one.
- The device that taps it stays signed in for **90 days** (not sliding), and signs itself out after **30 days without use**. Both are settings that, lowered, apply at once.
- **No idle lock** on these devices (there is no password to unlock with). The phone's own lock is the protection: the person confirms it when they tap, and it is logged.
- Re-auth is impossible on a link device: anything that would ask for a password says "Only Hamza can do this. Ask Hamza."
- **Reception permissions only**, whatever the role says; owners keep a password because they can see and change everything.
- The owner is told about each new device (a flag) and can sign out one device or all of them with one tap. At most 5 devices per person.
- A browser where someone is already signed in never uses a link up.
- The Monday passphrase fallback is not needed: TOTP is built.

**Sign-in limits**
- 5 failures in 15 minutes locks the account for 15 minutes and raises a `login_lockout` flag.
- There is also a per-IP limit of 20 per 15 minutes.
- An unknown email, a one-tap-link person and a wrong password all take the same time (the password check always runs).

**Owner alerts (17 Nov, security plan B6; CONTRACT M36).** Hamza gets a flag when: an API token is made; a login is added or made an owner; someone signs in with a password on a device or connection not seen before (one-tap links already flag each new device); Claude's token is used from a new connection; a token is 14 days from its end; a recovery code is used. Every token permission ends after 90 days (Rotate starts a new term). Changing an owner's password also turns off Claude's token (not the website form's): after a suspected break-in one change shuts everything; Claude then needs a new token.

**Bulk reads (17 Nov, security plan B8; CONTRACT M38).** Each staff member (not each sign-in) has a read budget for People, search, a person's page, Show, the board and Hidden right now: 600 requests in 10 minutes, and 600 different people shown in an hour (a screen re-reading the same people costs nothing more). Normal work stays well below both; someone paging through every sign-up is paused until the window ends and Hamza gets a `bulk_access` flag. Over 1,000 different people in a day Hamza is told, without pausing anyone. Claude can read someone's details only while a Dentally job for them is waiting, and at most 300 a day.

**Sessions**
- Server-side, with a cookie `__Host-kd` marked `Secure; HttpOnly; SameSite=Strict; Path=/`.
- Absolute lifetime 12 hours.
- **Idle lock after 30 minutes:** a cream curtain asks for the password. Passkeys arrive in week 3.

**Re-authentication** (password or code) is required for:
- export
- erase
- undo Stop
- Pause Claude
- the practice-mode switch
- changing blocked names
- creating invite or reset links

**Requests:** every write carries a CSRF token in a header, plus an Origin check.

**Invites and resets** are links made by the owner, single use, 24 hours. The server never sends email.

**Handset pairing** uses a 2-minute code shown as a QR code. The handset session is limited to `GET /api/me/active`, dial and outcome on the paired user's lock.

### 10.3 Platform security

**HTTPS**
- HTTPS only. The redirect has no exception for an `X-Forwarded-Proto` header (only the client could send one).
- HSTS: `max-age=31536000`.

**Headers (`.htaccess`)**
- `Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'`
- `Referrer-Policy: same-origin` (2 Dec; was no-referrer, which made browsers send `Origin: null` on the installer's form POST), so tokens and `wa.me` links never leak a referrer to another site
- `X-Content-Type-Options: nosniff`
- `Permissions-Policy: camera=(), microphone=(), geolocation=()`
- `X-Robots-Tag: noindex, nofollow`, plus a `robots.txt` that disallows everything

**No third parties:** no third-party scripts, fonts, analytics or CDNs. Fonts are self-hosted woff2.

**Files on the server**
- Code, `config/`, `storage/` and `vendor/` sit **outside `public_html`**.
- `.htaccess` denies dotfiles, `*.sql`, `*.log`, `*.php` (except the front controllers) and `*.json` (except the manifest).
- PHP `display_errors=Off`. Logs carry IDs, never patient values. PHP's own errors go to `storage/logs/php-error.log` (`.user.ini` and `bootstrap.php`), never a file next to a script, and `.htaccess` denies any file named `error_log`; stack traces carry no argument values (`zend.exception_ignore_args`). The daily job renames `php-error.log` to `php-error-YYYY-MM-DD.log` and deletes logs older than 60 days.
- `KD_CONFIG_DIR`, `KD_STORAGE_DIR`, `KD_APP_DIR` and `KD_INSTALL_ENV` (local dev and tests) are ignored by the web server and over a production install.
- The installer locks itself with `config/installed.lock` when it finishes; with `secret.php` present, a database it can't read counts as installed. A production install refuses to run without Argon2id.

**Data at rest**
- Sensitive fields are encrypted, with blind indexes for exact search ([§6](#6-data-model)). Dentally's and Claude's error text is encrypted too (it can name a patient), and so are the short notes staff type (next step, call-back, Stop, Not going ahead, the other contact's name, a flag's note).
- Search text is sent in a POST body, never in an address, so it is not in the access logs or the browser history.
- A value that won't decrypt shows "(unreadable)" on its screen and raises one owner flag, instead of breaking the page.
- Backups: Hostinger's daily backups, plus (from week 3) a weekly encrypted dump that Claude puts in the owner's Google Drive. The key is held by the owner.

**Data in the browser**
- The service worker caches **the app shell only**. Patient data is never in `localStorage`, IndexedDB or the cache. Logout clears everything.
- A password sign-in's cookie ends when the browser closes (no lifetime on it); the server enforces the 12 hours and the 30-minute lock.
- While the idle curtain is up, nothing else is in the page: every screen is unmounted and the in-memory cache cleared, and the screens load again after Unlock.
- Name, other-contact and note fields have `autocomplete="off"`.
- Notifications (week 3) never contain a name, number or DOB: "Call-back due in 10 min", "2 replies to check".

**Single practice:** the Dentally site filter is applied on Claude's side, and the tool has **no site or location concept at all**, so it can't show another practice's patients.

### 10.4 Audit log

**The table**
- `audit(seq BIGINT PK, at, actor_type, actor_id, session_id, ip, user_agent, action, entity, entity_id, before_json, after_json, reason, ctx_json, prev_hash CHAR(64), hash CHAR(64))`
- **An allow-list (17 Nov):** only values of allow-listed keys (ids, codes, counts, times, switches, setting values) are written readable into `before_json` or `after_json`, checked at every depth. Every other value, personal or simply not on the list, is replaced by a reference to `audit_value(seq, field, before_enc, after_enc, value_hash)`, where `field` is the key's path. A key on neither list is logged (`audit_unclassified`) and the test suite fails on it. Free text under a "code" key (a reason, a cancel reason) is encrypted too.
- **The request context is encrypted too:** the reason, the IP address and the browser go into `audit_value` as `@reason`, `@ip` and `@user_agent`; `ctx_json` keeps only their hashes, and the plain `ip`, `user_agent` and `reason` columns stay empty (they are filled only on rows written before 17 Nov). The owner's viewer shows the reason decrypted.

**Hash chain**
- `hash = HMAC-SHA-256(chain key, "kd-audit-v3" ‖ prev_hash ‖ seq ‖ at ‖ actor ‖ session_id ‖ action ‖ entity ‖ entity_id ‖ canonical(before_json) ‖ canonical(after_json) ‖ canonical(ctx_json))`. The chain key is a subkey of the hmac key in `config/secret.php`, never in the database. Rows written before 17 Nov keep the `kd-audit-v2` parts (with ip, user agent and reason) and still verify.
- Because the chain covers the value **hashes**, erasing a person deletes their `audit_value` rows (their reasons included; the staff member's IP and browser stay) and the chain still verifies.
- Audit rows can't be rewritten, so go-live is a fresh install with this format: no test-era plain value stays in the chain.

**What is logged**

| Area | Events |
|---|---|
| Access | Login (ok and fail), lockout, logout, session revoke, 2FA changes, invite and reset links made and used, rules-card acknowledged, handset paired |
| Writes | Every write to lead, person, next step, stage, outcome, note, tag, Stop and unstop, merge, member move, template, blocked term, rule, setting, shift or user, by staff or Claude |
| Sensitive | `view_sensitive` (a DOB or address Show), export (with reason and whether DOBs were included), erase, lock break, practice-mode switch, Pause and unpause Claude, import rows |

**Append-only**
- No update or delete path exists in the code.
- Where hPanel allows it, the app's database user has `INSERT, SELECT` only on `audit` and `audit_value`. A separate maintenance user does erasures.

**Verification**
- A daily job at 07:30 recomputes the chain and raises a flag if it is broken.
- **The head hash is printed in the 6pm email**, so a direct edit to the database shows up.

**Viewer (owner)**
- Monday: a basic table (time, who, action, record, change).
- Week 3: filters (person, action, record, dates), a before → after diff (old value struck through in ink-2, new value in ink) and a **Verify** button.

### 10.5 Retention and erasure

**What the privacy notice says** (site/privacy.html): "We keep this information for up to 12 months after we open, or until you ask us to remove it."

| Rule | What happens |
|---|---|
| **Not going ahead** | At +6 months, a `retention_review` flag: "Erase or keep?" (owner) |
| **Hard limit** | 12 months after `booking_mode_started_at`, anyone not booked or attended is erased (R16). The owner confirms in bulk |
| **Erase person** (owner; typed confirmation + code) | **Built 17 Nov (security plan B7, CONTRACT §9.30–9.31, M37).** On the person page, **Export or erase**: typing their name erases the sign-up, everyone on it and any older record merged into it. Every personal value is blanked (names become "(erased)"), history keeps its times and outcomes without the words, waiting messages are cancelled, `/d` links, their encrypted audit values and Claude's stored replies naming them are deleted, and counts stay right. The Meta lead id and sheet row are kept so nothing recreates them. One family member can be erased on their own: type their first name in the same box. In the sign-up sheet the owner clears the erased person's row (never deletes it, which would renumber the rows below). **Claude's half (removing the sheet row, noting Dentally) is week 3**: until then the answer lists Hamza's own steps (DEPLOY "Erasing someone") |
| **Give someone their data** (owner; code; a reason) | **Built 17 Nov (B7, §9.32).** **Export or erase** → type EXPORT: a file of everything held on the sign-up and its people, decrypted, never cached (older sign-ups merged into it, flags and their notes, undone history, details waiting to be confirmed, Dentally's error, the earlier values the audit log holds); the export is logged with the reason. It covers the whole household: for one family member's request the owner removes the others before sending |
| **Patients** | Once someone is a patient in Dentally, Dentally's record-keeping rules apply, not this tool's |
| **Meta records** (15 Nov, META_INTEGRATION §7.6) | Erasing someone with a Meta lead id keeps only the lead id, marked `erased` (at least 90 days, so neither the webhook, the 5-minute check nor Claude's sheet row recreates her), deletes the webhook receipts for her and every lead-quality event (queued or sent). The erase flow calls `Meta\Erasure::forLead`; the minute cron also sweeps any erasure. The owner deletes the lead in Meta's Leads Center himself (a checklist item) |

---

## 11. Visual system

> **§11 now follows "Paper & Jewel"** (Direction A of the design review, approved by Hamza on 15 Nov 2026). The full spec, the token table with contrast figures and the departures from the mockups are in [`web/PREMIUM.md`](web/PREMIUM.md); the exact shipped values are in `web/src/styles/tokens.css` and `app.css`. Where the token block in §11.2 differs from `tokens.css`, `tokens.css` wins. The rules in §11.1 (glyph + word, no amber) are unchanged; the gold rule became **one gold fill, fine gold accents** on 15 Nov at Hamza's request ([`web/GOLD.md`](web/GOLD.md)). Fix pass (15 Nov), now part of the rules:
> - **Focus** is a 2px `--ink` outline 2px off the edge over a 2px paper gap, so a component's own shadow (the jewel, the Ring next card, tiles) can never cancel it. Inside a clipped list box (`.rows`) the ring is drawn inside the row.
> - **`--ink-3`** (placeholders, the DOB "/", chevrons) is #736C60 light / #9D978B dark: 4.6:1 or better on every surface it sits on.
> - **Pressed two-way filters** are bold with an `--ink-2` outline (never the fill alone). **Hover fills** apply only on devices that hover.
> - **Skeletons** reuse the page's own layout classes (`today-grid`, `person-cols`, `tiles`, `ov-grid`, the call columns), so nothing jumps when data arrives.

### 11.1 Rules

1. **One gold fill, fine gold accents** (Hamza, 15 Nov: "I want gold in there"; recipe and contrast in [`web/GOLD.md`](web/GOLD.md)).
   - **The fill.** Solid polished gold is only ever the fill of the one main action on a screen: Ring next (Today), Call (call screen), Save (sheets), the suggestion on the **first** card in Replies to check (later cards use secondary buttons), the top Needs you action on Overview (no gold fill when Needs you is empty), Call on the person page, Sign in. It stays the most obvious thing to press.
   - **The accents** (lines, markers and numerals, never a background): the rail logo, the practice name "Dental & Implant Clinic" as live gold text under it and the "◆ TEAM" line (on the wide rail from 1280px; the folded 64px rail at 900–1279px and in call mode shows the gold KD monogram only); a 1px gold line with a 6px diamond under every page heading; a 2px gold line down the rail edge and a 2px gold marker on the current page; the key numbers on the Today, Overview and Numbers tiles, the Ring next count and Overview's Queue "to ring" number (a tile with no data shows a grey dash, never a gold one); a 1px gold border on the Ring next card and the person card; on the current tab a 3px gold marker on the phone bottom tabs (on More for a page reached through More, and a 2px gold bar on that page in the More sheet), a 2px gold underline on desktop tabs, and a 2px gold ring on the current phone tab pill.
   - Gold is never used for links, chips, status, charts, other buttons, or any warning or "done" state: red and green keep those, so gold never looks like an alert. An alert count stays red with its ■.
   - Contrast (WCAG 2.2 AA): small gold text at least 4.5:1 on its own background in both themes (`--gold-ink` #806228 / #D3B06A; `--gold-on-chrome` #C3A363 on the charcoal); the big numerals (24px and up, so large text) use the brighter `--gold-num` (#9B7629 / #D3B06A) at 3:1 or more (3.75 on paper, 4.01 on vellum, 3.43 on the hover well); gold state markers at least 3:1 (`--gold-ink`, `--gold-on-chrome`); decorative hairlines use `--gold-line` (#B8964F in both themes).
   - **Lint** (`scripts/budget.mjs`): the fill tokens (`--gold`, `--gold-hi`, `--gold-lo`, `--gold-hover`, `--gold-press`, `--shadow-jewel`) only in `.btn-primary`, `.ring-next-card` and `.handset-call`; the accent tokens (`--gold-ink`, `--gold-num`, `--gold-line`, `--gold-on-chrome`) anywhere except `background`, `background-color` and `background-image`, and never copied into another custom property; no other `--gold-*` token. A **Playwright test** asserts that at most one element per route (including `::before`/`::after`) has a gold background, and that each accent is present and gold. (Earlier versions of this section called it a "stylelint rule"; it has always been `budget.mjs`.)
2. **Stages are neutral; states get colour.** Every state is shown with a **glyph and a word**, never colour alone ([§11.5](#115-status-colours-and-glyphs)).
3. **No amber.** "Late" is burnt orange, at hue 23° against gold's 40°. "Missing" is a calm slate outline.
4. **Charcoal is the chrome** (desktop rail, phone header). Work surfaces are cream and warm paper.
5. **The logo is all gold**, per BRAND.md ([§11.8](#118-logos-and-app-icon)).

### 11.2 Colour tokens (exact)

> **Sage, no white (owner, Dec 2026).** The live values are in `web/src/styles/tokens.css` and win over the older cream values below. Page `--canvas #CFDCD0`, `--canvas-2 #C2D1C3`; cards, sheets and inputs `--surface #E6EEE6`, `--surface-2 #DCE7DC`, `--surface-3 #D3E0D4`; hairlines `#BCCDBE`; `--gold-50 #E9E6D2`; the focus ring gap is `#E6EEE6`. White is only for text and icons on gold, navy, green or red. Text tokens were darkened so every one meets WCAG AA (4.5:1, control edges 3:1) on all five sage surfaces; `web/scripts/contrast.mjs` checks this on every build and also fails on any white background in the stylesheets. Staff wording for a record: "Missing: DOB, Address", "✓ Saved" (sent, not yet back), "✓ Complete".

```css
:root{
  color-scheme: light;
  /* brand (reference only; components use the role tokens below) */
  --brand-cream:#F6F2EA; --brand-gold:#8A6A2C; --brand-gold-light:#C3A363;
  --brand-charcoal:#30363B; --brand-ink:#262B30;

  /* surfaces */
  --bg:#F6F2EA;            /* page: brand cream */
  --surface:#FFFDF8;       /* panels, cards, table body */
  --surface-2:#EFE9DC;     /* table header, lanes, current queue row, quiet-hours hatch, inputs */
  --surface-raised:#FFFFFF;/* sheets, popovers */
  --line:#E2DACB;          /* hairlines (decorative) */
  --line-strong:#9C927F;   /* input borders and other borders that must be visible (3.0:1) */

  /* text */
  --ink:#262B30;           /* body text: brand ink */
  --ink-2:#5E6266;         /* secondary text, labels */
  --ink-3:#736C60;         /* placeholder, DOB "/", chevrons; never content (fix pass 15 Nov: was #8C8476, 3.6:1) */

  /* chrome */
  --chrome:#30363B; --on-chrome:#F6F2EA; --on-chrome-2:#B9B2A5;
  --chrome-active:rgba(246,242,234,.08); /* active rail item; bar = --on-chrome */

  /* the one main action */
  --gold:#8A6A2C; --on-gold:#FFFFFF; --gold-hover:#765A24; --gold-press:#604920;
  /* gold accents: lines, markers, numerals; never a fill */ --gold-ink:#806228; --gold-num:#9B7629; --gold-line:#B8964F; --gold-on-chrome:#C3A363;

  /* status (never brand) */
  --ok:#1E6B45;   --ok-soft:#E3EFE6;    /* done, in Dentally, calls open */
  --warn:#A3460C; --warn-soft:#FBE9DC;  /* late, ageing 3–6 days, 20:45 warning, over capacity */
  --bad:#A8261E;  --bad-soft:#F8E3E0;   /* overdue, missed, error, wrong number */
  --stop:#A8261E; --on-stop:#FFFFFF;    /* solid Stop banner */
  --info:#2F5D78; --info-soft:#E2ECF2;  /* Claude, missing (outline), going in, duplicate, why now */

  --scrim:rgba(38,43,48,.40);
  --shadow-pop:0 8px 24px rgba(38,43,48,.14);
  --shadow-sheet:0 -8px 24px rgba(38,43,48,.12);
  --focus:0 0 0 2px var(--bg), 0 0 0 4px var(--ink);
}
@media (prefers-color-scheme: dark){
  :root:not([data-theme="light"]){ /* same values as [data-theme="dark"] below */ }
}
:root[data-theme="dark"]{
  color-scheme: dark;
  --bg:#16191C; --surface:#1F2427; --surface-2:#272D31; --surface-raised:#2A3035;
  --line:#343B40; --line-strong:#6B737B;
  --ink:#EDE7DB; --ink-2:#A9A397; --ink-3:#9D978B;
  --chrome:#0F1214; --on-chrome:#EDE7DB; --on-chrome-2:#9A9488; --chrome-active:rgba(237,231,219,.08);
  --gold:#C9A45C; --on-gold:#1A1508; --gold-hover:#D6B87A; --gold-press:#B38F48;
  --gold-ink:#D3B06A; --gold-num:#D3B06A; /* --gold-line stays #B8964F, --gold-on-chrome stays #C3A363 */
  --ok:#6FCF97;   --ok-soft:#1B3326;
  --warn:#F0A060; --warn-soft:#3A2516;
  --bad:#F28B82;  --bad-soft:#3D201D;
  --stop:#B3352B; --on-stop:#FFFFFF;
  --info:#8FB8D4; --info-soft:#1E2A36;
  --scrim:rgba(0,0,0,.55);
  --shadow-pop:0 8px 24px rgba(0,0,0,.45);
  --shadow-sheet:0 -8px 24px rgba(0,0,0,.40);
  --focus:0 0 0 2px var(--bg), 0 0 0 4px var(--ink);
}
body{ background:var(--bg); color:var(--ink); }
```

**Implementation notes**
- The dark block MUST be written out in full in both places: under the media query and under `[data-theme="dark"]`. The comment above is shorthand for the spec only.
- The theme setting lives in More › Light / Dark / Auto and sets `data-theme` on `<html>`. Dark mode ships in week 2.

**Contrast (WCAG 2.x, computed for this spec)**

| Pair | Light | Dark |
|---|---|---|
| `--ink` on `--bg` / `--surface` / `--surface-2` | 12.8 / 14.1 / 11.8 | 14.3 / 12.7 / 11.3 |
| `--ink-2` on `--bg` / `--surface` / `--surface-2` | 5.5 / 6.1 / 5.1 | 7.0 / 6.3 / 5.6 |
| `--on-chrome` / `--on-chrome-2` on `--chrome` | 11.0 / 5.8 | 15.3 / 6.2 |
| `--on-gold` on `--gold` (main button) | 5.0 | 7.8 |
| `--on-gold` on `--gold-hover` | 6.5 | 9.5 |
| `--ok` on `--ok-soft` | 5.5 | 7.1 |
| `--warn` on `--warn-soft` | 5.2 | 6.8 |
| `--bad` on `--bad-soft` | 5.8 | 6.2 |
| `--info` on `--info-soft` | 5.9 | 6.9 |
| `--on-stop` on `--stop` | 7.1 | 6.1 |
| `--line-strong` on `--surface` (non-text, needs 3:1) | 3.0 | 3.3 |
| Light-gold logo `#C3A363` on `--chrome` | 5.1 | 7.8 |
| `--gold-num` (big numerals, 24–52px: large text, needs 3:1) on `--bg` / `--surface` / `--surface-2` | 3.75 / 4.01 / 3.43 | 8.6 / 7.6 / 6.8 |
| `--gold-ink` (small gold text, tab markers) on `--bg` / `--surface` / `--surface-2` | 5.1 / 5.5 / 4.7 | 8.6 / 7.6 / 6.8 |
| `--gold-ink` desktop tab underline and bottom-tab marker against `--line` (state, needs 3:1) | 4.1 | 5.5 |
| `--gold-on-chrome` ("TEAM", the practice name, rail marker) on `--chrome` / chrome-active | 5.1 / 4.1 | 7.8 / 6.6 |
| `--gold-on-chrome` 2px ring on the current phone tab pill against `--bg` (light: decorative, the charcoal fill carries the state at 11.0; dark: the state) | 2.15 | 7.3 |
| `--gold-line` (hairlines, diamonds, card borders; decorative) on `--bg` / `--surface` | 2.5 / 2.7 | 6.3 / 5.6 |

**Never use** light gold `#B8964F` or `#D9BD82` for text on cream: it falls below 3:1. #B8964F is `--gold-line`: hairlines, borders and diamonds only, never text.

### 11.3 Type

**Fonts**
- **Inter** (400/500/600/700, variable woff2, latin subset) for everything that does work.
  - `font-variant-numeric: tabular-nums` on every number, time and phone number.
  - Phone numbers are grouped `07700 900123`.
- **Playfair Display 400** (latin subset; the italic only for the name in Today's greeting) is used only for headings:
  - the sign-in heading
  - the greeting and date on Today and Overview
  - page titles, section headings and sheet titles
  - the person's name on the person page
  - empty-state headlines
  - the self-serve page heading

  Never for numbers, tables, buttons, form labels or anywhere in the call screen (the name there is Inter 700). A numbers line set as a title (`.section-title.tnum`) stays Inter.
- **No monospace, no Cormorant, no Cinzel or Lato.** Cinzel and Lato exist only inside the outlined logo SVGs.
- Fonts are self-hosted (`/assets/fonts/`): `inter-var-latin.woff2`, `playfair-400-latin.woff2` and `playfair-400i-latin.woff2` ("Paper & Jewel", 15 Nov; `web/PREMIUM.md` §5.1).
- `font-display: swap`, with metric-adjusted fallbacks (`size-adjust`) so text doesn't jump: system-ui for Inter, Georgia for Playfair.

**Scale (phone / desktop): size/line-height, weight**

| Role | Phone | Desktop | Notes |
|---|---|---|---|
| Label (eyebrow) | 11.5/16, 600, caps, +0.12em | 11.5/16 | ink-2 |
| Meta | 13/18, 400 | 12.5/18 | ink-2 |
| Small | 14/20 | 13/18 | |
| **Body** | **16/24**, 400 | 15/22 | 16px on the phone also stops iOS zooming into inputs |
| Input text | **16** | 15 | |
| Button | 16/20, 600 | 14/20, 600 | |
| Row name | 16/22, 600 | 15/20, 600 | |
| Section title | 20/26, Playfair 400 | 22/28, Playfair 400 | A numbers line stays Inter 600 17/24 |
| Page title | 26/32, Playfair 400 | 32/38, Playfair 400 | |
| Greeting / date (Playfair 400) | 28/34 | 40/46 | Today, Overview |
| Person name | 28/34, Playfair 400 | 36/42, Playfair 400 | Person page. Call screen: Inter 700, 24/30 phone, 28/34 desktop |
| Phone number in the call screen | 22/28, 600 | 26/32, 600 | Tabular, `letter-spacing:.02em` |
| Count tile / KPI number | 30/36, 400 | 34/40, 400 | Inter, tabular, -0.02em |
| Approved answer ("They asked") | 20/28, 500 | 20/28, 500 | So it can be read word for word |
| Patient's own words (replies) | 16/24, italic | 15/22, italic | Inter italic |

Line length in notes and templates is at most 72 characters.

### 11.4 Spacing, shape, density and motion

**Spacing and layout**
- **Spacing:** a 4px grid: `4 · 8 · 12 · 16 · 20 · 24 · 32 · 48`.
- **Gutters:** 16px on the phone, plus the safe area. 24px from 900px, 32px from 1440px.
- **Breakpoints:**

| Width | Layout |
|---|---|
| < 600 | Phone: bottom tabs, one pane |
| 600–899 | Tablet: bottom tabs, wider cards |
| 900–1279 | Small laptop: 64px rail, two panes, script as a sheet |
| ≥ 1280 | Laptop: 232px rail, three-pane call mode with the rail folded to 64 |

The design targets are 1280×720 CSS px (13-inch laptops, Windows at 150%) and 360–430px phones.

**Corners and depth**
- **Radius:** 6px for buttons, inputs and outcome tiles · 10px for cards, rows, tiles, banners, lanes and toasts · 14px for the Ring next card, the sign-in card, sheets and popovers · 999px for chips and pills.
- **Elevation** comes first from surface colour and a 1px `--line` hairline, then: `--shadow-card` (a 1px whisper) on every card; `--shadow-lift` only on the Ring next card, the sign-in/curtain card and toasts; `--shadow-pop` on popovers and the centre dialog; `--shadow-sheet` on bottom sheets.

**Touch targets and rows**
- At least **48px** everywhere.
- Outcome tiles: **64px** on the phone with 12px gaps; 44px with 6px gaps in the desktop call bar (so the bar stays about 230px tall at 1280×720).
- Call and Ring next: **56–72px**.
- Bottom tabs: 64px plus the safe area.
- Rows: 64px on the phone, 48px in desktop tables and 52px in desktop lists. The owner can switch on "Compact" (36px) for People and Numbers.

**Focus:** on every interactive element (`:focus-visible`): `outline: 2px solid var(--ink); outline-offset: 2px` plus a 2px `--bg` gap (`box-shadow: 0 0 0 2px var(--bg)`). It looks like `var(--focus)` but a component shadow can't remove it. Inside `.rows` the outline sits 2px inside the row.

**Motion**
- 120ms for press feedback.
- 150ms for sheets and toasts.
- 240ms for the next person sliding in from the right.
- 300ms for the Dentally ring filling from dashed to solid green when Claude confirms.
- Easing: `cubic-bezier(.2,.8,.2,1)`.
- No bounce, no confetti and no skeleton shimmer. Static skeleton shapes are allowed: they appear only after 300ms and fade in over 200ms, with the "Loading …" words kept for screen readers. Once loaded, the last data shows at once, with "Updated 14:02".
- `prefers-reduced-motion`: every motion becomes an instant swap.

### 11.5 Status colours and glyphs

| State | Glyph | Colour | Shape and words | Where |
|---|---|---|---|---|
| Missing detail | ○ hollow circle | `--info` outline | "○ DOB", "○ Address", "○ Family ×2" | Rows, cards, call screen |
| Detail got | ● filled circle | `--ok` | "● DOB", shown for 3 s, then the chip disappears | Same |
| ✓ Saved | ◌ dashed circle | `--info` | "✓ Saved" | Household token, person page |
| In Dentally | ✓ in a solid ring | `--ok` | "✓ In Dentally #51234" | Same |
| Dentally error | ■ | `--bad` | "■ Error: DOB missing [Fix]" | Same, Dentally errors list |
| Claude | ◆ | `--info` soft fill | "◆ Claude", "◆ Claude will email at about 15:05" | Timeline, banners, rail heartbeat |
| Calls open / live | ● | `--ok` | "● Calls open until 21:00" | Top bar |
| On a call / lock | ● | `--chrome` pill, cream text | "Amy is on this call · 2 min" | Queue, cards, person page |
| Late / ageing 3–6 days / over capacity / 20:45 | ▲ | `--warn` | "▲ 4 days", "▲ 15 min late", "▲ about 40 min over" | Cards, Follow-ups, Overview |
| Overdue / missed / 7+ days | ■ | `--bad` | "■ Overdue · Sat", "■ Missed 13:30" | Rows; a 3px red left border |
| Wrong number | ✕ | `--bad` soft | "✕ Wrong number" | Rows, person page |
| Possible duplicate | ⧉ | `--info` soft | "⧉ Might be the same person as…" | Person page, Needs you |
| Stop | ■ | **solid `--stop`**, white text | "STOP · DO NOT CONTACT". The contact buttons are removed | Person page (banner); lists (pill + 4px red border + greyed row) |
| Quiet hours | clock | `--chrome` strip; buttons neutral outline | "Quiet hours until 08:00" | Everywhere, 21:00–08:00 |
| Stage | – | **Neutral** outline pill (`--line-strong` border, ink text) | "To call" | Everywhere |
| Info chip (source, ad) | – | `--surface-2` fill, ink-2 | "Facebook · Ad B" | Rows |

### 11.6 Iconography

**The icon set**
- **Lucide** (MIT), as a **self-hosted inline SVG sprite**.
- 1.75px stroke, rounded joins. 20px by default, 24px in the tab bar, 16px inside chips.

**Icons used**

| Icon | Used for |
|---|---|
| `phone` | Call |
| `message-circle` | WhatsApp |
| `mail` | Email |
| `phone-incoming` | They rang us |
| `phone-off` | Wrong number |
| `calendar-clock` | Call-back |
| `clock` | Quiet hours |
| `lock` | Locked / disabled by a rule |
| `ban` | Stop |
| `undo-2` | Undo |
| `search`, `plus`, `chevron-right` | Search, add, open |
| `users` | Household |
| `list` | People |
| `columns-3` | Board |
| `list-checks` | Follow-ups |
| `inbox` | Messages |
| `bar-chart-3` | Numbers |
| `user-check` | Team |
| `settings` | Settings |
| `shield` | Audit log |
| `eye` | Show |
| `copy` | Copy |
| `moon` / `sun` | Theme |

**Status glyphs** (○ ● ◌ ✓ ■ ▲ ◆ ✕ ⧉) are drawn as small SVG shapes from the same sprite, so they render the same everywhere. They are never emoji.

**WhatsApp** uses the generic `message-circle` icon with the word "WhatsApp", in ink. It never uses Meta's logo or WhatsApp green.

**Staff initials** sit in a 28px circle. The owner's is a solid charcoal disc with cream initials; reception's is an outlined disc. There are no random avatar colours.

**Household tokens** are 36px circles with initials, the age underneath and a state ring:
- a hairline ring: not yet
- a dashed slate ring: going in
- a green ring with ✓: in Dentally
- a red ring with ■: error

### 11.7 Components

| Component | Anatomy | Sizes | States and rules |
|---|---|---|---|
| **Button** | Label + optional icon + optional key hint (desktop) | 40px desktop, 48px phone; primary 56px on the phone | **primary** (gold; one per screen) · **secondary** (surface + `--line-strong` border) · **quiet** (text) · **danger** (`--bad` outline; solid only inside a confirm) · **disabled-by-rule** (neutral fill + lock/clock icon + the reason, for example "Calls open at 08:00"; never a silent grey) |
| **RingNextCard** | "RING NEXT" label, count, "First up: {name} · {why}", button | 72px on the phone; a panel on desktop | Vellum card, 1px `--gold-line` border, the big count in `--gold-num` (the small phone count in `--gold-ink`); Start ringing is the one gold fill. Outside hours: the neutral panel (no gold) with "Calls open at 08:00" |
| **CountTile** | Number in `--gold-num`, Inter 400 (15 Nov, GOLD.md) + label | 88px on the phone | A link to its list. Red number only for action-needed lists when above 0 |
| **KPI tile** (Overview) | Number (in `--gold-num`; a missing value is a grey `–`) + label + comparison sentence | 2×2 on the phone, 4 across on desktop | Comparison ▲ good (`--ok`) / ▼ worse (`--warn`). Always the same 4 positions |
| **QueueRow** | Name + why line | 52px | Current: `--surface-2` + 3px ink bar. Locked: charcoal pill, skipped |
| **WhyNowCard** | "WHY NOW" eyebrow + one server-written sentence | – | `--info-soft` |
| **StillNeeded** | Markers ○/● per need | – | Updates live as details are typed |
| **CallBar** | Call (primary) · WhatsApp · Copy/Email | Sticky bottom of the centre pane (desktop); sticky bottom bar (phone) | Removed on Stop. Disabled-by-rule outside hours |
| **OutcomePad / OutcomeSheet** | Six tiles (1–6), secondary row, "I didn't ring after all" | 2×3 grid on the phone (64px), numbered row on desktop | Dimmed until Call is pressed. Got details: green outline. Wrong number and Not interested: red text, bottom row. Stop: red outline, full width, confirm step |
| **DobInput** | Three numeric boxes + read-back in words + age | 16px text | Auto-advance; typing `120884` fills all three; inline errors |
| **DetailsSheet** | Main person, family rows, That's everyone, read-back panel | A right-hand pane on desktop (560px); full screen on the phone | Primary "They said yes: save" |
| **HouseholdCard / Token** | Name, age, role, masked DOB [Show], Dentally state | – | See [§11.6](#116-iconography) |
| **PersonRow** (lists) | Name + family badge + age · why line · Still needs · due on the right · Dentally marks | 64px phone / 40px table | Stop: greyed + red border |
| **StagePill** | Text | – | Neutral outline only |
| **StatusChip** | Glyph + word | 24px high | [§11.5](#115-status-colours-and-glyphs) |
| **Banner** | Glyph + sentence + optional actions | ≥ 48px; Stop ≥ 56px | Stop (solid red) · Lock (charcoal) · Cool-off and Claude-will (info-soft) · Duplicate (info-soft) · Wrong number (bad-soft) · Quiet hours and Offline (chrome strip). At most two show; Stop replaces all |
| **MaskedField** | `••/••/1984` + [Show] (eye) | – | Reveal lasts for that page view (up to 5 min); one audit row |
| **ScriptPanel** | Numbered sections, They asked chips, Never say strip | A 300px column on desktop; a half-sheet on the phone | Merge fields filled; a voicemail already left is struck through |
| **TheyAskedChip** | Question label | 40px | Tap: shows the approved answer large, logs `question`, adds a tag where defined |
| **TemplatePicker / Bubble** | Template name + chat-bubble preview with fields filled | – | Approved only. A draft ribbon in the editor |
| **SentSheet** | "Sent?" [Yes, sent] [Not on WhatsApp] [Didn't send] | Bottom sheet | Shown on return to the tab |
| **HouseRulesUnderline** | 2px red wavy underline + an inline reason under the field | – | Blocks Approve. Never echoes a blocked name |
| **TimelineItem** | Time · who (initials, or ◆ Claude) · what · detail | – | Filters: All / Calls / Claude / Replies |
| **Toast + Undo** | Sentence about what happens next + [Undo] | Bottom centre, above the tabs | 10 s. `aria-live="polite"`. Ink background, cream text |
| **CallBackPicker** | Quick picks + day/time | – | 08:00–20:45 only; Sunday only if rostered; shows who it goes to |
| **BoardLane / Card** | Header (count, hint, stuck count); cards | Lane 260px; folded 56px | Folded "done" lanes; guarded drops |
| **DataTable + BulkBar** | Sticky header, sortable, server paging | 40px rows | Bulk bar (owner): Assign, Move, Next step, Tag. Never send |
| **CallingHoursPill**, **ClaudeHeartbeat** | Glyph + sentence | – | Green / burnt orange / neutral; red heartbeat after 75 min |
| **EmptyState** | Playfair headline + one sentence saying what's next + one action | – | For example: "Everyone due today has been rung. Next call-back: 17:30, Callum Rennie." The KD monogram (`logo-icon.svg`) at 6% as a watermark; no stock illustrations |
| **OfflineBar** | "No signal. Showing the list from 14:02." | – | Charcoal strip |

### 11.8 Logos and app icon

All gold; no two-tone files and no white wordmark (BRAND.md).

| Place | File | Size |
|---|---|---|
| Desktop rail (charcoal) | `brand/logo/logo-horizontal.svg` (light gold `#C3A363`, 5.1:1 on charcoal) | 168px wide; the icon only (`logo-icon.svg`) when the rail is folded. The practice name "Dental & Implant Clinic" (Playfair 15px, live text, `aria-hidden` because the logo's alt already names the clinic) and the "◆ TEAM" line under it are `--gold-on-chrome` (#C3A363, the logo's gold), shown from 780px tall |
| Phone header (charcoal) | `brand/logo/logo-icon.svg` | 28px |
| Sign-in and self-serve page (cream) | `brand/logo/logo-stacked-deepgold.svg` | 160px / 140px |
| Favicon | `brand/logo/logo-icon-deepgold.svg` (SVG favicon) | – |
| Home-screen icon (PWA) | `brand/logo/logo-icon-white-on-gold.png` → 192 and 512 "maskable" (mark inside the central 80%), 192 and 512 "any", 180 `apple-touch-icon` | – |
| Empty-state watermark | `logo-icon.svg` at 6% opacity | 96px |

**Web app manifest**

| Field | Value |
|---|---|
| `name` | "Kirkcaldy Dental · Team" |
| `short_name` | **"KD Team"** |
| `start_url` | `/#/today` (owners are redirected to `/#/overview`) |
| `display` | `standalone` |
| `theme_color` | `#30363B` |
| `background_color` | `#F6F2EA` |

- `<title>` is "Kirkcaldy Dental · Team".
- **App badge** (week 3): `navigator.setAppBadge(needsYouCount)` for the owner.
- **App-switcher cover** (week 3, best effort): on `visibilitychange` → hidden, a cream cover with the monogram is laid over the app.

### 11.9 Charts

Charts follow the dataviz guidelines.

**Colours**
- The main series is `--chrome` (`--ink` in dark mode). The comparison series is warm grey: `#B9B2A5` light, `#6F6A60` dark.
- **Never gold.** Green and red only where they mean done or error.

**Labels and readability**
- Direct labels, no legends.
- Tabular numbers.
- Every chart has a sentence summary above it, for example "Best: 17:00–19:59 (44%)".

**The heat strip** uses a single-hue ramp from `--surface-2` to `--chrome`.

---

## 12. Copy guidelines, call script and templates

### 12.1 Voice and format

**Voice**
- Warm, short and local, the way the receptionist would talk. Sentence case. No exclamation marks in the UI (patient templates may use one).

**Format rules**

| Kind | Format |
|---|---|
| Numbers | Digits: "3 people", "2nd try" |
| Times | 24-hour: "17:30". Before 12:00, written as "09:30" |
| Dates | "Mon 16 Nov". Relative where clearer: "Today", "Yesterday", "Tomorrow" |
| Phone numbers | "07700 900123", "01592 214225" |
| Money | "£4.20" |

**Names**

| Who | How shown |
|---|---|
| Staff | First names only |
| Patients on work screens | Full name |
| Patients on Overview, Team and the 6pm email | **Initials only** |
| Patients in notifications | **No names** |
| Claude | Always "Claude", with ◆ |

**The words on screen**
- **Toasts say what happens next:** "No answer logged · next try Tue afternoon".
- **A button disabled by a rule says why:** "Calls open at 08:00", "Stop is on", "Landline: no WhatsApp", "Voicemail left Mon".
- **Errors say what to do:** "Date of birth as day, month, year", "Not saved. Try again."
- **Empty states say what's next** ([§11.7](#117-components)).
- **Never show or hint at:** an opening date, month or countdown; any other practice; group wording; prices.
- **Never echo a blocked word** back to staff ([§12.6](#126-house-rules-checker)).

**Vocabulary: use these words**

| Say | Never |
|---|---|
| person, people, sign-up, household, family | contact, lead (internal code only), opportunity, record |
| Board, stage | pipeline, deal |
| Ring next | power dialer |
| Follow-ups, next step, call-back | task, activity |
| Lists | smart lists, segments |
| Claude & rules | workflows, automations, campaigns |
| Messages, replies | conversations, inbox |
| On the list | complete, converted, won |
| Not going ahead | lost, dead |
| They said stop | DNC, unsubscribe |
| ✓ Saved | sync pending |

### 12.2 House rules applied to wording (the checklist every patient-facing line must pass)

1. Say only **"a new NHS dental practice, opening soon"** (Hamza, 14 Nov: "We can only say NHS dental practice is opening soon"). Never "NHS patients welcome", "find an NHS dentist" or "NHS waiting list". Mention private treatment **only if the patient asks**.
2. **Never give an opening date or month.** Say "as soon as we open" or "opening soon".
3. **Never mention any other practice, or that we are part of a group.**
4. **Texts cost money.** Never say "text us", "reply to our text" or "send us a text"; 01592 214225 takes calls only. Besides the one opener, staff may send a text from the person page (Claude sends it through Dentally; DESIGN decision update, 14 Nov), only when WhatsApp or email hasn't worked. Card wording changed 15 Nov from "Never offer a text… Use WhatsApp or email" (for the owner to confirm).
5. Never message anyone who said stop.
6. Calls and messages only **08:00–21:00**.
7. Never: "taking on / accepting / registering NHS patients", "get you registered", "limited places", "first come, first served", "guaranteed", prices.
8. Approved lines that may be used: "New NHS dental practice, opening soon", "Join our waiting list", "Adults, children and families can all join", the address "23–25 Tolbooth Street, Kirkcaldy KY1 1RW".

### 12.3 Call script (What to say)

**Merge fields** (filled by the system):

| Field | Becomes |
|---|---|
| `{first}` | The patient's first name |
| `{me}` | The staff member's first name |
| `{family_words}` | "your family" / "your 2 children" / "the others" |
| `{missing}` | Built from what's missing, for example "your date of birth and the first line of your address" |
| `{signup_where}` | "on Facebook" / "on our website" / "from our leaflet" |

> **This replaces two prototype lines** (lead-desk.html lines 312 and 316):
> - The old "Does this register me?" answer said "get you registered", which drifts towards the banned "registering NHS patients".
> - The old voicemail said "reply to our text". The KirkDental sender and 01592 214225 can't receive texts.
>
> Fix both in the prototype today too, because it is used until the cut-over.

1. **Hello**
   > "Hi, is that {first}? It's {me} from Kirkcaldy Dental & Implant Clinic, the new NHS dental practice opening soon on Tolbooth Street. You joined our waiting list, so I'm just ringing to take a couple of details. Is now a good time?"
   - *Not a good time* → **Call back…**: "No problem. When's best to ring you back?"
   - *Who are you / how did you get my number* → see the chip below.
2. **What we need**
   > "Could I take your date of birth, and the first line of your address?"
3. **Family** (shown only if the form said family or more than one person)
   > "And you mentioned {family_words} too. Who else would you like added? I just need each person's full name and date of birth."
   - *"I'll have to check"* → "That's fine. I'll send you a WhatsApp so you can reply with them when it suits."
4. **Read back** (from the Got details sheet)
   > "So that's {first} {last}, born the {dob_words}, at {line1}, {postcode}… Is that all right?"
5. **Closing**
   > "Lovely, that's you all set. You're on our waiting list and we'll be in touch as soon as we open. Thanks, {first}!"
6. **Voicemail (once only)**
   - **V1, mobile:**
     > "Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic, the new NHS dental practice opening soon on Tolbooth Street. Nothing to worry about, it's about the waiting list you joined. I'll send you a quick WhatsApp, or you can ring us back on 01592 214225. Thanks!"
   - **V2, landline or no WhatsApp:**
     > "Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic, the new NHS dental practice opening soon on Tolbooth Street. Nothing to worry about, it's about the waiting list you joined. We'll try you again, or you can ring us back on 01592 214225. Thanks!"
   - From week 1 both add: "…or use the link in the email we sent you."

### 12.4 "They asked…" approved answers

Each chip is logged as `question`.

| Chip | Approved answer (read word for word) | Also |
|---|---|---|
| Is it NHS? | "Yes, we're a new NHS dental practice opening soon." | – |
| Private? *(only if they ask)* | "Yes, we'll offer private treatment as well. I'll make a note that you're interested." | Tag *Asked about private* |
| When do you open? | "We're opening soon. Everyone on the waiting list hears from us as soon as appointments are available." | – |
| Where are you? | "We're at 23–25 Tolbooth Street in Kirkcaldy, KY1 1RW." | – |
| Does this register me? | "It puts you on our waiting list. When we open, we'll be in touch to book you in." | – |
| Can my family join? | "Yes, adults, children and families can all join. I just need each person's name and date of birth." | Opens the family rows |
| Do I need to leave my dentist? | "No, you don't need to do anything just now. Joining our waiting list doesn't change anything with your current dentist." | – |
| How did you get my number? | "You filled in our waiting list form {signup_where} and asked us to get in touch about it. If you'd rather we didn't, that's absolutely fine." | If they want no contact → **They said stop** |
| Something else (prices, treatments, anything you're unsure of) | "That's a good question. I'll check and get back to you, so you get the right answer." | Opens **Ask Hamza** with the question pre-filled |

**Never-say strip** (always visible beside the script):

"No opening date or month · No other practice or group · Private only if they ask · Never 'text us' · No prices · Never 'first come, first served', 'limited places', 'taking on / accepting / registering NHS patients' · Never 'NHS patients welcome', 'get you registered', 'find an NHS dentist', 'NHS waiting list'"

### 12.5 WhatsApp and email templates (approved for Monday; hard-coded until the editor ships)

**Merge fields** (system-filled; their values are exempt from the date check):

| Field | Becomes |
|---|---|
| `{family_line}` | ", plus the name and date of birth of each family member you'd like added", when family is owed; otherwise empty |
| `{link_line}` | (week 1+) ", or fill them in here: {link}" |
| `{link}` in emails | Until the link ships, the sentence that carries it is dropped and the email says "Just reply to this email." |
| `{callback_when}` | Machine-written: "today at 17:30", "tomorrow at 18:00", "on Saturday at 10:00" |
| `{approved_answer}` | Chosen from [§12.4](#124-they-asked-approved-answers), never typed |

**WhatsApp**

**W1 · Missed you** (after No answer or Voicemail)
> Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic. I just tried to ring about the waiting list you joined. To finish your place I only need your date of birth and the first line of your address{family_line}. Just reply here whenever suits{link_line}. Thank you!

**W2 · Family names**
> Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic. Thanks for joining our waiting list. You mentioned {family_words} too. Could you send me each person's full name and date of birth? Then they're on the list with you.

**W3 · Call-back set** (variant **W3b · Call-back moved**)
> Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic. As we said, I'll ring you {callback_when}. Speak then!

> Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic. Sorry, I need to move our call to {callback_when}. If that doesn't suit, just reply here.

**W4 · All done** (only after details arrived by message, not after a call)
> Thanks {first}, that's everything we need. You're on our waiting list and we'll be in touch as soon as we open.

**W5 · Details by message** (after "Prefers messages")
> Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic, as we just said on the phone. Could you reply with your date of birth and the first line of your address{family_line}? Thank you!

**W6 · Your question** (an answer from the approved list)
> Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic. Thanks for your message. {approved_answer} Any other questions, just reply here.

**Email** (from info@kirkcaldydental.co.uk; `mailto:` on Monday, sent by Claude from week 2)

**E1 · We tried to ring** (Claude, after the 3rd no answer, once)
> **Subject:** Your place on our waiting list
>
> Hi {first},
>
> We've tried to give you a ring about your place on the waiting list at Kirkcaldy Dental & Implant Clinic, the new NHS dental practice opening soon on Tolbooth Street.
>
> To finish your place, we just need your date of birth and the first line of your address{family_line}. The quickest way is this secure link: {link}. Or simply reply to this email.
>
> Kind regards,
> Kirkcaldy Dental & Implant Clinic
> 23–25 Tolbooth Street, Kirkcaldy KY1 1RW · 01592 214225 (calls)

**E2 · Wrong number** (Claude)
> **Subject:** Your waiting list sign-up: best number to reach you
>
> Hi {first},
>
> We tried to ring the number on your waiting list form for Kirkcaldy Dental & Implant Clinic, but it doesn't seem to connect. Could you reply with the best number to reach you, plus your date of birth and the first line of your address{family_line}? You can also use this secure link: {link}.
>
> Kind regards,
> Kirkcaldy Dental & Implant Clinic
> 23–25 Tolbooth Street, Kirkcaldy KY1 1RW · 01592 214225 (calls)

**E3 · Family names** (staff)
> **Subject:** Adding your family to our waiting list
>
> Hi {first},
>
> Thanks for joining the waiting list at Kirkcaldy Dental & Implant Clinic. You mentioned {family_words} too. Could you reply with each person's full name and date of birth? Then they're on the list with you.
>
> Kind regards,
> {me}, Kirkcaldy Dental & Implant Clinic

**E4 · Your details link** (Claude, a one-off to people texted before the link existed)
> **Subject:** One quick step to finish your waiting list place
>
> Hi {first},
>
> Thanks for joining the waiting list at Kirkcaldy Dental & Implant Clinic. To finish your place, please add your date of birth and the first line of your address{family_line} using this secure link: {link}. It takes about a minute. Or simply reply to this email.
>
> We'll be in touch as soon as appointments are available.
>
> Kind regards,
> Kirkcaldy Dental & Implant Clinic
> 23–25 Tolbooth Street, Kirkcaldy KY1 1RW · 01592 214225 (calls)

### 12.6 House-rules checker

The checker runs on save, on Approve and live as the owner types. It checks templates, the script, the voicemail and the approved answers.

**What it checks**

| Check | Applies to | Matches | Message shown |
|---|---|---|---|
| Dates and months | All typed text | Month names (full and 3-letter; "May" and "March" only when next to a number or after in/of/from/until/by), weekday names (full and capitalised 3-letter), ordinals (1st–31st), numeric dates (`\d{1,2}[/.-]\d{1,2}`), years `20\d\d` | "No dates or months. Say 'as soon as we open'." |
| Opening date phrases | All | "opening on / in / at", "open on", "open from", "opens on", "we open in", "launch date", "countdown" | Same |
| Banned NHS wording | All | "taking on", "accepting … patients", "registering", "get you registered", "register you", "limited places/spaces", "first come", "first served", "guaranteed" | "We never say this (house rules)." |
| Texting | All | "text us", "text me", "send us a text", "reply to our text", "reply to this text" | "Texts cost money and our numbers can't receive texts. Use WhatsApp or email." |
| Prices | All | `£` followed by a digit, or "price", "cost of treatment" | "No prices in messages." |
| Private | First-contact uses (`after_no_answer`, `details_request`, `family`, `callback`, `all_done`) | "private" | "Private only if they ask." |
| **Blocked names** | All | **The owner's server-side list** (other practices, group wording) | **"This mentions a name we don't use."** The matched word is never echoed or highlighted for reception. The owner sees which term matched |
| Length | WhatsApp | ≤ 600 characters | "Too long for one WhatsApp screen." |
| Length | The text record | ≤ 160 GSM-7 characters | "Over one text: costs double." |

**What it ignores:** merge-field **values** (for example `{callback_when}` = "tomorrow at 17:30") are exempt. Only the literal template text is checked.

**Where the rules live:** the server holds the canonical rule set. The browser gets the rule patterns **without** the blocked names. Blocked-name checks run on the server (`POST /api/templates/check`).

### 12.7 Claude's messages (for the record)

These wordings live in Claude's automation. The tool keeps an approved copy as templates `C1` and `T1`, so the checker covers them. Changes go through Hamza and both copies are changed together (HANDOFF.md: `leadText()`).

**T1 · The one text, with the link** (from week 1; 157 characters, one segment; sender "KirkDental")
> Kirkcaldy Dental: thanks for joining our waiting list! To finish your place, please add your date of birth and address here: kirkcaldydental.co.uk/d/{code}

Until the link ships, the existing approved `leadText()` wording stays as it is. **The text never invites a reply**, because an alphanumeric sender can't receive one.

**C1 · First email** (immediately after sign-up)
> **Subject:** You're on our waiting list: Kirkcaldy Dental & Implant Clinic
>
> Hi {first},
>
> Thanks for joining the waiting list at Kirkcaldy Dental & Implant Clinic, the new NHS dental practice opening soon at 23–25 Tolbooth Street, Kirkcaldy KY1 1RW.
>
> To finish your place, we just need your date of birth and the first line of your address{family_line}. The quickest way is this secure link: {link}. Or simply reply to this email. We may also give you a ring between 8am and 9pm.
>
> We'll be in touch as soon as appointments are available.
>
> Kind regards,
> Kirkcaldy Dental & Implant Clinic · 01592 214225 (calls)

---

## 13. Build and hosting notes

**Front end**
- Preact + Vite (TypeScript), pre-built on a developer machine and uploaded as static files. Node never runs on the server.
- Budgets: **under 82 KB gzipped JS + CSS** (80 KB until 16 Nov; raised for the owner-requested no-password sign-in, web/README W32), plus about 110 KB of fonts, cached once.

**API**
- PHP 8.2+, with one front controller at `public_html/api/index.php` routing to `app/` (outside the web root).
- PDO with prepared statements, libsodium for encryption, and no heavy framework.
- Composer `vendor/` is uploaded outside the web root.

**Database:** MySQL 8 or MariaDB 10.6+ (Hostinger), InnoDB. Migrations run with `php app/migrate.php`.

**Server layout (Hostinger)**
```
domains/team.kirkcaldydental.co.uk/
  public_html/   index.html  assets/  api/index.php  d/index.php  h/  manifest.webmanifest  sw.js  robots.txt  .htaccess
  app/           PHP source, cron.php, migrate.php
  config/        secret.php (DB creds, encryption key, HMAC key; chmod 600)
  storage/       logs/ (no patient values)
```

**Cron (hPanel)**
- `* * * * * php app/cron.php minute`: call-back reminders, late and missed, lock expiry, Finish these, the heartbeat check, R5.
- `30 7 * * * php app/cron.php daily`: retention, the audit chain check, ageing.

**Live updates:** polling every 20–30 seconds, **only while the page is visible**, using `ETag` / `If-None-Match`, so most refreshes are 304 responses. Handset mode polls every 2 seconds while visible.

**Domain and DNS** (updated 15 Nov; the step-by-step is `DEPLOY.md`)
1. `team.kirkcaldydental.co.uk` is its own website on the existing Hostinger Cloud Enterprise account (u780084456, the one that already hosts kirkcaldydental.co.uk on 88.222.219.199), with the four-folder layout above, PHP 8.3, its own database, two cron jobs and free SSL. Claude sets these up through the Hostinger API once the owner says OK.
2. DNS for kirkcaldydental.co.uk is at **Squarespace** (nameservers nsa1–4.squarespacedns.com). The owner adds **one A record**: host `team`, pointing at the IP hPanel shows for the new website (expected 88.222.219.199).
3. **Don't touch the MX, SPF or nameserver records**, or any other record.

**Self-serve short link:** on the main site, add one `.htaccess` line: `RewriteRule ^d/([A-Za-z0-9]{10})$ https://team.kirkcaldydental.co.uk/d/$1 [R=302,L]`.

**Tests**
- Unit tests for: queue eligibility and order, the retry ladder, cool-off, the call-back windows, household completeness, the house-rules checker (with the template set in §12), outbox claim re-checks, and the one-text constraint.
- One Playwright run of the Monday acceptance check ([§14.1](#141-monday-16-november-release-1)) against a seeded copy.

**Accessibility:** WCAG 2.2 AA:
- the focus ring everywhere
- toasts in `aria-live`
- every action reachable by keyboard
- 48px targets
- reduced motion respected
- colour never the only signal

**Code location:** this spec is in `crm/DESIGN.md`. Code goes in `crm/web/` (front end) and `crm/api/` (PHP). The tracker area is owned by this (Leaflet/trackers) chat, per BRAND.md.

---

## 14. Scope checklists

### 14.1 Monday 16 November (release 1)

**Go/no-go: Sunday 15 Nov at 18:00, on the live subdomain.** All of these must be true:
- [ ] HTTPS works
- [ ] Two logins work, with roles
- [ ] Stop works
- [ ] The calling window is enforced
- [ ] The lock works
- [ ] The audit log is written
- [ ] Claude has imported the ~85 sign-ups (about 110 people) with their history

**If any fail,** Monday runs on the current prototype, with the two script lines fixed, and the switch happens on Tuesday night.

**Must have**
- [ ] Hosting:
  - [ ] the subdomain with SSL
  - [ ] the DNS record in Google Admin (MX and SPF untouched)
  - [ ] `.htaccess` headers and denies
  - [ ] code and config outside `public_html`
- [ ] Auth:
  - [ ] Owner and Reception roles
  - [ ] Argon2id
  - [ ] owner TOTP (optional for now: the switch "owner 2FA required", §10.2)
  - [ ] rate limits and lockout
  - [ ] the 30-minute idle lock
  - [ ] cookies, CSRF and Origin checks
  - [ ] owner-made invite links
- [ ] **Field encryption** for phone, email, DOB and first line, with blind indexes for search. The documented fallback in [§6](#6-data-model) applies only to DOB and first line, and only if Hamza agrees on Sunday.
- [ ] **Audit log:** append-only and hash-chained, with every write, logins, DOB/address Show, Stop changes and imports. A basic owner viewer.
- [ ] **Import** from the prototype (Claude, `import:write`), and the **Practice Patient** seeded.
- [ ] **Today** (reception): the Ring next card, count tiles, Finish these, Call-backs today, fixed Lists, My day, the calling-hours pill.
- [ ] **Overview v0** (owner): tiles 1, 3 and 4 live, and tile 2 showing "Waiting for ad data"; Needs you (missed call-backs, Ask Hamza, Not reached, Can't reach, Dentally errors, Claude down); a Team today table; the Claude heartbeat line.
- [ ] **Ring next:**
  - [ ] the atomic claim and lock, the heartbeat, the 10-minute dial lock, owner lock-break
  - [ ] tiers T1, T2 and T4 ([§5.1.3](#513-who-is-in-the-queue-and-who-is-hidden)); T3 and T5 may wait for week 1
  - [ ] Hidden right now
  - [ ] the 3-hour cool-off, 2 tries a day, the window, Sundays
  - [ ] Call → `dial_started` → the outcome sheet opening by itself on return
  - [ ] outcomes 1–6, plus Prefers messages, Skip (with a reason), Ask Hamza, They said stop, and "I didn't ring after all"
  - [ ] the outcome table ([§5.1.4](#514-what-each-outcome-changes-automatically)) and the retry ladder ([§5.2](#52-retry-ladder))
  - [ ] Undo (10 s), auto-advance, desktop keys
  - [ ] the Finish these safety net
- [ ] **Got details:**
  - [ ] the three-box DOB with words and age, the validations, the under-16 prompt
  - [ ] the first-line check
  - [ ] family rows (surname copied, child/adult), That's everyone
  - [ ] read-back with `confirmed_read_back`
  - [ ] per-person ◌/✓/■ Dentally status
  - [ ] `text_skip`
- [ ] **Person page:**
  - [ ] household cards, masked DOB/address with a logged Show
  - [ ] the timeline including ◆ Claude, plus Earlier notes
  - [ ] banners: Stop, lock, cool-off, Claude will, duplicate, wrong number
  - [ ] the one-text meter
  - [ ] phone health (landline, wrong number, other contact)
  - [ ] next-step editing
  - [ ] optimistic concurrency
- [ ] **Stop**, full and per channel: buttons removed, outbox cancelled, in the feed, owner-only undo.
- [ ] **WhatsApp:** W1–W6 hard-coded and approved, the "Sent?" sheet, Not on WhatsApp, the clinic-device question, the double-contact warning. **Email** E1–E3 via `mailto:` from info@. **No text button anywhere.**
- [ ] **What to say:** the merged script, the corrected Hello and voicemail lines, They asked chips (logged; *Asked about private* tag), the Never-say strip.
- [ ] **People:**
  - [ ] search on any 4+ digits, any format, names, family and postcode
  - [ ] fixed List chips
  - [ ] **They rang us**
  - [ ] **Add someone** with the duplicate check and consent tick
- [ ] **Board:** 7 lanes, done lanes folded, days badges, guarded drops (On the list, Not going ahead), desktop drag, phone accordion.
- [ ] **Claude API v1:** runs and heartbeat, `leads:upsert`, `changes`, `outbox` claim/complete/fail (with re-checks and the one-text constraint), `persons/{id}/dentally`, `replies` (basic), `stop`, `contact-events`. A scoped token.
- [ ] **Rules R1–R12, R18 and L1–L7** live (fixed and switchable in code; the switch screen comes in week 2).
- [ ] **First login:** the house-rules card (logged) and the Practice Patient walkthrough.
- [ ] **Phone layout:** bottom tabs, sticky action bars, 16px inputs, the manifest, the "KD Team" icon. No patient data in the SW cache or localStorage.
- [ ] **The light theme** (dark tokens defined, shipped in week 2).
- [ ] **Prototype fixes today:** replace lead-desk.html lines 312 and 316 with the [§12.3](#123-call-script-what-to-say) wording.

**Stretch (only if everything above passes by Sunday 18:00)**
- [ ] Handset mode `/h` with QR pairing.
- [ ] Tier T5 WhatsApp round.

**Cut order if time runs short:**
1. Board drag (moves via the menu still work)
2. Overview by-source bars
3. Desktop keys
4. T2 (then the text is not held)
5. Overview v0 (Hamza uses Today + Team today)

**Never cut:** login, roles, audit, Stop, calling hours, the lock, Got details validation, the outbox re-checks.

**Monday acceptance check (10 minutes, with Hamza, at 08:30)**
1. Amy logs in on the laptop and on the clinic mobile.
2. Ring next opens a person, and Hamza's screen shows "Amy is on this call".
3. Each outcome moves the person as the table in [§5.1.4](#514-what-each-outcome-changes-automatically) says, and Undo reverses it.
4. Got details refuses 31/02/1990, and turns `120884` into "Sunday 12 August 1984 · age 42".
5. Stop removes the buttons. Hamza can undo it; Amy can't.
6. With the window narrowed to end at 08:31, the Call button reads "Calls open at 08:00" at 08:32.
7. Claude's 09:05 run reads the change feed and claims nothing it shouldn't.
8. The audit log shows all of the above.

**Monday morning, minute by minute**

| When | What |
|---|---|
| Sun evening | Hamza makes Amy's invite link and WhatsApps it to her. Claude imports. Practice Patient seeded. Hamza checks that the clinic mobile has WhatsApp Business and that info@ is signed in on the laptop. Go/no-go at 18:00 |
| 08:00 | The prototype becomes read-only, with the banner "Moved to team.kirkcaldydental.co.uk". **Claude's run switches to the API at the same moment**, so there is one source of truth |
| 08:30 | Acceptance check with Hamza |
| 08:50 | Amy opens the invite link on the laptop and on the clinic mobile and sets her password |
| 08:52 | House-rules card ("I've read these", logged) |
| 08:55 | Practice Patient run-through: No answer → WhatsApp offer → Undo → Got details → read-back (about 2 minutes) |
| 09:00 | **Start ringing** on the clinic mobile. Morning call-backs first, then the 08:00–09:00 sign-ups, then To call |
| 09:20 | Toast: "Call-back with Morag at 09:30" |
| 12:00 | "Afternoon tries" appear: people who didn't answer in the morning |
| 16:45 | "Your shift ends at 17:00. 2 call-backs after 17:00 go to Hamza." |
| 18:00 | Hamza reviews Team today (the 6pm email arrives from later in week 1) |

### 14.2 Rest of week 1 (Tue 17 – Fri 20 Nov): cut the calls

- [ ] **Self-serve details link** `/d/{code}` (target **Thu 19 Nov**):
  - [ ] single use, 14-day expiry, rate-limited
  - [ ] the short link on the main site
  - [ ] T1 and C1 carry `{link}`
  - [ ] **E4 to everyone already texted** who is still incomplete (R14)
  - [ ] "calls saved" metric
- [ ] **Hold-text rule** (R2/R3) live with Claude's run.
- [ ] **Replies to check** with Claude's one-tap suggestions; **WhatsApps to confirm**; **Bounced emails**.
- [ ] **Follow-ups** screen: List, Mine/Everyone/By person, Remind me.
- [ ] **Shift rota**, shift-aware call-back routing, the 16:45 handover banner, the evening band.
- [ ] **6pm summary email** (R19) via Claude, from info@, with the audit head hash.
- [ ] **Team v1** (dialled vs logged, reach rate, call-backs kept and missed, overdue, skips, outcome with no dial) and **My numbers** for reception.
- [ ] Tiers T3 and T5 (the WhatsApp round for Family to get).
- [ ] **Handset mode**, if it wasn't in on Monday.
- [ ] Reception TOTP (recommended).
- [ ] SHOULD: **fast intake**. The Apps Script that already syncs the Facebook sheet every 5 minutes also posts new sign-ups to the tool, using a create-only `intake:create` token. Sign-ups then reach Ring next within minutes rather than at Claude's next hourly run. Claude still owns Dentally and the first-contact messages.

### 14.3 Week 2 (Mon 23 – Fri 27 Nov)

- [ ] **Dark mode** (tokens from [§11.2](#112-colour-tokens-exact)) and the theme switch.
- [ ] **Template library and editor** (owner): the live house-rules underline, Approve gating, version history, the **owner-only blocked names**.
- [ ] **Claude & rules** screen: switches with numbers, fired counts, dry run, the What Claude did log, **Pause all Claude messages**.
- [ ] **Numbers:** Overview, **Ads** (spend pushed daily, £/sign-up, **£ per complete person so far**, offline costs), funnel, speed, best time to ring, stage ageing, Data quality.
- [ ] **Capacity gauge** and the 7-day forecast on Overview; the Overview by-source bars; Overview tile 2 live.
- [ ] **Duplicates:** detection everywhere, Compare, **owner merge** (logged), "Move to own sign-up".
- [ ] **Owner-saved Lists**; **bulk** assign / move / next step / tag (owner).
- [ ] **"Ask Claude to send"** email (outbox) replacing `mailto:`.
- [ ] **Call-backs** Day/Week view with the load row; drag to reschedule.
- [ ] **Paste-to-parse** in Got details: the browser fills the boxes from a pasted WhatsApp reply with simple patterns, no AI, and nothing leaves the device.
- [ ] (Moved to week 1 as a SHOULD; see [§14.2](#142-rest-of-week-1-tue-17--fri-20-nov-cut-the-calls).)

### 14.4 Week 3 (Mon 30 Nov – Fri 4 Dec)

- [ ] **Web push** (lock-screen safe) for call-back in 10 min, replies over 2 h, Claude down and Stop set, plus the **app badge**.
- [ ] **Audit viewer** with filters, before → after diff and **Verify**.
- [ ] **Exports** (owner, a reason, the DOB tick logged); **Erase person** with Claude mirroring it; the retention jobs (R15, R16).
- [ ] **Passkey unlock** (Face ID / Windows Hello) after the idle lock.
- [ ] **Privacy curtain** on the reception PC (blur after 60 s idle, PIN to resume); **app-switcher cover**.
- [ ] Weekly encrypted backup to Drive (Claude).
- [ ] Owner-only **states page**: every component and state in light and dark, on a Sample Person, used as the QA sheet before each release.
- [ ] Offline outcome queue with a "Not sent yet" marker (only if poor signal proves to be a problem).
- [ ] iOS splash images.

### 14.5 Before booking (December to early January; Hamza picks the moment, and no date is stored)

- [ ] Verify the Dentally availability endpoint for this site.
- [ ] Booking templates (approved, checked).
- [ ] **Readiness check**, **Booking board**, **Book next** with the slot picker, family back-to-back, the Dentally reference on the card.
- [ ] **Release size** control with the diary-capacity check; **Rebook** list from Dentally no-shows and cancellations.
- [ ] Overview tiles swapping one for one; booking KPIs; bookings per person in Team.
- [ ] Privacy curtain compulsory on the front-desk PC.
- [ ] **Dry run on a copy of the data**, then the switch (2FA).

---

## 15. Questions for Hamza before Monday

These are the assumptions the spec makes. Each needs a yes or a correction.

1. **Shifts:** the receptionist works Mon–Fri 09:00–17:00 and Hamza takes evening call-backs Mon–Thu 18:00–20:00. Correct?
2. **Hold the paid text** for 60 minutes during staffed hours while we ring fresh sign-ups first (D24): on by default?
3. **Calling from:** the receptionist runs Ring next **on the clinic mobile** on Monday (D20), with the laptop for everything else. OK?
4. **Caller ID:** can ONSIM make the clinic mobile show **01592 214225** on outgoing calls? A recognised number gets answered more often.
5. **The laptop:** is info@ signed in there (for `mailto:`), and is WhatsApp Desktop linked to the clinic WhatsApp Business account?
6. **Costs:** what does one text cost (for "money saved"), and what did the leaflet and banner print runs cost (for cost per sign-up by source)?
7. **Blocked names:** please type the names we must never mention into Settings › Wording yourself on Sunday. They are deliberately not written in this document.
8. **Sunday call-backs:** allowed only if someone is rostered (D23)?
9. **Retention:** a review prompt 6 months after "Not going ahead", and a hard limit of 12 months after you switch to booking (D16)?
10. **Reception 2FA:** required from week 2, or optional?

---

## Appendix A: scores

| Proposal | Judge 1 | Judge 2 | Judge 3 | **Total** | Role in this spec |
|---|---|---|---|---|---|
| **Owner command centre** | 39 | 42 | 41 | **122** | The shell: Overview, Needs you, Team, accountability from taps, capacity, booking switch, metric definitions |
| **Receptionist-first** | 40 | 41 | 39 | **120** | The call loop: Ring next, Got details with read-back, Practice Patient, They asked, Ask Hamza, handset, cool-off, Hidden right now |
| **GHL parity** | 37 | 41 | 38 | **116** | Capability: Claude will and the one-text meter, phone health, server-side window, hash-chained audit, Lists and bulk, the template set, HANDOFF corrections |
| **Brand craft** | 34 | 35 | 32 | **101** | Craft: one gold per screen with a lint, neutral stages, slate and burnt orange, folded lanes, empty states, privacy in the design |

Each judge's total is the sum of five criteria, each out of 10. Winners: judge 1, receptionist; judges 2 and 3, owner.

| Criterion (J1 / J2 / J3) | Owner | Receptionist | GHL parity | Brand craft |
|---|---|---|---|---|
| Usability | 7 / 8 / 8 | 10 / 10 / 9 | 6 / 8 / 7 | 8 / 8 / 7 |
| Capability | 8 / 8 / 8 | 8 / 8 / 8 | 10 / 10 / 9 | 7 / 7 / 6 |
| Owner value | 10 / 10 / 10 | 7 / 7 / 7 | 8 / 9 / 8 | 6 / 6 / 6 |
| Brand | 8 / 8 / 8 | 9 / 8 / 8 | 8 / 8 / 8 | 7 / 7 / 7 |
| Buildability | 6 / 8 / 7 | 6 / 8 / 7 | 5 / 6 / 6 | 6 / 7 / 6 |
