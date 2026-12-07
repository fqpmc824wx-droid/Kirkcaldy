# The Lead Desk (KD Team)

The Lead Desk is the waiting-list tool for **Kirkcaldy Dental & Implant Clinic**, a new NHS dental practice opening soon in Kirkcaldy. It lives at **https://team.kirkcaldydental.co.uk** and installs on a phone as **KD Team**.

It is a small, self-hosted CRM in the style of GoHighLevel:
- **Reception (Amy)** rings the people who signed up, one at a time (Ring next). She takes each person's date of birth and first line of address, plus their family, and logs what happened.
- **The owner (Hamza)** sees Overview, Team and the audit log, and sets the rules.
- **Claude** runs every hour (and checks every 15 minutes) through its own API (`/api/v1`). It puts details into Dentally, keeps the Google Sheet in step, sends the first-contact emails and the texts staff queue, and reads replies.

Three rules shape everything:
- **Texts cost money and go through Dentally only; the tool itself never sends one.** The one opener text is sent by the sign-up form ("she already got the opener"), and the database refuses a second opener. Staff may queue a text on a person's page (owner, 14 Nov): at most 160 plain characters, checked against the wording rule, never to someone who said stop, a wrong number, a landline or a person not going ahead, only once they are in Dentally, one waiting at a time and 3 per person unless Hamza overrides. Claude sends it through Dentally at its next check, 08:00–21:00 only, and the page shows Waiting to send → Sent (or Not sent and why).
- **The 14 Nov wording rule.** Patient-facing text may only describe the practice as "a new NHS dental practice, opening soon". The full list of banned phrases is in DESIGN.md §12.2. The build and the PHP tests fail if a template breaks it.
- **Nothing personal leaves the server unencrypted or ends up in a log.** Phone, email, date of birth, first line and notes are encrypted. Search uses blind indexes, and the audit log keeps readable only an allow-list of non-personal keys (ids, codes, counts, times): everything else, plus the reason, IP address and browser of each entry, is encrypted (17 Nov). Dentally's and Claude's error text is encrypted too, and logs are deleted after 60 days. The one outside party the server itself talks to is **Meta** (15 Nov, off until Hamza switches it on): it reads Facebook/Instagram form sign-ups, and, if "Share lead quality with Meta" is on, tells Meta each sign-up's stage by Meta's own lead id, never a name, number, email, date of birth or address (CONTRACT §17, DEPLOY.md part E).

## Where things are

```
crm/
  README.md            this file
  DESIGN.md            the product spec (screens, flows, rules, wording, §13 hosting, §14 scope)
  CONTRACT.md          the API contract between the front end, the PHP API and Claude
  DEPLOY.md            going live: Claude's Hostinger API steps, the one Squarespace DNS record, the owner's steps, the go/no-go and the Thursday switch; part E: the Meta link
  META_INTEGRATION.md  the build spec for the direct Meta link (Phase 0 + A and §11 lead quality built 15 Nov; chats later)
  api/                 the PHP back end (no framework, no Composer)
    public_html/       the web root's PHP: api/index.php, d/index.php, install/, .htaccess, .user.ini
    app/               PHP source, migrations, migrate.php, cron.php (lives OUTSIDE the web root)
    config/            secret.example.php only; the installer writes secret.php on the server
    storage/           logs/ (ids only, never patient values)
    tests/             the PHP suite (run.php) and the Apache check
    dev/router.php     local php -S router that behaves like .htaccess
    README.md          API layout, local development, SQL rules
  web/                 the front end: Preact + Vite + TypeScript, pre-built to web/dist/
    src/               screens, UI kit, API client, styles (self-hosted fonts)
    scripts/           budget.mjs (size, CSP and wording checks), stage.mjs (the Hostinger layout)
    tests/             smoke (mock API), real-api, apache-static
    README.md          build rules and front-end decisions
  tests/               the Monday acceptance check (acceptance.spec.js) and its synthetic data
  tools/
    package.py         builds dist/kd-team-upload.zip
    verify_upload_zip.py   checks that zip end to end under Apache + TLS (local only)
    import_from_prototype.py   moves the prototype tracker into the Lead Desk (at the cut-over)
    tests/             synthetic prototype export + offline tests for the import tool
  dist/                kd-team-upload.zip and its .sha256 (built output, safe to delete)
  screenshots/         screenshots from the acceptance run
```

On the server (DESIGN.md §13) the four folders sit side by side:

```
/home/u780084456/domains/team.kirkcaldydental.co.uk/      (its own website on the Hostinger Cloud Enterprise account)
  public_html/   index.html, assets/, sw.js, manifest.webmanifest, api/index.php, d/, install/, .htaccess
  app/           PHP source, cron.php, migrate.php
  config/        secret.php (written by the installer; chmod 600)
  storage/       logs/
```

Node never runs on the server. Only `public_html` is reachable from the web. `app/`, `config/` and `storage/` each also carry a deny-all `.htaccess`, in case one is ever uploaded into the wrong place.

## Building

You need PHP 8.2+ (with pdo_mysql, sodium and mbstring), Node 22 and npm. MariaDB 10.6+ or MySQL 8 is needed only for the tests.

```bash
cd crm/web
npm ci                     # once
npm run build              # typecheck → vite build → budget, CSP, gold (one fill + accents) and wording checks
cd ..
python3 tools/package.py   # → dist/kd-team-upload.zip (+ .sha256)
```

`tools/package.py` runs the build (skip it with `--no-build`), stages the Hostinger layout with `web/scripts/stage.mjs`, and checks it. It refuses to zip if it finds a `secret.php`, a key, a token, a log, `node_modules`, tests, dev tools, source maps or JSON in the web root, or synthetic test data. The zip is reproducible: the same sources give the same sha256.

## Testing

All tests run locally. They use synthetic data only (Ofcom drama numbers `07700 900xxx`, `@example.test` emails). Nothing contacts Dentally, Gmail, Meta, WhatsApp or anyone real. The MariaDB test user is set up as in `api/README.md`.

| Command (from `crm/`) | What it checks | Time |
|---|---|---|
| `php api/tests/run.php` | The PHP suite (327 tests on 6 Dec; 336 on 7 Dec with `test_99zzzzz_calls_v12`, plus 16 in `test_99zzzzzz_patient_file` for the V1.2 patient file (E), 15 in `test_99zzzzzz_people_v12` for the V1.2 People fixes (B) and 9 in `test_99zzzzzz_shell_v12` for the V1.2 shell fixes (C/D); 359 after the V1.2 merge, with B, C/D and E together, after merging the red-team fixes, the encrypted names and the redesign, and the integration review's fixes, `test_99zzz_review_fixes`, CONTRACT M42; `test_99_hardening` checks every audit row the suite wrote, then `test_99n_names` checks the encrypted names, M40, and that no name reached any log, and `test_99z*` the Find sort/filters and family fields): lint and SQL rules, migrations, installer (incl. **Skip for now**), auth (incl. the owner 2FA switch, the no-password device links, recovery codes and the code-only re-auth), security, erasure and the single-person export (nothing of an erased person left in any table), bulk-read limits, crypto, audit, cron, domain rules, Claude sync, Ring next, staff texts, Numbers, and the Meta link against a fake Graph server (webhook, instant sign-ups, Settings › Meta connection, lead quality). Its virtual clock starts at a fixed instant (Sun 15 Nov 2026, 12:00 UTC), so the dated tests pass whatever the wall clock says | ~45 s |
| `cd web && npm run build` | Types, bundle budget (< 130 KB gzipped since 7 Dec, while the old person page and call screen still ship next to the redesign; 121 KB, up from 120, for the sage dropdown that replaces the white iPhone select picker; 122 KB for "What they've told us", V1.2 F1–F3; 125 KB for the V1.2 Calls fixes, A1–A13; 127 KB for V1.2 section B, B1–B9, and the V1.2 shell fixes, C1–C9 and D1–D9; 130 KB with the V1.2 patient file, E1–E7, merged in), CSP rules, the gold lint (one fill, accents never a background), the wording lint | ~5 s |
| `cd web && npm run smoke` | Playwright at 1280 px and 390 px against a contract-shaped mock API (226 checks on 6 Dec, 287 on 7 Dec with the V1.2 shell fixes' part V12CD, 312 after the V1.2 merge (B, C/D, E), incl. no raw `{placeholder}` such as `{line1}` in the Read back step, in six parts that each run even if one fails, incl. the redesigned Calls (desktop and phone card), People (bulk Add to calls owner only), Numbers with Set targets, the Board and the owner's Overview still reachable, no "Claude" shown to the front desk on the person page and Board, a password refused at re-auth while the code is on, the recovery codes shown once, Export or erase, incl. nothing behind the idle curtain, the owner 2FA switch, the no-password device links, Settings › Meta connection, the focus ring and the gold accents) | ~1 min |
| `cd web && npm run smoke:real` | Playwright against the real PHP API and a fresh MariaDB (68 checks on 6 Dec, 67 after the V1.2 merge (the owner is never idle-locked, so the curtain check became "no curtain for the owner"), incl. A-Z by surname on encrypted names, Calls, the Practice Patient on Calls, Numbers v2 with Set targets, the recovery codes at set-up, exporting one person to a file and erasing them, incl. a one-tap link on an iPhone and an empty page behind the idle curtain; any time of day) | ~1 min |
| `node tests/acceptance.spec.js` | **The acceptance check** (DESIGN.md §14.1, plus staff texts through Claude and the Meta link against the fake Graph server), end to end: the staged layout, the real installer, a synthetic import, both roles, laptop and phone, and a one-tap sign-in link on a phone (241 checks, 19 items; the owner re-auths with his code) | ~4 min |
| `python3 -m unittest discover -s tools/tests` | The import tool's mapping, and the zip check's list of personal values, offline, incl. `--refresh` against a local fake server, same-name family members, the Apache slow-client limits and no SQL on a dropped plain name column (30 tests) | < 1 s |
| `sudo python3 tools/verify_upload_zip.py` | **The upload zip itself** (87 checks): extracted into a fresh folder, served by Apache + mod_php + TLS with the real `.htaccess`, the installer in production mode against a fresh database, migrations, both cron jobs, sign-in with 2FA, denies and headers, the import tool (dry run, real run, re-run), and the go/no-go checks through the API, and a one-tap sign-in link (a GET does not use it up, the tap signs the device in with a persistent 90-day cookie, a used link refuses, re-auth answers "ask the owner", the owner signs the device out), and the security hardening on the real stack: after install + import no phone, email, date of birth, address or note sits in any plain column (names and postcodes are the only plain personal values, until S2); search works only by POST and never reaches Apache's access log; `php app/cron.php backfill` on a simulated upgrade (0014 waits, the backfill encrypts, 0014 drops the old columns); the single-person export (fresh 2-step code, no-store); erasing a test person leaves none of their values in a full database dump, in storage/ or in Apache's logs, and the audit chain still verifies; `/api/health` shows the zip's own `build` (134 checks in all after the integration review) | ~20 s |
| `sudo php api/tests/apache_check.php` | The `.htaccess` rules under Apache over TLS (repo copy) | ~5 s |

The two Apache checks need root, `apache2` and `libapache2-mod-php`. Hostinger runs LiteSpeed, which reads the same `.htaccess`.

## Going live and updating

- **First install:** follow **DEPLOY.md**. In short: after Hamza's OK, Claude uses the Hostinger API on the Cloud Enterprise account `u780084456` to make `team.kirkcaldydental.co.uk` its own website, set PHP 8.3, make the database, upload and unpack the zip next to `public_html` and turn on the free SSL. Hamza adds **one** A record (`team` → `88.222.219.199`) at Squarespace (never touching MX, SPF or the nameservers), runs `/install/` (it writes `config/secret.php`, offers his 2-step code with a **Skip for now** button (his choice, 15 Nov: 2FA later), shows Claude's token once and locks itself), backs up the keys file, and invites Amy. Claude adds the two cron jobs. The go/no-go is Wednesday 18 Nov 18:00, the switch Thursday 19 Nov 08:00 (fallback Monday 23 Nov).
- **Update:**
  1. Run `python3 tools/package.py`.
  2. Claude uploads the zip through the Hostinger API and unpacks it over the top (DEPLOY.md A4–A5). It never contains `secret.php`, so keys and data stay as they are.
  3. Run `php app/migrate.php` once, as a one-off cron job (DEPLOY.md "Updating later"). Migrations are safe to run again.
  4. Check `/api/health` shows the `build` that `package.py` printed (an old or half-unpacked copy shows another one). Back up first and restore the database and `storage/` together (DEPLOY.md "Backing up and restoring").
  5. Hashed assets let browsers pick up the new front end. `sw.js` caches only the app shell.
- **Back up `config/secret.php` offline.** Without its keys, every encrypted field is unreadable. Never keep it next to database backups.
- **Claude's token** is rotated in Settings › Claude & API. Its one-off `import:write` scope ends at **Mon 23 Nov 12:00 UTC** by default (it covers the Thursday switch and the Monday fallback). Hamza can move it there (re-auth, at most 14 days ahead), and an install after that date keeps it open for 48 hours.

## Moving the prototype across (at the cut-over, Wednesday evening: DEPLOY.md D4)

`tools/import_from_prototype.py` reads a JSON export of the prototype tracker (its `leads`, `activity` and `outbox` collections) and posts it to `POST /api/v1/import` (CONTRACT.md §12.2.15) as Claude:

```bash
export LEAD_DESK_TOKEN='kd_…'      # Claude's token from the installer; never on the command line
python3 tools/import_from_prototype.py export.json --offline   # map and check here; sends nothing
python3 tools/import_from_prototype.py export.json --dry-run   # the server checks every lead, saves nothing
python3 tools/import_from_prototype.py export.json             # the real import; safe to run again
```

**Refresh (6 Dec):** `--refresh` (also with `--dry-run` or `--offline`) sends `refresh: true`, so leads an earlier run imported (same `ref`, e.g. the 298 of the 2 Dec trial) are **updated** from the newer export instead of skipped: details, DOBs and addresses, new family members, stage and follow-up, tags, Stop, background notes and only the history rows not already there. Each answers `updated` or `unchanged`, and the tool prints the counts. A refresh never deletes a person, never lifts a Stop and **queues nothing** (no text, email, Dentally push or note); warnings such as `dentally_not_updated` and `stop_dentally_note_not_queued` say what a person must do in Dentally. Work done in the Lead Desk since the import (stage, call-backs, phone, details, renamed or erased family members) is **kept** and reported as `crm_newer:...` and similar warnings. Refs new to the Lead Desk are created as on a normal import (their pending Dentally pushes and Stop notes are queued). Try `--dry-run --refresh` first and read the warnings. `import:write` must still be open (Settings › Claude & API).

Options:
- `--user-map users.json` maps the prototype's user ids to Lead Desk emails (`{"<id>": "amy@…"}`). The export may carry this as `users`.
- `--report out.json` writes the results: ids, results and warning codes only.
- `--out payload.json` writes the mapped payload. It holds personal data: chmod 600, and delete it after.
- `--queued-texts stop|carry|note` decides what happens to texts still waiting in the prototype's outbox (I10). The default, `stop`, lists them (by id) and sends nothing.
- `--batch`, `--limit`, `--base-url` (or `LEAD_DESK_URL`), `--x-kd-auth`, `--reapply-stops`.
- `--cafile` and `--allow-http` are for local tests only. Plain http is allowed only to 127.0.0.1.

It prints prototype ids, counts and warning codes only. It never prints a name, number, email, date of birth or address.

**Import decisions** (where the spec is silent):

| # | Decision |
|---|---|
| I1 | **"She already got the opener."** Every lead is sent with `text_sent_at` and `first_email_sent_at` set to its sign-up time: the sign-up form texted and emailed everyone. There are a few exceptions. No text for a landline or a missing number. No email when there's no address. People added by hand (`manual`) get neither, unless the prototype's outbox shows a sent text. An explicit `textSentAt` / `firstEmailSentAt` in the export (a time, or `null` for "didn't go") wins. The server takes every imported person's one-text slot whatever is sent, and queues no first email and no text |
| I2 | `ref` is `proto:<prototype id>`, or `sheet:<row>` when the export has no ids. Re-runs are skipped by the server (`already_imported`). Each request has its own idempotency key, so a retry after a lost answer replays it instead of running it twice |
| I3 | Naive times are UK local (Europe/London, with a built-in BST rule if the machine has no tz database). A follow-up with a time becomes a call-back for anyone on shift. A follow-up with only a date becomes a ring that day |
| I4 | A row with no name, no sign-up time and nothing to estimate it from, or an unknown stage, is held back and listed as `NOT SENT`. It is never guessed. A missing sign-up time is estimated from the earliest known time and flagged `signed_up_estimated` |
| I5 | Dates of birth are read from `YYYY-MM-DD` or `DD/MM/YYYY` only. Anything else (two-digit years, impossible dates) is dropped with a note. The first line of the address is the part before the first comma |
| I6 | The prototype's `pendingDetails` that aren't synced become pending persons, so Claude's `push_dentally` creates them. If the person is already in Dentally, the import can't queue an update: it notes `pending_update_not_synced`, and Claude must make that update itself |
| I7 | Known tags carry over (Wrong number, Phone not working: use email, Asked about private, Moved away, Duplicate). "Landline" is worked out from the number. Any other tag, and the reason for Not going ahead, is kept in the Earlier notes |
| I8 | A tag that says the person said stop (or a `stop` / `doNotContact` field) becomes a full **Stop** through `POST /api/v1/leads/{id}/stop` after the import. That includes a lead the import matched to an existing one. A re-run doesn't set it twice unless you pass `--reapply-stops` |
| I9 | Prototype texts in the history are kept as notes ("Text in the old tracker…"), so they never show as "the one text". Call outcomes map to the tool's codes (No answer → `no_answer`, and so on). Unknown user ids become "System" |
| I10 | **The prototype's outbox (15 Nov).** Texts it **sent** go across as `staff_texts` with status `sent`: they show as Sent and count toward the 3-texts-per-person limit. Texts still **queued** stop the run by default: the cut-over order (DEPLOY.md D4) is to stop queuing at 20:45, let Claude's last prototype run deliver or block them by 21:00, then export. If one is left, `--queued-texts carry` queues it in the Lead Desk (Claude sends it through Dentally after 08:00, with every check again; words that break the house rules stay behind as a note), and `--queued-texts note` keeps it as history only. Blocked ones are left out (the history has them). Carry keeps the Lead Desk's rules: sent ones are counted first, then at most one waiting text per person and never past 3 sent or waiting; the rest stay behind as a note (`staff_text_dropped`), and Claude's claim cancels any that would still go past the cap (`over_cap`) |

## Status (15 Nov)

- **Owner 2FA: off for now (15 Nov, owner: "Forget all this two factor right, that can be done later. I just want it live for the caller.").** One switch, "owner 2FA required" (the setting `owner_2fa_required`, CONTRACT §2.1). The installer's 2-step page has **Skip for now**, and a fresh install records the switch off. An owner without a code then signs in with email and password; anyone who has turned the code on is always asked for it. Hamza turns the rule on later in Settings › My account (**Ask every owner for the code**, with his password; logged), no update needed. An owner without a code is then taken to the existing set-up screen, never locked out. The code's own default is on, and migration 0010 seeds it on for any install that existed before. Nothing else about sign-in changed: lockouts, rate limits, the audit chain, re-auth, the idle lock, CSRF and sessions are as they were.
- **Go-live plan:** Amy uses the prototype on Monday 16 Nov. The Lead Desk switches on Thursday 19 Nov at 08:00 after a Wednesday 18:00 go/no-go (fallback Monday 23 Nov). See DEPLOY.md.
- **Built for go-live (15 Nov):** staff texts through the Dentally outbox (CONTRACT §9.22, M25), Numbers v1 (§9.24), the configurable import permission (M26), the Practice Patient out of hours (M16), and the import of the prototype's texts (I10).
- **Review fixes (15 Nov, after the security and acceptance reviews):** texts are one-waiting and 3-per-person per *person* even under two clicks at once; no paid text goes twice when Claude's lease runs out (`previously_claimed_at`, late reports accepted); nothing handed out after 20:45; a stricter wording check that still lets June or Jan be texted; accented names made plain; Dentally's opt-out stops further texts; at most 20 texts an hour per staff member; Claude's failure words kept out of the audit chain; 0007 moves the import end on an existing token; a call-back missed by a day no longer comes straight back after No answer; People/Numbers counts reconcile; phone layout fixes (CONTRACT §9.22–9.23, §12.2.7–9, §12.2.15; web/README W24).
- **The direct Meta link (15 Nov, owner: "connect my CRM directly to Facebook"):** Phase 0 (foundations), Phase A (instant Facebook/Instagram form sign-ups: webhook with signature, freshness and known-asset checks, the 5-minute safety poll, no duplicate person and no second opener alongside the sheet and Claude) and **Share lead quality with Meta** (the Conversions API: lead id + stage only), with Settings › Meta connection (write-only keys, lights, switches). Everything is **off** until Hamza follows DEPLOY.md part E. Tested only against the fake Graph server; nothing has called Meta. Chats (WhatsApp, Messenger, Instagram) are a later phase. CONTRACT §17; META_INTEGRATION §12 lists what was built differently or left out.
- **No-password links for the team (16 Nov, owner: "I don't even want there to be a password… Just make the data secure, make it encrypted").** Hamza sends each person their own one-tap link from Settings › Team & logins (**Add a team member › One-tap link**, the default for Reception, or **Make sign-in link**). They tap it once on their own phone or laptop and press **Sign in on this device**; that device then stays signed in for 90 days with no password, and signs itself out after 30 days without use. Each link works once and dies after 24 hours; a new link stops the old one. Hamza gets a flag each time someone signs in on a new device, sees each person's devices (**Devices**) and signs one or all of them out with one tap (which also cancels any link they haven't opened yet); **Turn off** still ends everything. No idle lock for these devices (there is no password to unlock with): the phone's own lock is the protection, and the person confirms it when they tap. Link users get Reception's permissions only, whatever their role says, and can never re-auth. **Hamza's own login keeps its password because it can see and change everything; his caller, IT person and cousin need none.** A browser where someone is already signed in never uses a link up. Patient details stay encrypted and every step is in the audit log. Details: CONTRACT.md §2.2 and M30 (with the one decision to confirm: signing devices out needs no password, D-C).
- **Security hardening before go-live, stage 1 (17 Nov, approved by Hamza; `docs/SECURITY-HARDENING-PLAN-2026-11-17.md` Step 0, B1, B9):** the audit log's allow-list and encrypted reasons, IPs and browsers (migration 0012); encrypted Dentally and Claude error text (reception sees only a count); logs kept 60 days; a password sign-in's cookie ends with the browser; nothing behind the idle curtain; "(unreadable)" instead of a broken page; the installer locked by a file and refusing to run without Argon2id; dev-only path overrides ignored on the server. **For Hamza (DEPLOY.md C0, C1, C3, C4, A8):** a 2-step code on your Hostinger login and nobody else's access, your own database password, your Lead Desk 2-step code and "Ask every owner for the code" before any real patient goes in, the keys backup on paper or a USB stick (never email or cloud), and Claude's Hostinger key cancelled straight after the deploy. Go-live is a fresh install. CONTRACT M31.
- **Security hardening before go-live, stage 2 (17 Nov, approved by Hamza; plan B2, B3, B4):** the short notes staff type (next step, what they said for a call-back, the Stop note, the Not going ahead note, the other contact's name, a flag's note) are stored only encrypted (migrations 0013 and 0014, and `php app/cron.php backfill` for notes saved before the update); the database no longer keeps the 4-digit pieces of phone numbers that could be turned back into numbers (searching part of a number still works, it checks the numbers themselves); and what staff type into search is never put in a web address, so it stays out of the server's logs and the browser history. Nothing looks different on screen. CONTRACT M32–M34.
- **Security hardening before go-live, stage 3 (17 Nov, approved by Hamza; plan B5–B8, CONTRACT M35–M38, migration 0015):**
  - **Sign-in:** once your 6-digit code is on, a re-auth (the "Check it's you" box) takes the code, not your password. Setting up or moving the code asks for a re-auth first. Turning it on gives **ten recovery codes**, shown once: write them on paper and keep them with the keys backup. Each signs you in once if you lose your phone (type it in the code box), and Hamza is told when one is used. Lost your phone: sign in with a recovery code, then My account › **Move to a new phone** (that also gives new codes). A wrong current password on Change password counts like a wrong re-auth.
  - **Hamza's alerts (Needs you):** a new API token, a new login or a new owner, a password sign-in from a new device or connection, Claude's token used from a new connection or 14 days from its end, a recovery code used, someone reading a lot of records very fast. Every token permission ends after 90 days (Settings › Claude & API › Rotate gives a new term). **Changing an owner's password also turns Claude's token off** (not the website form's): make a new one and give it to Claude.
  - **Erase and export (owner):** on a person's page, **Export or erase**. Type `EXPORT` (then why) to save a file of everything held on them for a subject access request; or type their name to erase them and their family for good, or one family member's first name to erase only them. The answer lists what to do by hand while Claude's half is not built (the sheet row, Meta's Leads Center, Dentally's own rules). DEPLOY "Erasing someone".
  - **Patient names are encrypted (6 Dec, M40):** names and family names are stored only encrypted, like phone numbers. Nothing changes on screen: search still finds "Sarah Mur" (a first name and the start of the surname), People still sorts A–Z, and the duplicate checks still work. The update for a site with people already on it has stages (migrate, then `php app/cron.php backfill`, then migrate again): DEPLOY "Updating later".
  - **Locked out (owner, no phone, no codes):** on the server, `php app/reset-2fa.php <email> --yes` (DEPLOY), then sign in with the password and set the code up again. For a reception login, **Switch to one-tap link** removes the code (the owner's Reset 2FA is in the API only: the app had no bytes left).
- **Monday release (DESIGN.md §14.1):** built. The acceptance check passes end to end (see `tests/acceptance.spec.js`, and CONTRACT.md §16 for the record).
- **Week 1 (§14.2):** only partly built:
  - built early: `/api/v1/intake` for fast intake
  - stubs or v0 only: the self-serve `/d/{code}` page (a neutral stub), Follow-ups, Messages and Team (Numbers is v1)
  - not built: the 6pm summary email, WhatsApps to confirm, Bounced emails, handset mode
- **Weeks 2–3:** not started, by scope.
- **Not tested:** on Hostinger itself (LiteSpeed, its PHP build, its database version, the API steps in DEPLOY.md part A), on real phones or diallers, or with real Dentally texts. The local Apache + MariaDB checks are the nearest stand-in.

## Rules for working on it

- Never commit or push from here, and never put a real secret in the repo. Only `config/secret.example.php` ships.
- Test data is synthetic only. Never put real patient names or numbers in fixtures.
- Never call out to the network from PHP, with one exception: `KD\Meta\Graph` (Graph v27.0 through `app/src/Meta/Transport/CurlTransport.php`, the only file that may open a connection; `test_00_lint` enforces it). Off production it reaches only a fake Graph server on 127.0.0.1. Claude talks to the API; the API talks to Meta and nobody else.
- SQL: bind every value, back-quote `` `lead` `` and `` `user` ``, and never use `NOW()` (`api/README.md`).
- Patient-facing copy comes only from the approved templates in DESIGN.md §12.
