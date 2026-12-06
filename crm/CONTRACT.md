# Lead Desk API contract (Monday release)

**Status:** Foundation and domain build, 14 Nov 2026. This contract and `DESIGN.md` are the spec. Front end (`crm/web/`) and domain code (`crm/api/app/`) follow this contract exactly. If you need to change it, change this file in the same edit, and tell the other engineer.

**Built and tested now (✅):** sessions, sign-in with Argon2id, owner TOTP with QR (and the switch "owner 2FA required", off for now: §2.1), lockout and rate limits, idle lock, invite and reset links, roles, CSRF and Origin checks, security headers, ETag/304, problem+json errors, field encryption and blind-index search (as a library), the hash-chained audit log and its viewer, settings, shifts, Claude tokens, the `/api/v1/runs` heartbeat, the installer, the migrations and the cron entry points.
**Domain, built and tested (✅, 14 Nov):** every Monday route of §8–§12: the home screens, people and the person page, Ring next, messages, templates and script, and the whole Claude sync (`/api/v1`), plus the domain cron jobs and the Practice Patient reset. **Where the build had to choose, or added a field, it is written down in §15. Front end: read §15.2 first.**
**Go-live additions, built and tested (✅, 15 Nov):** staff texts through the Dentally outbox (§9.22–§9.23, §12.2.7–§12.2.9, M25), Numbers v1 (§9.24), Claude's import permission now configurable with a Mon 23 Nov 12:00 UTC default (§7.10, §12.1, M26), and the Practice Patient's buttons at any hour (M16).
**The direct Meta link, Phase 0 + Phase A, and "Share lead quality with Meta", built and tested (✅, 15 Nov):** §17. Every switch is OFF until the owner turns it on; chats (Phases B and C) are not built. `META_INTEGRATION.md` is the build spec; where it and §17 differ, §17 is what was built.
**No-password device links, built and tested (✅, 16 Nov):** §2.2. Hamza's caller, IT person and cousin sign in with their own one-tap link (single use, 24 h); that phone or laptop stays signed in for 90 days (30 days unused signs it out). Owners keep a password. Decisions in M30.
**Security hardening, stage 1, built and tested (✅, 17 Nov):** the audit allow-list (reason, IP and browser encrypted, chain format `kd-audit-v3`), Dentally's and Claude's error text encrypted, logs kept 60 days, browser-session cookies, nothing behind the idle curtain, "(unreadable)" instead of a 500, the installer locked by a file and failing closed. Plan: `docs/SECURITY-HARDENING-PLAN-2026-11-17.md` (Step 0, B1, B9). Decisions in M31.
**Security hardening, stage 2, built and tested (✅, 17 Nov):** the short notes staff type (next step, call-back, Stop, Not going ahead, the other contact's name, a flag's note) are stored only encrypted, with `php app/cron.php backfill` for older rows (B2); the phone-fragment index is gone and a search on part of a number decrypts and checks the numbers (B3); search text is sent in a POST body, never in an address (B4: §9.1, §9.2). Decisions in M32–M34.
**Security hardening, stage 3, built and tested (✅, 17 Nov):** sign-in and 2FA (with the code on, only a code re-auths; setting up or moving the code needs a re-auth; ten single-use recovery codes; the owner's `POST /api/users/{id}/reset-2fa` and `php app/reset-2fa.php`; wrong current passwords counted), token ends and owner alerts (every token scope ends after 90 days; a token manager's password change turns Claude's token off; `security` flags for a new token, a new login, a new device or connection, a token from a new connection, a token about to end), **erasure and the single-person export** (§9.30–9.32), and bulk-read limits (per staff member: requests and different people shown, with a `bulk_access` flag; Claude reads someone only while a Dentally job for them waits). Decisions M35–M38.
**Patient names encrypted at rest, built and tested (✅, 6 Dec; plan S2, names):** `lead.name`/`first_name` and `person.first_name`/`last_name` are stored only encrypted (bound values in red-team R3's scheme, `Crypto::BOUND`: format 0x03 bound to the table, column and row, names padded to 64 bytes) with one exact-match `name_hmac`; migrations 0017 (add, then `php app/cron.php backfill`) and 0018 (drops the plain columns, waits with exit 3 until none is left), after 0016's re-seal. Search, A-Z sort, duplicates (R18, the name + DOB 409), the import refresh, erasure and the export work as before; no API shape changed. Decision M40; design `docs/NAME_ENCRYPTION.md`.
**Still 🔧 (answers `501 not_implemented`):** `GET /api/me/active` (handset mode, a Monday stretch goal) and `POST /api/v1/erasures/{id}/complete` (Claude's half of an erasure, week 3: nobody holds `erase:run` until then, and the staff erase lists the owner's own steps, §9.30). The self-serve page `/d/{code}` (week 1) still shows its neutral stub. `grep -n "'todo'" api/app/routes.php` lists the unbuilt routes.

Contents
1. Conventions
2. Session, sign-in and CSRF flow (§2.2 no-password device links, 16 Nov)
3. Errors
4. Polling and ETag rule
5. Shared objects
6. Auth and account endpoints ✅
7. Team, shifts, settings, audit and Claude admin ✅
8. Home screens ✅
9. People and the person page ✅ (staff texts §9.22–9.23 and Numbers v1 §9.24 added 15 Nov)
10. Ring next ✅
11. Messages, templates and script ✅
12. Claude sync `/api/v1` ✅ (Claude's half of an erasure 🔧 week 3; the staff erase is built, §9.30)
13. Decisions where DESIGN.md is silent
14. Who builds what, and the house rules every endpoint must keep
15. Domain notes: decisions, additions and changes
16. Integration run (the Monday acceptance check, end to end)
17. Meta link ✅ (Phase 0 foundations, Phase A instant sign-ups, lead quality to Meta; 15 Nov)

---

## 1. Conventions

| Topic | Rule |
|---|---|
| Base | Staff API: `https://team.kirkcaldydental.co.uk/api/…` (session cookie). Claude: `…/api/v1/…` (Bearer token). Same origin as the front end; **no CORS**, ever. |
| Format | Requests with a body send `Content-Type: application/json` (anything else → `415`). Responses are JSON (`application/json`) or problem+json (§3). Bodies are at most 1 MiB. |
| IDs | Every `id` in the API is a public **ULID** string (26 chars, `01J…`). Internal numeric ids never leave the server. The only exception is session ids in `GET /api/me/sessions`. |
| Times | Responses: ISO-8601 UTC with milliseconds and `Z`: `"2026-11-16T09:31:00.000Z"`. Requests: any ISO-8601 with an offset (`Z` or `+00:00`). The front end shows Europe/London 24-hour times. The **server clock** decides every time rule (window, cool-off, locks); the browser clock never counts. |
| Dates | Date of birth and other pure dates: `"YYYY-MM-DD"`. |
| Phone | In responses: `phone` is the display form (`"07700 900123"`), plus `phone_e164` (`"+447700900123"`) where a `tel:`/`wa.me` link is needed. Masked when Stop is on (`"07700 9•••••"`, no `phone_e164`). In requests: any format; the server parses UK numbers. |
| Money | Integer pence (`spend_pence`), owner only. |
| Concurrency | Every mutable record carries `version` (integer). Every write to it sends the `version` it was based on. On a mismatch: `409 version_conflict` with `current` (the fresh record). The UI shows "Hamza just updated this. [Reload]" and never overwrites silently. |
| Pagination | List endpoints take `page` (from 1) and `per_page` (max 100) unless stated, and return `total`. Feeds (audit, changes) use cursors (`before` / `since`). |
| Enums | Lower-case snake strings exactly as listed in §5.1. UI labels come from §5.1, never from the enum value. |
| Background requests | Polls and heartbeats send `X-KD-Background: 1`. They don't count as activity for the idle lock (§2). |
| Test time | `X-KD-Test-Now: <ISO>` moves the server clock **only** when `env` is `test` or `dev` and `allow_time_travel` is on. It is ignored in production. Playwright uses it for the 08:31 window check. |

---

## 2. Session, sign-in and CSRF flow

**Cookie:** `__Host-kd=<random 256-bit>`; `Secure; HttpOnly; SameSite=Strict; Path=/`. A password sign-in's cookie is a **browser-session cookie** (no `Max-Age`, no `Expires`; 17 Nov, V25): closing the browser ends it, and the server still enforces the 12 hours and the 30-minute idle lock. Only a device session (§2.2) has a persistent cookie. The server stores only SHA-256 of the cookie. Local plain-http dev uses `kd_dev` without `Secure`, set by the installer when the address is `http://localhost` or `http://127.0.0.1`. The front end never reads the cookie.

**CSRF token:** a 64-hex string returned by sign-in, by every session upgrade, and by `GET /api/me` (`session.csrf`). Keep it **in memory only**, never in localStorage. Send it as `X-CSRF-Token` on every `POST/PUT/PATCH/DELETE`. A missing or wrong token gives `403 csrf_failed`.

**Origin:** every unsafe request must carry `Origin` equal to the app URL (`https://team.kirkcaldydental.co.uk`). Browsers do this by themselves for `fetch`. If `Origin` is absent, `Referer` must start with the app URL. Otherwise `403 origin_failed`. This also applies to sign-in and invite acceptance, which have no session yet. Those two also require a JSON body, so a cross-site HTML form can't post them.

**Session states** (`session.state` in `GET /api/me`):

| State | Meaning | What works |
|---|---|---|
| `mfa_pending` | Password accepted; the TOTP code is still needed (anyone with 2FA on). Lasts 5 minutes. | `POST /api/auth/totp`, `GET /api/me`, `POST /api/auth/logout` |
| `totp_setup` | An owner without 2FA while **owner 2FA required** is on (§2.1). | `POST /api/me/totp/setup`, `POST /api/me/totp/enable`, `GET /api/me`, logout. Anything else: `403 totp_setup_required` |
| `active` | Fully signed in (reception, and an owner without 2FA while the switch is off) | Everything the role allows |
| `idle_locked` | Shown by `GET /api/me` only: `active`, but no activity for 30 minutes | `POST /api/auth/unlock`, `GET /api/me`, logout. Anything else: `401 idle_locked` |

A **device session** (signed in with a one-tap link, §2.2, `session.kind: "device"`) is never `idle_locked`: there is no password to unlock with. It ends after 90 days, or after 30 days without use.

**Flow (front end):**
1. App start: `GET /api/me`.
   - `401 unauthenticated` or `session_expired` → `/login`.
   - `200` → route by `session.state`, and keep `session.csrf`.
2. `/login`: `POST /api/auth/login {email, password}`.
   - The response is `{state, csrf}`, plus `me` when `state = active` (reception, or an owner without 2FA while the switch is off).
   - `mfa_pending` → the code screen → `POST /api/auth/totp {code}` → `{state: "active", csrf, me}`. The cookie and CSRF token are **rotated** here, so replace the stored token.
   - `totp_setup` → the 2FA set-up screen (§6.12–6.13). Enabling returns a fresh `{state, csrf, me}`. A `403 totp_setup_required` on any call means the switch went on meanwhile: reload `GET /api/me` and show the same screen.
3. Idle lock: after **30 minutes without an activity request**, any non-background call answers `401 idle_locked`.
   - Show the cream curtain, then `POST /api/auth/unlock {password}`.
   - Only requests *without* `X-KD-Background: 1` count as activity.
   - While she reads a screen without saving, send `POST /api/session/touch` at most once a minute on keydown or pointerdown, so reading doesn't lock her out.
4. The absolute lifetime is **12 hours** from full sign-in, then `401 session_expired` → `/login`.
5. **Re-auth** for sensitive actions (export, erase, undo Stop, Pause Claude, the practice-mode switch, blocked names, invite and reset links, tokens, user role and active changes):
   - The action answers `403 reauth_required`.
   - Ask for the password or code, `POST /api/auth/reauth {password}` or `{code}`, then retry. The window lasts 5 minutes (`session.reauth_until`).
   - **With the 6-digit code on, only a code re-auths** (B5, V36): `{password}` alone answers `400 validation_failed` ("Your 2-step code is on, so enter the 6-digit code…"), not counted. The code is the authenticator's, or one of the person's **recovery codes** (12 digits, used up; the app's one box may send it as `password`, which the server then treats as the code).
   - A fresh `totp_setup` sign-in counts as a re-auth for its first 5 minutes (the set-up screen has no re-auth box); after that the set-up answers `reauth_required` with "For safety, sign out and sign in again, then set up your code." `POST /api/auth/reauth` also accepts a `totp_setup` session.
   - A device (one-tap link) session can never re-auth: every re-auth route and re-auth step answers `403 ask_owner` ("Only Hamza can do this. Ask Hamza."), never `reauth_required` (§2.2).
6. Sign-out: `POST /api/auth/logout` → `204`. It clears the cookie and sends `Clear-Site-Data: "cache", "storage"`. Then drop all in-memory state.

**Sign-in limits:**
- 5 failures (password, code, unlock or re-auth) for one email in 15 minutes lock that account for 15 minutes. The lockout answers `403 account_locked` and raises a `login_lockout` flag. Sessions already open stay signed in, so a guesser can't throw Amy off mid-call.
- 20 failures from one IP in 15 minutes give `429 rate_limited`.
- Unknown emails behave exactly like real ones.

### 2.1 The switch "owner 2FA required" (15 Nov)

The owner, 15 Nov: "Forget all this two factor right, that can be done later. I just want it live for the caller." One switch, the setting `owner_2fa_required` (`KD\Auth\OwnerTwoFactor`):
- **Off for now.** A fresh install records it off when the installer finishes, whether Hamza pressed **Skip for now** on the 2-step page or set his code up. It is audited (`setting_change`, actor `installer`) and the installer writes `totp_skip` when skipped.
- **The code's own default is on.** Only an explicit `false` turns it off; a missing row counts as on. Migration 0010 seeds it on, so an install that existed before this update keeps asking every owner for a code.
- **Turned on or off later without an update:** Settings › My account › 6-digit code (2FA), owner only: `PATCH /api/settings {owner_2fa_required: true|false}` (§7.10). It needs a re-auth and is audited (`setting_change` with a plain reason).

What it changes, and nothing else (lockouts, rate limits, the audit chain, re-auth, the idle lock, handset pairing, CSRF and sessions stay as they are):

| | Switch off | Switch on (as before 15 Nov) |
|---|---|---|
| Owner **without** 2FA signs in (or accepts an invite) | `active` straight away with email + password; the `login` audit says `owner_2fa_required: false` | `totp_setup`: may only set 2FA up |
| Owner **with** 2FA signs in | `mfa_pending`: the code is always asked | `mfa_pending` |
| Reception | unchanged (`active`, or `mfa_pending` with 2FA on) | unchanged |
| Making someone without 2FA an owner (§7.3) | allowed | `422 not_allowed_now` "Ask them to turn on 2FA first." |
| An owner turning their own 2FA off (§6.14) | refused (`403`) | refused (`403`) |

**Turning it on while an owner has no code never locks them out.** Their next sign-in gets `totp_setup`. A session they already have open is moved to the same set-up: `GET /api/me` answers `session.state: "totp_setup"`, every other route `403 totp_setup_required`, the set-up routes still work (that session is never idle-locked, like a real `totp_setup` session), and `POST /api/me/totp/enable` upgrades it with a fresh cookie and CSRF token (`{state, csrf, me}`).

### 2.2 No-password device links (16 Nov)

The owner, 16 Nov: "I don't even want there to be a password. I just want them to go on there. It's only going to be one caller... my IT guy... my cousin... Just make the data secure, make it encrypted." A fully open link is not safe for patient details, so he chose this: **Hamza sends each person their own link. They tap it once and that phone or laptop stays signed in for 90 days, with no password ever. Each link works once and dies after 24 hours; he can sign anyone out with one tap.** Owners keep their password (M30, D-A): "Your own login keeps its password because it can see and change everything; your caller, IT person and cousin need none."

**Flow:**
1. Settings › Team & logins › **Add a team member** (Reception, **How they sign in: One-tap link**, the default for Reception) or **Make sign-in link** on a link user's row → re-auth → `{link:{url:".../invite/{token}", purpose:"device", expires_at}}` (§7.2, §7.4). Hamza WhatsApps it to that person himself.
2. Their phone opens `/invite/{token}`: `GET /api/invite/{token}` → `{purpose:"device", name, expires_at, device_days, here}`. The screen **Sign in on this device** names the person, says "By tapping, you confirm this phone or laptop locks with a passcode, fingerprint or Face ID", and has one button. A GET never uses the link up, so link-preview bots can't burn it.
3. The tap: `POST /api/invite/{token} {sign_in:true}` (Origin, JSON) → `200 {state:"active", csrf, me}` and a persistent device cookie. The house rules once, then Today. The owner gets a `new_device` flag.
4. A browser where someone is already signed in (a live session, any state) never uses a link up: the GET says `here: "you" | "someone_else"` (+ `here_name`), and the POST answers `409 signed_in_here`. A dead cookie (revoked or expired) is ignored and replaced by a fresh one.

**Rules for a device session** (`session.kind = "device"`; a password session is unchanged):

| Rule | Device session (one-tap link) | Password session (unchanged) |
|---|---|---|
| Created by | `POST /api/invite/{token}` on a device link, only on a browser with no live session | sign-in, the code, invite/reset links |
| Absolute expiry | `device_session_days` (setting, default 90, 1–90) from acceptance; not sliding. Lowering it applies at once: the effective expiry is `min(expires_at, created_at + current days)` | 12 h |
| Inactivity | signs itself out after `device_idle_days` (setting, default 30, 1–90) with no non-background activity (`last_active_at`) | 30-minute idle lock |
| Cookie | the same `__Host-kd`, HttpOnly, Secure, SameSite=Strict, Path=/, `Max-Age` = the lifetime + 14 days (persistent; the server enforces the end, and the spare days let a cookie that is still sent get `401 session_expired` with `sign_in:"link"`, so the device says "Ask Hamza for a new link" rather than showing a password form) | same, 12 h |
| Idle lock | never; unlock answers `403 ask_owner` | 30 min |
| Re-auth | impossible: re-auth routes and steps answer `403 ask_owner` | 5-minute window |
| Permissions | the role's, minus `Permissions::NEVER_ON_LINK` (every owner-only permission) | the role's |
| Rotation | a new 256-bit id and CSRF token at acceptance; no periodic rotation (M30 D-F) | rotated on upgrade |
| Limit | at most 5 live per person (`session.device_max`); the least recently used one is signed out (`device_limit`) | – |
| Owner told | a `new_device` flag on every acceptance | – |
| Signed out by | Sign out (Clear-Site-Data), the owner per device (§7.22) or all (§7.5) (both also cancel that person's unused links), turning the person off, a sign-in method switch, a role change, the device limit, 30 days unused (`device_unused`, also by the daily cron) | as today |

**Who may use a link:** a role holding none of `Permissions::NEVER_ON_LINK` (the owner-only set of migration 0002 plus `texts.override` and `meta.manage`); checked by permission, not by the name "owner", because roles are data (D28). Checked when a person is added or changed, when a link is made and when it is used. If a device session's person is later moved to such a role (or their method changed), the next request signs that device out (`401`).

**Signed out:** a `401` for a device session carries `sign_in: "link"`; the web app then shows **Signed out on this device** (with the server's words) instead of a bare password form.

**Update window:** the zip is unpacked before `migrate.php` runs. Until migration 0011 has run, password sign-in, `/api/me`, Team and invites work as before, and every device path answers `503 updating` ("Lead Desk is updating. Try again in a minute.").

---

## 3. Errors

Every error is `application/problem+json`:
```json
{
  "type": "https://team.kirkcaldydental.co.uk/problems/outside_window",
  "title": "Outside calling hours",
  "status": 422,
  "code": "outside_window",
  "detail": "Calls open at 08:00.",
  "fields": {"persons.0.dob": "That date is in the future."},
  "current": { },
  "retry_after": 60,
  "request_id": "a1b2c3d4e5f6"
}
```
- `code` is the stable key: switch on it.
- `detail` is **plain-English copy the UI may show as is**. Errors say what to do.
- `fields` appears only on `400 validation_failed` and `422 weak_password`. Keys are JSON paths into the request.
- `current` appears only on `409 version_conflict`.
- `retry_after` (seconds) appears only on `429`.
- Every response carries `X-Request-Id`, and a `500` repeats it in the body.

| Status | `code` | When |
|---|---|---|
| 400 | `bad_request`, `invalid_json`, `validation_failed` | Malformed input. `validation_failed` comes with `fields` |
| 401 | `unauthenticated`, `session_expired`, `idle_locked`, `mfa_required`, `bad_credentials`, `bad_code`, `token_invalid` | Who are you? |
| 403 | `forbidden`, `csrf_failed`, `origin_failed`, `reauth_required`, `ask_owner` (a one-tap-link device reached a password, re-auth or owner-only step, §2.2), `totp_setup_required`, `scope_missing`, `https_required`, `account_locked`, `account_inactive`, `already_installed`, `signature_failed` (the Meta webhook only, §17.1) | Not allowed |
| 404 | `not_found`, `invite_invalid` | |
| 405 | `method_not_allowed` | `Allow` header lists the methods |
| 409 | `version_conflict` (+`current`), `idempotency_conflict`, `lock_held` (+`held_by`), `duplicate` (+`matches`), `signed_in_here` (+`here`, `here_name`; a device link opened where someone is signed in: nothing is used up, §2.2), `name_unreadable` (a saved name won't decrypt and the edit gives only part of it: give the whole name, M39) | |
| 413 / 415 | `too_large` / `unsupported_media_type` | |
| 422 | House-rule refusals: `stop_on`, `outside_window`, `text_already_used`, `landline`, `paused`, `cooloff`, `sunday`, `tries_exhausted`, `not_allowed_now`, `weak_password`, `undo_expired`, `undo_claude_acted`, `text_blocked` (+`reason`), `text_cap` (+`reason`, `can_override`, `sent`). Meta (§17): `sending_off` (the send guard), `meta_refused` (Meta said no; built from its error code only) | The server refuses whoever asks. `detail` carries the reason in the words of §12.1 ("Stop is on", "Calls open at 08:00") |
| 429 | `rate_limited` | `Retry-After` header |
| 500 / 501 / 503 | `server_error` / `not_implemented` (a 🔧 route) / `not_installed`, `busy` (the sign-up lock is held: `Retry-After: 5`, §12.2.4), `meta_unavailable` (Meta can't be reached, or the webhook has no app secret yet), `updating` (a device-link path before migration 0011 has run, §2.2) | |

`undo_expired` and `undo_claude_acted` are new codes for §10.11; `text_blocked` and `text_cap` for §9.22 (15 Nov); `signature_failed`, `sending_off`, `meta_refused`, `busy` and `meta_unavailable` for §17 (15 Nov); `ask_owner`, `signed_in_here` and `updating` for §2.2 (16 Nov). `invite_invalid` now reads "This link has expired or was already used. Ask Hamza for a new one." Add new codes to `app/src/Core/Http/Problems.php` **and** to this table.

---

## 4. Polling and ETag rule (§13 "Live updates")

- Poll **only while `document.visibilityState === 'visible'`**:
  - every 30 s: `GET /api/shell`, plus the current screen's GET (`/api/today`, `/api/overview`, `/api/queue`, `/api/leads/{id}`, …)
  - handset mode (stretch): every 2 s
- Polls send `X-KD-Background: 1`.
- Every `200` JSON GET carries a strong `ETag` (a hash of the body). Send it back as `If-None-Match`. If nothing changed, the answer is `304` with an empty body: keep what you have.
- Every API response is `Cache-Control: no-store`, so the browser cache never holds patient data. Use `fetch(url, {cache: 'no-store', headers: {'If-None-Match': etag}})`, keep the ETag and the last body **in memory**, and treat `304` as "unchanged".
- **Patient data is never written to localStorage, IndexedDB or the service-worker cache** (§10.3). The service worker caches the app shell only.
- Offline: show the last data with "Offline · showing 14:32". Writes are not queued offline in v1: the button waits up to 30 s ("Saving… poor signal, we'll keep trying.") and then shows "Not saved. Try again."
- Overview's payload stays under 4 KB.

---

## 5. Shared objects

### 5.1 Enums and their UI labels

| Enum | Values → label |
|---|---|
| `stage` | `new` New · `awaiting` Waiting for reply · `tocall` To call · `callback` Call back · `complete` On the list · `booked` Booked in · `lost` Not going ahead |
| `next_step.type` | `ring` · `callback` · `whatsapp` · `email` · `check_reply` · `none` |
| `band` | `A` Morning 08:00–11:59 · `B` Afternoon 12:00–16:59 · `C` Evening 17:00–20:59 |
| `source` | `facebook` · `instagram` · `website` · `banner` · `leaflet` · `fbgroups` · `phone` · `walk_in` · `word_of_mouth` · `other` |
| `phone_type` / `phone_status` / `email_status` | `mobile` `landline` `invalid` `unknown` / `ok` `wrong` `unknown` / `ok` `bounced` `none` |
| `dentally_status` | `not_yet` ○ not yet · `pending` ◌ Going into Dentally · `in_dentally` ✓ In Dentally · `error` ■ Dentally error |
| `outcome` | `no_answer` (key 1) · `voicemail` (2) · `callback` (3) · `got_details` (4) · `wrong_number` (5) · `not_interested` (6) · `prefers_messages` (M) · `skip` (→) · `ask_hamza` (@) · `stop` (X). "I didn't ring after all" is `POST /api/dials/{id}/abandon`, not an outcome |
| `lost_reason` | `has_dentist` Already has a dentist · `moved_away` Moved away · `too_far` Too far · `by_mistake` Signed up by mistake · `doesnt_want_to_wait` Doesn't want to wait · `other` Other (note). The owner and the Board may also use `couldnt_reach` and `duplicate` |
| `skip_reason` | `not_now` Not now · `line_busy` Line busy · `needs_hamza` Needs Hamza · `language_hearing` Language or hearing: someone else · `other` Other |
| `stop.channels` | `all` · `call` · `whatsapp` · `email`. `how` (staff): `phone` · `whatsapp` · `email` · `in_person`. `how` (Claude): `sms` · `email` |
| `flag.kind` | `security` (17 Nov, M36: a new token, login or owner, a new device or connection, a token from a new connection or about to end, tokens turned off, a recovery code used; owner) · `bulk_access` (17 Nov, M38: a session or Claude read too many records; owner) · `unreadable` (17 Nov, M31: a stored value no longer decrypts; owner) · `ask_hamza` · `reply_to_check` · `dentally_error` · `missed_callback` · `not_reached` · `cant_reach` · `duplicate` · `details_differ` · `stop_undo_request` · `claude_down` · `retention_review` · `login_lockout` · `outbox_failed` · `audit_broken` · `meta_down` (§17.7: a broken token, subscription, webhook signature or lead read, or "not in the sheet"; owner) |
| `list` keys | exactly §3.6: `ring-today` `callbacks-today` `missing-dob` `family-to-get` `three-no-answers` `wrong-number` `replies` `stuck` `dentally-errors` `going-in` `not-reached` `cant-reach` `duplicates` `asked-private` `stopped` `not-going-ahead` `finish-these` |
| `question_key` | `Q_NHS` `Q_PRIVATE` `Q_OPEN` `Q_WHERE` `Q_REGISTER` `Q_FAMILY` `Q_LEAVE` `Q_NUMBER` `Q_OTHER` (§12.4) |
| `template_key` | WhatsApp `W1` `W2` `W3` `W3B` `W4` `W5` `W6` · email `E1` `E2` `E3` `E4` · Claude `C1` `T1` · script `S1`–`S5` · voicemail `V1` `V2` |
| permission | `account.self` `leads.read` `leads.write` `queue.claim` `outcomes.log` `sensitive.reveal` `details.write` `stop.set` `flags.resolve_own` `templates.read` `team.view_own` `settings.read` (reception and owner). Owner only: `stop.undo` `lock.break` `flags.resolve_any` `merge` `bulk` `lists.save` `templates.edit` `blocked_terms.manage` `rules.manage` `claude.pause` `practice_mode.switch` `money.view` `team.view_all` `audit.view` `export` `erase` `users.manage` `shifts.manage` `settings.manage` `api_tokens.manage` `practice.reset` `text.log_external` `meta.manage` (§17) |

The front end hides what `me.permissions` lacks. The server checks again on every call.

### 5.2 `CallingStatus`
```json
{"open": true, "start": "08:00", "end": "21:00", "closes_at": "2026-11-16T21:00:00.000Z",
 "opens_at": null, "minutes_left": 75, "warn": false}
```
Pill copy:
- `open && !warn` → "Calls open until {end}" (green ●)
- `warn` (≤ 15 min left) → "{minutes_left} min left" (burnt orange ▲)
- `!open` → "Calls open at {start}" (neutral, with a clock icon)

### 5.3 `UserRef` and `Actor`
```json
{"id": "01J…", "name": "Amy", "initials": "A"}
{"type": "user" | "claude" | "system" | "patient", "name": "Amy" | "Claude" | "System" | "Patient (link)", "user_id": "01J…" | null}
```

### 5.4 `NextStep`
```json
{"type": "callback", "at": "2026-11-16T09:30:00.000Z", "band": null, "note": "after school run",
 "said": "ring after the school run", "assigned_to": {"id":"01J…","name":"Amy","initials":"A"},
 "booked_by": {"id":"01J…","name":"Amy","initials":"A"},
 "status": "due" | "soon" | "late" | "missed" | "later",
 "label": "Call-back Mon 09:30"}
```
- `assigned_to: null` means anyone on shift.
- `status` follows the call-back windows: `soon` from −10 min, `late` at +15, `missed` at +30.
- `label` is server-written copy.

### 5.5 `Need`
`{"person_id": "01J…" | null, "first_name": "Rory" | null, "need": "dob" | "address" | "name_and_dob" | "family"}`. Placeholders have `person_id: null` and `need: "name_and_dob"`. The household `family` need carries `count` (the people still to name).

### 5.6 `LeadRow` (lists, People, Board cards, the queue pane, search)
```json
{
  "id": "01J…", "name": "Morag Baird", "first_name": "Morag", "initials": "M.B.",
  "age": 41, "household_size": 3, "family_badge": 2,
  "phone": "07700 900123", "phone_e164": "+447700900123", "phone_type": "mobile", "phone_status": "ok",
  "postcode": "KY1 2XX",
  "stage": "callback", "stage_days": 1,
  "needs": [{"person_id":"01J…","first_name":"Morag","need":"dob"}, {"person_id":null,"first_name":null,"need":"family","count":2}],
  "dentally": ["in_dentally", "pending", "not_yet"],
  "next_step": NextStep | null,
  "owner": UserRef | null,
  "lock": {"user": UserRef, "since": "…", "mine": false} | null,
  "stop": {"all": false, "call": false, "whatsapp": false, "email": false},
  "source": "facebook", "ad_name": "Ad B", "signed_up_at": "…",
  "claude_will": {"text": "Claude will email her at about 15:05", "at": "…"} | null,
  "tries": {"today": 1, "since_reached": 2, "bands_tried": ["A"]},
  "is_practice": false,
  "version": 7
}
```
- `age` and `household_size` never include a DOB. **Lists never show a DOB, only the age.**
- When Stop covers calls, `phone` is masked and `phone_e164` is omitted.

### 5.7 `Person`
```json
{
  "id": "01J…", "role": "main" | "member", "first_name": "Rory", "last_name": "Baird",
  "age": 11, "is_child": true, "birth_year": 2015,
  "dob_masked": "••/••/2015", "has_dob": true,
  "address_masked": "•• Example Road", "has_address": true, "postcode": "KY1 2XX",
  "needs": ["address"],
  "dentally": {"status": "pending", "patient_id": null, "error": null, "synced_at": null,
               "expected_at": "2026-11-16T10:05:00.000Z"},
  "details_source": "call", "confirmed_read_back": true,
  "details_taken": {"by": UserRef, "at": "…"} | null,
  "version": 3
}
```
- `expected_at` is `claude_run.next_expected_at`, for "◌ Going into Dentally (about 10:05)".
- The full DOB and address come only from `POST /api/persons/{id}/reveal` (§9.9), or are visible while being typed.

### 5.8 `Activity` (the timeline)
```json
{"id":"01J…","at":"…","actor": Actor,"kind":"call_out","outcome":"no_answer","band":"A",
 "template_key":null,"number_used":"main","text":null,
 "label":"Call · no answer (am) · 1 min","claude":false,
 "undone":false,"undo_until":"…" | null,"meta":{}}
```
- `kind` is the §6.6 enum.
- `text` is the decrypted note or reply, when there is one.
- `claude: true` draws the ◆ Claude badge.
- `undo_until` is set for 10 s after the actor's own undoable change.

### 5.9 `Flag`
```json
{"id":"01J…","kind":"missed_callback","lead": {"id":"01J…","name":"Kirsty Dow","initials":"K.D."} | null,
 "person_id": null, "created_at":"…","created_by": Actor,"text":"Missed call-back · K.D. 13:30 · Amy",
 "suggested": {"kind":"callback","at":"…"} | null, "assignee":"owner" | "anyone",
 "actions":[{"key":"ring_now","label":"Ring now","primary":true},{"key":"rebook","label":"Rebook"},{"key":"give_to_me","label":"Give to me"}],
 "resolved_at": null, "version": 1}
```
- Overview, Team and the 6pm email use **initials only**: show `lead.initials` there.
- **Only the first item's `primary` action is gold.**

### 5.10 `WhyNow`
`{"tier": "T1" | "T2" | "T3" | "T4" | "T5", "text": "Call-back she asked for, 09:30", "late": false}`. The text is server-written (§5.1.3).

### 5.11 `ClaudeInfo` (on a person)
```json
{"first_email_sent_at":"…" | null, "text_sent_at":"…" | null, "text_skip": false,
 "text_hold_until": null, "text_state":"used" | "held" | "queued" | "skipped" | "not_applicable",
 "text_label": "Text: used Fri 09:13",
 "will":[{"action":"send_email","template_key":"E1","at":"…","label":"Claude will email her at about 15:05 (\"We tried to ring\")"}]}
```
`text_state` drives the one-text meter: `not_applicable` covers a landline or Stop.

---

## 6. Auth and account endpoints ✅ (built and tested)

| # | Method and path | Auth | Request | Response |
|---|---|---|---|---|
| 6.1 | `GET /api/health` | public | – | `{ok, version, installed, time}` |
| 6.2 | `POST /api/auth/login` | public (Origin, JSON) | `{email, password}` | `200 {state, csrf, me?}`. Errors: `401 bad_credentials`, `403 account_locked {locked_until}`, `403 account_inactive`, `429 rate_limited`. A one-tap-link user (§2.2) never signs in by password: the hash check always runs once before any branching (an unknown email or a link user's NULL hash checks a fixed Argon2id dummy hash at the normal cost, so all three take the same time), then `401 bad_credentials` exactly like an unknown email. Their lockout flag reads "Someone tried to sign in as {name} with a password 5 times. {name} uses a one-tap link, so their devices still work…"; the lock never blocks their links or devices |
| 6.3 | `POST /api/auth/totp` | session `mfa_pending` | `{code}` | `200 {state:"active", csrf, me}` (cookie and CSRF rotated). `401 bad_code` (replayed and stale codes too); ±30 s drift is accepted. **A 12-digit recovery code** (`"1234 5678 9012"`, spaces or hyphens allowed) works once instead (B5): audited `recovery_code_used {count: left}` and the owner gets a `security` flag; a used one is a wrong code (counted) |
| 6.4 | `POST /api/auth/unlock` | session (also while idle) | `{password}` | `200 {ok:true}`. `401 bad_credentials` (counts towards the lockout). A device session: `403 ask_owner` (not counted, never signs out) |
| 6.5 | `POST /api/auth/reauth` | session `active`/`totp_setup` | `{password}` or `{code}` | `200 {reauth_until}`. `401 bad_credentials` / `bad_code` (counted on the session: the 5th signs it out). **With the code on (V36):** a code or a recovery code only; `{password}` alone → `400 validation_failed`, not counted. A device session: `403 ask_owner` (not counted) |
| 6.6 | `POST /api/auth/logout` | session (any state) | – | `204` |
| 6.7 | `GET /api/invite/{token}` | public | – | `{purpose:"invite"\|"reset", name, email, expires_at, password_rules:{min_length:12}}`, or for a device link (§2.2) `{purpose:"device", name, expires_at, device_days, here:null\|"you"\|"someone_else", here_name?}` (no email). Never uses the link up. `404 invite_invalid` for every miss; only an unknown token (bad format, no match) counts toward the per-IP limit, so re-tapping an old link never locks the clinic out. `429 rate_limited` |
| 6.8 | `POST /api/invite/{token}` | public (Origin, JSON) | `{password}`; a device link: `{sign_in:true}` only | Same as login: `{state, csrf, me?}`. `422 weak_password {fields.password}`, `404 invite_invalid` (used, expired, revoked, person off, or the link no longer matches the person's sign-in method). It signs out the user's other sessions. **Device link (§2.2):** `200 {state:"active", csrf, me}` with a persistent device cookie; `400 validation_failed` (`fields.sign_in` 'Tap "Sign in on this device".', or `fields.password` "This link doesn't use a password."); `409 signed_in_here` (a live session on this browser: nothing is used up); `503 updating`; `429`. Known refusals are audited `device_link_refused {reason}`, at most once per link and reason per day (re-posting a dead link can't grow the audit log); the account lock never blocks it, the per-IP limit does |
| 6.9 | `GET /api/me` | session (any state, also idle; background) | – | `Me` (below). Since 16 Nov also `user.sign_in_method` and `session.kind` (`password`\|`device`), `session.idle_lock` (bool) and, for a device, `session.device_idle_days`; a device session's `expires_at` is its effective expiry, its `state` is never `idle_locked`, and `permissions` leaves out `NEVER_ON_LINK` |
| 6.10 | `POST /api/session/touch` | session | – | `204`. The activity ping |
| 6.11 | `POST /api/session/device` | session | `{is_clinic_device: bool}` | `{is_clinic_device}`. The first-use WhatsApp question (§5.11); stored on the session and audited |
| 6.12 | `POST /api/me/totp/setup` (6.12–6.15 and 6.15b: a device session gets `403 ask_owner`) | session `active`/`totp_setup` | – | `{secret:"ABCD EFGH …", otpauth_uri, qr_svg_data_uri}`. Show the QR as `<img src={qr_svg_data_uri}>`. **Always needs a re-auth** (V35: a stolen session must not enrol its own authenticator); a fresh `totp_setup` sign-in has one for 5 minutes (§2 item 5) |
| 6.13 | `POST /api/me/totp/enable` | session `active`/`totp_setup` | `{code}` | `{state:"active", csrf?, me?, recovery_codes}`. A `totp_setup` session (or an open owner session the switch moved to the set-up, §2.1) is upgraded: new cookie and CSRF token, with `me`. Otherwise `{state:"active", totp_enabled:true, recovery_codes}` (Settings › My account). Needs a re-auth, like 6.12. **`recovery_codes`:** ten new single-use codes (`"1234 5678 9012"`), shown once (the app shows them in a box to close; the old ones stop working), so "Move to a new phone" also gives new codes. `GET /api/me` says `user.recovery_codes_left` |
| 6.14 | `POST /api/me/totp/disable` | session | `{code}` | `{totp_enabled:false}`. Reception only; the owner gets `403` whatever the switch says (an owner's code, once on, stays on). Deletes the recovery codes |
| 6.15 | `POST /api/me/password` | session | `{current, new}` | `{ok, other_sessions_signed_out:true, api_tokens_revoked:n}`. `401 bad_credentials` (V40: counted on the session like a wrong re-auth, the 5th signs it out with `401 unauthenticated`; the per-IP limit applies), `422 weak_password`. **A token manager's change (B6) also turns off every live Claude token** (not the create-only intake token): `api_tokens_revoked` says how many, and the owner gets a `security` flag to make a new one. A reset link used by a token manager does the same |
| 6.15b | `POST /api/me/recovery-codes` | session, re-auth | – | `{recovery_codes}`: ten new codes, shown once; the old ones stop working. `422 not_allowed_now` while the code is off. Not in the app yet (byte budget): "Move to a new phone" gives new codes too |
| 6.16 | `GET /api/me/sessions` | session | – | `{sessions:[{id, current, kind, created_at, last_active_at, last_seen_at, expires_at, ip, device:"Chrome on Windows", is_clinic_device, is_handset}]}` (`kind`, `expires_at`, `last_active_at` since 16 Nov) |
| 6.17 | `POST /api/me/sessions/revoke-others` | session | – | `{signed_out: n}`. "Sign out other devices" |
| 6.18 | `POST /api/me/rules-ack` | session | – | `{rules_ack_at}`. The house-rules card, once, logged |
| 6.19 | `POST /api/me/practice-card` | session | – | `{practice_card_dismissed_at}` |
| 6.20 | `GET /api/me/active` 🔧 | session `queue.claim`, background | – | Handset (stretch): `{lead: LeadRow \| null, lock_token, dial_started: bool}` |

**`Me`** (the full shape, for an `active` session; other states get only `user.{id,name,role}`, `session` and `server_time`):
```json
{
  "user": {"id":"01J…","name":"Amy","role":"reception","email":"amy@…","totp_enabled":false,"sign_in_method":"password",
           "rules_ack_at":null,"practice_card_dismissed_at":null},
  "permissions": ["account.self","leads.read","…"],
  "session": {"state":"active","kind":"password","idle_lock":true,"csrf":"64 hex","expires_at":"…","idle_minutes":30,
              "is_clinic_device":null,"reauth_until":null},
  "server_time":"…",
  "practice": {"mode":"waiting_list","calling": CallingStatus,"last_callback_time":"20:45","claude_paused":false}
}
```
- `rules_ack_at: null` → show the house-rules card first (§4.1).
- `practice_card_dismissed_at: null` → Today shows the Practice Patient card.

---

## 7. Team, shifts, settings, audit and Claude admin ✅

| # | Method and path | Permission | Request | Response |
|---|---|---|---|---|
| 7.1 | `GET /api/users` | `users.manage` | – | `{users:[UserAdmin]}` |
| 7.2 | `POST /api/users` | `users.manage` + re-auth | `{name, email, role:"owner"\|"reception", sign_in_method?:"password"\|"link"}` | `{user: UserAdmin, link:{url, purpose:"invite", expires_at}}`. Hamza sends `url` himself (D15). `400 validation_failed` (bad email, taken email, bad role). `sign_in_method` omitted means `password` (M30 D-B; the web form always sends it and defaults Reception to `link`). `link` gives `link.purpose:"device"` (§2.2); `400 fields.sign_in_method` "Owners sign in with a password." for a role holding a `NEVER_ON_LINK` permission; `503 updating` before migration 0011 |
| 7.3 | `PATCH /api/users/{id}` | `users.manage` + re-auth | `{version, name?, role?, active?, sign_in_method?}` | `{user}`. `409 version_conflict`. `422 not_allowed_now` when the owner would demote or turn off his own login, and ("Ask them to turn on 2FA first.") when someone without 2FA would become an owner while **owner 2FA required** is on (§2.1); while it is off that is allowed. Any role change signs the person out everywhere. Turning a user off revokes their sessions and links. **Users are never deleted**. `sign_in_method` (16 Nov, §2.2): → `link` clears their password and code (a separate update, never audited as values: the audit says only `sign_in_method` and `password`/`totp: "(removed)"`), signs them out everywhere and revokes open links; `422 not_allowed_now` "Owners sign in with a password." for an owner-level role or yourself. → `password` signs them out and revokes links; they then need a set-password link. Making a link user owner-level: `422` "Owners sign in with a password. Switch them to password sign-in first." |
| 7.4 | `POST /api/users/{id}/link` | `users.manage` + re-auth | `{purpose:"invite"\|"reset"\|"device"}` | `{link:{url, purpose, expires_at}}` (a device link adds `device_days`, `device_idle_days`: the Team screen's "stay signed in for…" wording). Single use, 24 h; any older open link stops working. `device` (§2.2) only for a link user; `422 not_allowed_now` "They sign in with a password. Switch them to a one-tap link first." / for invite or reset on a link user "They sign in with a one-tap link, so there's no password to set. Make a sign-in link instead." |
| 7.5 | `POST /api/users/{id}/sign-out-everywhere` | `users.manage` | – | `{signed_out:n, links_cancelled:n}`. Also ends device sessions (the Devices sheet's **Sign out all devices**) and cancels that person's unused invite, reset and sign-in links (a lost phone may hold one in WhatsApp); audited `session_revoke {scope:"everywhere", links_cancelled}`; no re-auth (M30 D-C) |
| 7.6 | `POST /api/users/{id}/unlock` | `users.manage` | – | `{user}`. Clears a lockout early and resolves its flag |
| 7.6b | `POST /api/users/{id}/reset-2fa` (17 Nov, B5) | `users.manage` + re-auth | – | `{user, signed_out:n}`: someone else lost their phone. Their code, a half-made set-up and their recovery codes are removed (a separate statement: never in the audit), every session of theirs is signed out, audited `totp_reset {reason:"owner_reset_2fa"}`. Their password still works; they set the code up again (an owner at once while the switch is on). `422 not_allowed_now` for yourself (use a recovery code, or `php app/reset-2fa.php <email> --yes` on the server, DEPLOY) and when there is nothing to reset. Not in the app yet (byte budget, M35): for a reception login, **Switch to one-tap link** also removes the code |
| 7.7 | `GET /api/shifts` | `settings.read` | – | `{shifts:[{user_id, name, patterns:[{weekday:1-7, start:"09:00", end:"17:00"}]}]}` (ISO weekday, 1 = Mon) |
| 7.8 | `PUT /api/shifts/{userId}` | `shifts.manage` | `{patterns:[{weekday, start, end}]}` | `{shifts}`. Replaces that person's weekly rota from today. Old rows are closed, never deleted. Audited |
| 7.9 | `GET /api/settings` | `settings.read` | – | `{settings:{calling_window_start, calling_window_end, last_callback_time, practice_mode, claude_paused, hold_text_minutes, cooloff_hours, …owner sees all}, editable:[…]}` |
| 7.10 | `PATCH /api/settings` | `settings.manage` (+ re-auth for `import_scope_expires_at` and `owner_2fa_required`) | `{calling_window_start?, calling_window_end?, last_callback_time?, hold_text_minutes?, cooloff_hours?, text_cost_pence?, import_scope_expires_at?, owner_2fa_required?}` | Same as 7.9. The window may be **narrowed only** (start ≥ 08:00, end ≤ 21:00); `cooloff_hours` must be ≥ 3. `import_scope_expires_at` (15 Nov, M26): an ISO time in the future, at most 14 days ahead; saving it also moves `import:write` on every live Claude token, and it is audited (`setting_change`). Without a re-auth in the last 5 minutes → `403 reauth_required`. `owner_2fa_required` (15 Nov, §2.1): `true` or `false` only, re-auth, audited with a plain reason. `device_session_days` and `device_idle_days` (16 Nov, §2.2): whole numbers 1–90 ("Between 1 and 90 days."), re-auth, audited; both apply at once to devices already signed in; no screen for them in v1. Otherwise `400 validation_failed` |
| 7.11 | `GET /api/rules` | `settings.read` | – | `{rules:[{key, name, enabled, locked, runs, params}]}` (read-only on Monday) |
| 7.12 | `GET /api/audit?before={seq}&limit=50&entity=&entity_id=&action=` | `audit.view` | – | `{items:[{seq, at, who, actor_type, action, entity, entity_id, changes:[{field, before, after} \| {field, hidden:true}], reason}], next_before, head:{seq, hash}}`. Personal fields, unknown fields and any container holding one are always `hidden`. `reason` is decrypted for this owner-only view (it is stored encrypted, M31) and is `null` once erased |
| 7.13 | `GET /api/audit/verify` | `audit.view` | – | `{ok, checked, head_seq, head_hash, broken_at, problem, anchor?, guard?}` (M39) |
| 7.14 | `GET /api/claude/status` | `leads.read`, background | – | `{heartbeat:"ok"\|"late"\|"never", last_run: Run\|null, next_expected_at, paused, runs:[Run ×20]}`. `late` = no run started for 75 min: draw the line red ("Claude hasn't checked in since 12:05"). Only an owner gets each run's `errors`; everyone else gets `errors: []` and `error_count` (M31) |
| 7.15 | `POST /api/claude/pause` | `claude.pause` + re-auth | `{paused: bool}` | `{paused}`. P1: `outbox/claim` then returns no `send_*` items |
| 7.16 | `GET /api/claude/tokens` | `api_tokens.manage` | – | `{tokens:[{id, name, kind, hint:"kd_AbCdEf…", scopes:[{scope, expires_at, active}], created_at, last_used_at, revoked_at}]}` |
| 7.17 | `POST /api/claude/tokens` | `api_tokens.manage` + re-auth | `{name, kind:"claude"\|"intake", scopes:[…]}` | `{token, details}`. **The token is shown once.** An intake token may only have `intake:create`. **Every scope ends** (B6): 90 days from now (`api.token_days`), `import:write` at its setting; `erase:run` is refused (`400`) until Claude's half of an erasure exists. The owner gets a `security` flag for every new token |
| 7.18 | `POST /api/claude/tokens/{id}/rotate` | + re-auth | – | `{token, details}`. The old secret stops working at once. Every scope but `import:write` gets a new 90-day term. The daily cron flags (`security`) a live token whose first scope ends within 14 days |
| 7.19 | `POST /api/claude/tokens/{id}/revoke` | + re-auth | – | `{details}` |
| 7.20 | `GET /api/claude/calls` | `api_tokens.manage` | – | `{calls:[{at, token, method, path, status, ms}] (last 50), feed_head}` |
| 7.21 | `GET /api/users/{id}/sessions` (16 Nov) | `users.manage` | – | `{sessions:[{id:"123", current, kind, device, created_at, last_active_at, last_seen_at, expires_at, ip, …}]}`: that person's live sessions, newest use first. Opening it resolves their open `new_device` flags ("seen by the owner"). `404 not_found`; `503 updating` |
| 7.22 | `POST /api/users/{id}/sessions/{sid}/revoke` (16 Nov) | `users.manage` (no re-auth, M30 D-C) | – | `{signed_out:1, links_cancelled:n}`. Also cancels that person's unused links (the lost device may hold one; make a fresh link for a device that still needs one). `404 not_found` "No such device."; `422 not_allowed_now` "That's the device you're using. Use Sign out instead." Audited `session_revoke {scope:"device", links_cancelled}` |

`UserAdmin` = `{id, name, email, role, active, has_password, totp_enabled, locked_until, last_login_at, last_seen_at, rules_ack_at, version, open_link:{purpose:"invite"|"reset"|"device", expires_at}|null, sign_in_method:"password"|"link", devices}` (`devices`: live device sessions, 0 before migration 0011).
`Run` = `{id, started_at, finished_at, next_expected_at, status:"running"|"ok"|"errors"|"failed", counts:{…}, errors:[…], error_count}` (`errors` only for an owner and in Claude's own `runs/finish` reply; stored encrypted, M31).

---

## 8. Home screens ✅

| # | Method and path | Permission | Response |
|---|---|---|---|
| 8.1 | `GET /api/shell` (background, 30 s) | `leads.read` | `{server_time, calling: CallingStatus, claude:{heartbeat, last_run_at, text:"Claude checked 14:05"}, counts:{ring_next, follow_ups (overdue + due now), replies, needs_you (owner), my_callbacks_today (reception)}, banners:[{kind:"shift_end"\|"quiet_hours"\|"offline_hint", text}]}`. Drives the rail and tab counts, the pill and the (!) badge |
| 8.2 | `GET /api/today` | `leads.read` | `{date_label:"Monday 16 November", greeting_name, calling, ring_next:{count, first_up:{lead_id, name, why}\|null, closed_text\|null}, tiles:[{key, label, count, alert:bool}] (4: callbacks-today, family-to-get, replies, new_since), finish_these:[{lead: LeadRow, dial_id, rang_at}], callbacks_today:[{at, lead: LeadRow, booked_by, assigned_to, status:"due"\|"late"\|"after_shift", note}], lists:[{key, label, count}], my_day: MyDay, claude_line, needs_you:[Flag] (owner only), practice_card:bool, sunday_text\|null, shift_banner\|null, empty_text\|null}`. All copy follows §4.3, for example "Calls open at 08:00. First up: 2 call-backs at 09:30." |
| 8.3 | `GET /api/overview` | `team.view_all` | `{date_label, updated_at, calling, claude, tiles:[4 × {key, value, unit, label, sub, compare:{delta, better, text}\|null, link:{list?, q?, header}}], needs_you:[Flag], team_now:[{user, status:"on_call"\|"active"\|"idle", since, dialled, reached, details, callbacks:{kept, due}, overdue}], queue:{to_ring, estimate_minutes, shift_left_minutes, text}, by_source:null}`. Tile keys: `signups_today`, `cost_per_complete` (Monday: `value:null`, `sub:"Waiting for ad data"`), `people_complete`, `reply_time`. **Initials only. Under 4 KB.** Comparisons are with the same clock time yesterday (§4.2). **Changed (§15.2):** `needs_you` holds the 4 most urgent flags in compact form (no `person_id`, `created_by`, `resolved_at`), and `needs_you_total` is the full count |
| 8.4 | `GET /api/my-day` | `team.view_own` | `MyDay = {dialled, reached, details_people, callbacks:{kept, due}, whatsapps, emails, notes, outcome_no_dial, skips}` (the same numbers as her Team row, D22) |
| 8.5 | `GET /api/team?day=today\|yesterday` | `team.view_all` | `{day, people:[{user, first_action_at, last_action_at, rota, dialled, reached, reach_pct, details_people, family_added, whatsapps, emails, notes, replies_handled, callbacks:{kept, due, missed:[{initials, at}]}, overdue, dialled_no_outcome, outcome_no_dial, skips:{total, by_reason}, sensitive_views, calls_per_hour:{"09":5}}], claude:{runs, ok, added, into_dentally, texts, emails}}`. The definitions are §9.1 |
| 8.6 | `GET /api/lists` | `leads.read` | `{lists:[{key, label, count, owner_only}]}`. Every §3.6 key, with live counts |
| 8.7 | `GET /api/flags?open=1&kind=&lead_id=` | `leads.read` | `{flags:[Flag]}`. The owner gets every open flag; reception gets `assignee = anyone` flags plus her own call-backs' flags |
| 8.8 | `POST /api/flags/{id}/resolve` | `flags.resolve_own` (the server also checks: owner-only kinds need `flags.resolve_any`) | `{action:"done"\|"ring_now"\|"rebook"\|"give_to_me"\|"try_again_7d"\|"email_only"\|"not_going_ahead"\|"use_new"\|"keep_dentally"\|"erase"\|"keep"\|…, note?, version, at? (rebook)}` → `{flag, lead?: LeadRow}`. Audited |

---

## 9. People and the person page ✅

| # | Method and path | Permission | Request | Response |
|---|---|---|---|---|
| 9.1 | `GET /api/people?list=&stage=&missing=dob\|address\|family&source=&who=me\|unassigned\|{userId}&signed_up=today\|7d\|30d&allowed=call\|whatsapp\|email&sort=due\|signed_up\|name&page=&per_page=` | `leads.read` | – | `{header:"23 people signed up today · 15 from Ad A, …", total, people_total, stopped_hidden, page, per_page, rows:[LeadRow]}`. Server-side sort and filter, 100 a page. Stopped rows appear only in `list=stopped` and in search; `stopped_hidden` counts the ones left out of this view, and the Everyone header says so ("29 sign-ups · 54 people including family · 1 stopped (see Stopped)"). `people_total` leaves out Not going ahead households, like Numbers (§9.24), so the two reconcile. **With search text** it is `POST /api/people` with the same filters as a JSON body (`{q, list?, stage?, …, page?, per_page?}`); a GET that carries `q` answers `400 validation_failed` (M34) |
| 9.2 | `POST /api/search` | `leads.read` | `{q}` | `{q, kind:"digits"\|"text", rows:[LeadRow ≤ 20], add_prefill:{phone?, name?}\|null, empty_text?}`. **4 or more digits** match anywhere in the main or other-contact number, in any format (`ContactIndex::searchDigits`: the stored numbers of people not erased are decrypted and checked, newest first, at most 20,000 per search; M33). Text matches the start of any word of the full name, of the sign-up or a family member who is not erased (names are encrypted: decrypted and checked in PHP, M39), email (exact, `ContactIndex::searchEmail`), postcode with or without the space, or a Dentally ID. No match: `empty_text:"No one matches '0770 090'. Try the last 6 digits of their number, or their postcode."`. POST so the text never sits in an address (access logs, history); `GET` answers `405`. CSRF and Origin are checked as for any write, and the reply is never stored as an idempotent reply (M34) |
| 9.3 | `POST /api/leads` (Add someone) | `leads.write` | `{name, phone?, email?, postcode?, source:"phone"\|"walk_in"\|"leaflet"\|"banner"\|"word_of_mouth"\|"facebook"\|"website", who_for:"adult"\|"family", form_people:1-4, consent_waiting_list:true, consent_how:"staff_phone"\|"staff_in_person", marketing_opt_in:false, persons?:[DetailsPerson], family_closed?:bool, duplicate_ack?: leadId}` | `201 {lead: LeadRow}`. The name and a phone or email are required, and `consent_waiting_list` must be `true`. `409 duplicate {matches:[{id, name, why:"same mobile"\|"same email"\|"same name and postcode", source, signed_up_at}]}` unless `duplicate_ack`. Stage is On the list if complete, otherwise New; `manual = 1`; history "Added by Amy (phone)" |
| 9.4 | `GET /api/leads/{id}` · `GET /api/leads/{id}?before={history_next}` | `leads.read` | – | `LeadDetail` (below). With `before`, `history` holds the next older page ("Earlier notes"), and `history_next` the cursor after it |
| 9.5 | `PATCH /api/leads/{id}` | `leads.write` | `{version, phone?, email?, alt_contact?:{name, phone}\|null, postcode?, preferred_channel?, owner_user_id?, family_closed?, form_people?, whatsapp_ok?}` | `{lead: LeadDetail.lead}`. A new phone after Wrong number resets `phone_status = ok`, moves the stage to To call with the next step due now, and **never queues another text** (§5.6). It re-runs the duplicate check (R18) |
| 9.6 | `POST /api/leads/{id}/stage` | `leads.write` | `{stage, version, lost_reason?, lost_note?, no_more_contact?:bool}` | `{lead}`. Guards: `complete` is refused while anything is missing (`422 not_allowed_now`, `detail:"Still missing Rory's DOB."`, `missing:[Need]`); `lost` needs `lost_reason`, and `no_more_contact:true` also sets Stop (all); `booked` is refused in waiting-list mode |
| 9.7 | `PUT /api/leads/{id}/next-step` | `leads.write` | `{version, type, at?, band?, note?, said?, user_id?\|null}` | `{lead, assigned_to, message:"17:30 is after your shift, so it goes to Hamza."}`. Call-backs are 08:00–`last_callback_time` (20:45), and on Sunday only if someone is rostered (`422 sunday`). Other follow-ups never land on a Sunday: the server moves them to Monday |
| 9.8 | `GET /api/callback-options?lead_id=&at=` | `leads.read` | – | `{quick:[{label:"Later today 17:30", at, assignee: UserRef, note?}], check:{at, ok, reason?, assignee}}`. Quick picks: *Later today 17:30 · This evening 18:00 · Tomorrow morning · Tomorrow after 17:00*; `at` checks a picked time. Rota-aware (§5.5) |
| 9.9 | `POST /api/persons/{id}/reveal` | `sensitive.reveal` | `{field:"dob"\|"address_line1", view_id}` | `{value:"1984-08-12" \| "14 Example Road", words?:"Sunday 12 August 1984", reveal_until}`. Writes **one** `view_sensitive` audit row per `(view_id, person, field)`. `view_id` is a random string per page view. The UI re-masks after 5 minutes or on leaving the page (D19) |
| 9.10 | `POST /api/leads/{id}/details` (Got details) | `details.write` | `DetailsSave` (below) | `DetailsResult`. **One transaction.** |
| 9.11 | `POST /api/leads/{id}/persons` | `details.write` | `{version, person: DetailsPerson}` | `{lead, person}` ("+ Add family member") |
| 9.12 | `PATCH /api/persons/{id}` | `details.write` | `{version, first_name?, last_name?, dob?, address_line1?, postcode?}` | `{person, lead}`. Same validation and pending rules as 9.10 |
| 9.13 | `POST /api/leads/{id}/stop` | `stop.set` | `{version, channels:["all"]\|["call","whatsapp","email" subset], how:"phone"\|"whatsapp"\|"email"\|"in_person", note?}` | `{lead, cancelled_outbox:n}`. Immediate, in one transaction: flags set, open outbox items for those channels cancelled, change feed `stop/set`, audit (§5.8) |
| 9.14 | `POST /api/leads/{id}/unstop` | `stop.undo` + re-auth | `{version, channels:[…], reason}` | `{lead}`. Owner only, audited |
| 9.15 | `POST /api/leads/{id}/notes` | `leads.write` | `{text}` (≤ 2000 chars) | `{activity, flag?: Flag}`. `@Hamza` anywhere in the text raises an `ask_hamza` flag. Notes are stored encrypted |
| 9.16 | `POST /api/leads/{id}/questions` | `outcomes.log` | `{question_key}` | `{answer, tag_added:"asked_private"\|null, opens:"ask_hamza"\|"family"\|null}`. Logs `activity.kind = question` |
| 9.17 | `POST /api/leads/{id}/tags` · `DELETE /api/leads/{id}/tags/{tag_key}` | `leads.write` | `{tag_key, version}` | `{lead}`. Fixed tags only on Monday |
| 9.18 | `POST /api/leads/{id}/ask-hamza` | `leads.write` | `{note}` | `{flag}`. Hidden from the reception queue until resolved |
| 9.19 | `POST /api/leads/{id}/inbound-call` (They rang us) | `outcomes.log` | `{version, outcome:"got_details"\|"callback"\|"prefers_messages"\|"not_interested"\|"stop"\|"question", extra:{…as 10.9}, note?}` | `OutcomeResult`. Not an attempt, but it counts as a reach. The cool-off doesn't apply |
| 9.20 | `GET /api/board?owner=&missing=&source=&sort=due` | `leads.read` | – | `{mode:"waiting_list", lanes:[{stage, label, hint, count, stuck, oldest_days, folded:bool, cards:[LeadRow ≤ 50]}]}`. The 7 lanes and hints are §4.8; `complete`, `booked` and `lost` come folded. Moves use 9.6 |
| 9.21 | `POST /api/practice/reset` | `practice.reset` | – | `{lead_id}`. Resets the Practice Patient (`PracticePatient::reset`) |
| 9.22 | `POST /api/leads/{id}/texts` (15 Nov) | `texts.send` (owner, reception) | `{template_key?: "X1".."X6", body, override?: bool}` | `{text: StaffText \| null, practice_text?, texts: TextsPanel}`. Queues **one staff text** for Claude to send through Dentally (outbox action `staff_text`, the words encrypted). Checks, in this order: the person (`422 text_blocked`, `reason` one of `stop_on` (a full Stop here or on another sign-up with the same mobile), `no_mobile`, `wrong_number`, `landline`, `not_mobile`, `phone_not_working`, `not_going_ahead`, `opted_out` / `no_mobile_in_dentally` (Dentally refused the last text for that reason: see below), `not_in_dentally`, `already_waiting` (a text waiting or with Claude for this **person**: this sign-up or another with the same mobile)); "Write my own" sent untouched (`400`, "Write your message after the greeting."); the words (`400 validation_failed`, `fields.body` plus `problems:[{code, message}]`: `empty`, `sms_chars` (only printable ASCII without the backtick, `£` and line breaks: no emoji; the message names the characters to take out), `too_long` (over 160 GSM-7 characters; `^{}\[~]\|` count two), and every house-rules code of §12.6 incl. `banned`, `dates`, `nhs_wording`, `texting`, `price`, `private`, `blocked_name`, also checked on the words flattened (line breaks and runs of spaces, "first-come", "N.H.S.") and with the text-only words `accepting`, `first come`/`first served`, `opening date` and any month or month abbreviation (`jan`, `feb`, `mar`…); the person's own first name in the greeting is exempt, so June, April or Jan can be texted); the limit (3 per person, sent or waiting, across sign-ups with the same mobile: `422 text_cap`, `can_override` true for the owner); then **at most `texts.per_hour` (config, default 20) queued per staff member per clock hour** (`429 rate_limited` with `Retry-After`; L6, no bulk messaging; a refused request doesn't count). The owner sends a 4th with `override:true` after a re-auth (`403 reauth_required` otherwise; reception gets `403 forbidden`). Curly quotes, dashes, ellipses and accented Latin letters (Łukasz, Zoë, Siobhán → Lukasz, Zoe, Siobhan; U+00C0–U+017F and Ș/Ț, the same on the web client) are made plain first. The request locks this sign-up and every other with the same mobile before it reads anything, so two people (or two tabs on two sign-ups) can't both pass "one waiting" or the cap. After Dentally refuses a text with `opted_out` the panel stays off for that person ("They've turned texts off in Dentally, so no texts."); after `no_mobile_in_dentally` it stays off until Claude has updated their Dentally record since (a `push_dentally` completed after the failure). CSRF + Origin like every staff write. Audited `text_queue` (the words are a hidden field), change feed `outbox/queued {action:"staff_text"}` (no words), history "Text queued for Claude to send through Dentally". The Practice Patient runs every check except the Dentally id and the limit, queues nothing and answers `practice_text` (M16). Queuing works at any hour; Claude sends only 08:00–21:00 |
| 9.23 | `POST /api/texts/{id}/cancel` (15 Nov) | `texts.send` (its author, or the owner) | – | `{text: StaffText, texts: TextsPanel}`. Only while it is still waiting (`queued`) **and Claude has never been handed it**: once claimed, `422 not_allowed_now` ("Too late: Claude is sending it now."); claimed before and back in the queue (its lease ran out), `422 not_allowed_now` ("Too late: Claude already had it, so it may have gone."). Cancel reason `cancelled_by_staff` |
| 9.24 | `GET /api/numbers` (15 Nov) | `leads.read` (owner and reception) | – | `Numbers = {signups, people, details_pct, calls_7d, by_day:[{date, label:"Sat 14 Nov", n}] (last 14 London days, from the first with a sign-up), stages:[{key, label, n}] (all 7), sources:[{key, label, n}], callers:[{name, n}] (staff, last 7 days), outcomes:[{key, label, n}] (every call ever)}`. Like the prototype's Numbers tab. `people` = household sizes (named + places still to name) of everyone not Not going ahead; `details_pct` = On the list or Booked in ÷ sign-ups. Calls are logged call outcomes (out and in) by staff, not skips or Ask Hamza, never undone ones. The Practice Patient, merged and erased records are left out. Counts and staff names only |
| 9.30 | `POST /api/leads/{id}/erase` (17 Nov, B7) | `erase` (owner) + re-auth | `{confirm, why?:"asked"\|"retention"\|"duplicate"\|"test"\|"other"}` | `{erased:true, id, persons, still_to_do:[…]}`. `confirm` is the person's name as shown, typed (case and spaces don't matter; never stored). Typed instead as **one family member's first (or full) name**, only that member is erased, as in 9.31 (`{erased:true, id:<person>, member:true, persons:1, still_to_do}`; two members with that first name: `400`, type the full name). `why` left out is `retention` while the lead's "erase or keep?" flag is open, else `asked`. A stored value that no longer decrypts never blocks the erase. Erases **the sign-up, everyone on it and every older record merged into it**, in one transaction: names become `(erased)`, every phone, email, postcode, DOB, address, note, other contact, Dentally error and earlier note is blanked (`Erase::PLAN`), history keeps its times and outcomes without the words, waiting messages and Dentally jobs are cancelled (`cancel_reason:"erased"`), `/d` links deleted, open flags closed, Claude's stored replies and run errors that name her removed, her Meta rows dealt with (`Meta\Erasure::forLead`), and her encrypted audit values deleted (`Audit::eraseValues`: the chain still verifies). Kept: ids, codes, times and counts, and `meta_lead_id`/`sheet_row`/Dentally ids, so the webhook, the poll and Claude's upsert answer `erased` and never recreate her (a `meta_lead_id` or folded-in key that is not a real Meta lead id, e.g. her mobile from a mis-mapped column, is removed instead). Her flags' audit values (a raise text, a closing note) go too, whatever they are tied to. Stored replies and run errors are matched on her ids, phones and email, and on full names as whole words only (never a first name alone). Audited `erase {reason, count, leads, audit_values}` (no personal value); change feed `erase/erase`. `still_to_do` is the owner's own checklist while Claude's half is 🔧 (clear the sheet row's cells, never delete the row; Meta's Leads Center, Dentally's own rules, the clinic phone and mailbox). `400 validation_failed` (name or `why`), `422 not_allowed_now` (the Practice Patient), `404` once erased. The app: **Export or erase** on the person page (owner), typing their name (or one family member's first name) |
| 9.31 | `POST /api/persons/{id}/erase` (17 Nov, B7) | `erase` + re-auth | `{confirm, why}` | `{erased:true, id, lead: LeadRow}`: one **family member** (`confirm` = their first name or full name). Their person row is blanked and marked erased, their history words, flags and waiting jobs go, the lead's undo snapshots go (they hold the household), their audit values are deleted. `422 not_allowed_now` for the main person ("Erase the whole sign-up instead.") |
| 9.32 | `POST /api/leads/{id}/export` (17 Nov, B7, V32) | `export` (owner) + re-auth | `{reason}` | Everything held about the sign-up and its people, decrypted: `{what, exported_at, sign_up:{consent, stage, stop, notes…}, contact, people:[{date_of_birth, address_line1, details_waiting_to_be_confirmed, dentally:{status, patient_id, error}, …}], earlier_sign_ups:[{sign_up, contact, people}], history:[{at, kind, outcome, by, text, undone}], messages:[…], notes_for_the_team:[{at, kind, text, closed_at, closing_note}], earlier_values:[{at, what, field, before, after}]}` (the older sign-ups merged into it, as erase covers; flags with their notes; undone history; the values the audit log still holds, never staff ips or browsers). A value that no longer decrypts reads `"(unreadable)"`. It covers **everyone on the sign-up**: for one family member's request, remove the others before sending (DEPLOY) with `Cache-Control: no-store` and `Content-Disposition: attachment`. Audited `export {what:"person", count}` with the reason encrypted (erased with her). `400` without a reason. The app: **Export or erase** → type EXPORT, then the reason; the browser saves the file |

**Bulk-read limits (17 Nov, B8, V38; M38).** People (9.1), search (9.2), a person's page (9.4), Show (9.9), the board and Hidden right now (10.x `GET /api/queue/hidden`) count **per staff member** (all their sessions together, so signing in again starts nothing afresh): (1) requests: each costs 1, plus 1 per 100 rows a list returns, `read_limit` (default 600) in 10 minutes; (2) **different people shown** in lists: each person counts once an hour however often a screen re-reads itself, `read_people_limit` (default 600) an hour. Over either, those routes answer `429 rate_limited` (`Retry-After`) until the window ends (other screens keep working), and the owner gets one `bulk_access` flag per person and window. Over `read_people_day_alert` (default 1,000 different people in a day) the owner gets a `bulk_access` flag and nobody is paused. Opening a person whose earlier notes are shown writes a `view_lead {field:"background_notes"}` access row, once an hour per session and person.

**`LeadDetail`**
```json
{
  "lead": {
    "…all LeadRow fields…": "",
    "email": "m.baird@example.test", "email_status": "ok", "whatsapp_ok": true, "preferred_channel": null,
    "alt_contact": {"name": "Janet", "phone": "07700 900456", "phone_e164": "+447700900456"} ,
    "allowed": {"call": true, "whatsapp": true, "email": true,
                "reasons": {"call": null, "whatsapp": "Landline: no WhatsApp", "email": null}},
    "form": {"people": 3, "who_for": "family", "registered_elsewhere": "not_sure"},
    "family_closed": false, "placeholders": 1, "household_complete": false,
    "consent": {"source": "meta_form", "at": "…", "text_version": "v1", "marketing_opt_in": false},
    "attempts": {"total": 2, "today": 1, "since_reached": 2, "bands_tried": ["A","B"],
                 "voicemail_left_at": null, "reached_at": null, "try_next": "evening"},
    "contact": {"last_at": "…", "last_channel": "call", "last_by": Actor, "cooloff_until": "…" },
    "claude": ClaudeInfo,
    "stop_detail": {"channels": ["all"], "reason": "asked us not to ring", "how": "phone", "by": Actor, "at": "…"},
    "lost": {"reason": "has_dentist", "note": null, "at": "…"},
    "tags": [{"key": "asked_private", "label": "Asked about private"}],
    "background_notes": "…",
    "duplicates": [{"id": "01J…", "name": "M. Baird", "why": "same mobile", "source": "website", "signed_up_at": "…"}],
    "sign_up": {"at": "…", "source": "facebook", "ad_name": "Ad B"},
    "texts": TextsPanel
  },
  "persons": [Person],
  "flags": [Flag],
  "banners": [{"kind": "stop"|"lock"|"cooloff"|"claude_will"|"duplicate"|"wrong_number"|"quiet_hours", "text": "…", "actions": [{"key","label"}]}],
  "history": [Activity], "history_next": "cursor"|null
}
```
- `alt_contact`, `stop_detail` and `lost` are `null` when there is none.
- `banners`: at most two; Stop replaces all the others. The copy is server-written, from §4.6.
- On Stop:
  - `allowed.*` are all false, and the front end **does not draw** Call, WhatsApp or Email at all
  - `phone` is masked
  - the page has no gold

**`TextsPanel`** (15 Nov, §9.22): `{allowed, blocked:{code, text}|null, can_override, practice, cap:3, sent, waiting, window:{open, start, end}, paused, templates:[{key:"X1".."X6", name, body (filled for this person)}] (empty while blocked), items:[StaffText] (newest first, last 20)}`. `allowed` is false while `blocked`, except the owner's `cap_reached` (`can_override`; his `blocked.text` reads "N texts already sent. Texts cost money: send another only if it is really needed."). `already_waiting` is per person (another sign-up with the same mobile counts). `StaffText.can_cancel` is false once Claude has ever been handed the text. The UI draws no panel at all under a full Stop.
**`StaffText`**: `{id, status:"waiting"|"sending"|"sent"|"not_sent", label:"Waiting to send" | "Waiting to send · goes after Tue 08:00" | "Sending now (Claude has it)" | "Sent Mon 09:31" | "Not sent", reason: plain English | null, body, template_key, by: Actor, at, sent_at, override, can_cancel}`.

**`DetailsPerson`**: `{id?: personId | null, role:"main"|"member", first_name?, last_name?, dob?:"YYYY-MM-DD", address_line1?, postcode?, duplicate_ack?: personId}`.

**`DetailsSave`**: `{version, persons:[DetailsPerson], family_closed?: bool, confirmed_read_back: bool, source:"call"|"whatsapp"|"email"|"staff_form", dial_id?}`
- Validation (§4.5) answers `400 validation_failed`, with `fields` like `persons.1.dob`:
  - "That date is in the future."
  - "That date doesn't exist."
  - "Over 110: check the year."
  - "Date of birth as day, month, year."
  - "Add a house number or house name."
  - "Use a UK postcode."
- **One detail is enough to save.**
- A name+DOB match on another lead gives `409 duplicate {matches:[{person_id, lead_id, name, dob_display:"03/05/2015", lead_name}]}` unless that person carries `duplicate_ack`. The choice is logged.
- After an outcome on a call, `confirmed_read_back` must be `true`.

**`DetailsResult`**: `{lead: LeadDetail.lead, persons:[Person], household_complete, stage, text_skipped: bool, details_differ:[personId], warnings:[{person_index, code:"outside_ky"|"under_16_main"}], next_step: NextStep|null}`
- Each saved person gets `dentally_status = pending` plus a `push_dentally` outbox item (R8).
- If the household is complete and the text hasn't been claimed, `text_skip = 1` and the `send_text` item is cancelled (R3).
- If family is still owed, the next step is the W2 WhatsApp at +2 working days (R20).

---

## 10. Ring next ✅

| # | Method and path | Permission | Request | Response |
|---|---|---|---|---|
| 10.1 | `GET /api/queue` (background) | `queue.claim` | – | `{calling, total, rows:[{lead: LeadRow, why_now: WhyNow}] (first 30), hidden_count, closed_reason:null\|"outside_window"\|"sunday"}` |
| 10.2 | `GET /api/queue/hidden` | `queue.claim` | – | `{rows:[{lead: LeadRow, reason:"cooloff"\|"stop"\|"locked"\|"tries_today"\|"skip"\|"ask_hamza"\|"not_reached"\|"wrong_number", text:"Contacted by Claude 1h ago · back at 11:05", back_at\|null}]}` |
| 10.3 | `POST /api/queue/claim` | `queue.claim` | `{lead_id?: id, practice?: bool}` | `200 {card: QueueCard}` or `200 {card:null, empty_text:"Everyone due today has been rung. Next call-back: 17:30, Callum Rennie."}`. `422 outside_window {detail:"Calls open at 08:00."}`, `409 lock_held {held_by: UserRef, since}`. Without `lead_id` it takes the next eligible person in tier order (§5.1.3) with the atomic conditional `UPDATE` of §5.1.1. That `UPDATE` must back-quote `` `lead` `` and bind the time: no `NOW()` |
| 10.4 | `POST /api/locks/{leadId}/renew` (background, every 30 s) | `queue.claim` | `{lock_token}` | `{expires_at}`. `409 lock_held` if lost (a break or expiry) |
| 10.5 | `POST /api/locks/{leadId}/release` | `queue.claim` | `{lock_token}` | `204` |
| 10.6 | `POST /api/locks/{leadId}/break` | `lock.break` | `{reason?}` | `{broken:true}`. Audited `lock_break` |
| 10.7 | `POST /api/dials` | `outcomes.log` | `{lead_id, lock_token, number:"main"\|"alt", source:"tool_phone"\|"tool_laptop"\|"handset"}` | `201 {dial_id, started_at, lock_expires_at (+10 min), tel_url:"tel:+447700900123", practice_text?:"Practice: this would ring 07700 900000", warnings:[{code:"cooloff", text}]}`. `422 outside_window \| stop_on \| tries_exhausted`. For the Practice Patient there is no `tel_url` |
| 10.8 | `POST /api/dials/{id}/returned` | `outcomes.log` | `{returned_at}` | `{away_seconds, label:"Rang 09:31 · away 3 min"}` |
| 10.8b | `POST /api/dials/{id}/abandon` | `outcomes.log` | – | `204`. "I didn't ring after all": `dial.status = abandoned`, not counted as a dial; the lock goes back to 3 min |
| 10.9 | `POST /api/leads/{id}/outcome` | `outcomes.log` | `OutcomeSave` | `OutcomeResult`. **One transaction:** activity, stage, next step, attempts and bands, flags, outbox items, change feed, audit, lock release (§5.1.1 step 5). The exact effects are the table in §5.1.4 and the ladder in §5.2 |
| 10.10 | `GET /api/finish-these` | `outcomes.log` | – | `{rows:[{lead: LeadRow, dial_id, rang_at}]}`. The caller's own dials with `no_outcome` |
| 10.11 | `POST /api/activity/{id}/undo` | `outcomes.log` | – | `{lead: LeadRow, toast:"Undone"}`. Within 10 s, only for the actor's own change; it writes a reversing entry and keeps both. `422 undo_expired`, `422 undo_claude_acted {detail:"Too late to undo: Claude has already emailed."}` |

**`QueueCard`**: `{lead: LeadDetail.lead, persons:[Person], why_now: WhyNow, lock:{token, expires_at}, position, total, history:[Activity ≤ 5], script: Script, callback_options:[…as 9.8 quick], offer_after:{no_answer:"W1"|null, voicemail:"W1"|null}, practice: bool}`.

**`OutcomeSave`**: `{outcome, version, lock_token, dial_id?: id|null, dial_source?: "other_phone", extra?: {…}}`
- With no `dial_id`, the UI first asked "Rang from another phone?" and sends `dial_source:"other_phone"`.
- `extra` by outcome:
  - `callback`: `{at, said?}` (08:00–20:45; Sunday only if rostered)
  - `got_details`: `{details: DetailsSave}`
  - `wrong_number`: `{who_answered?}`
  - `not_interested`: `{reason: lost_reason, note?, no_more_contact: bool}` (`reason` required)
  - `prefers_messages`: `{channel:"whatsapp"|"email"}`
  - `skip`: `{reason: skip_reason, note?}` (`reason` required)
  - `ask_hamza`: `{note}`
  - `stop`: `{channels:[…], how, note?}` (after the confirm step)

**`OutcomeResult`**: `{lead: LeadRow, activity_id, toast:"No answer logged · next try Tue afternoon", undo_until, offer:{kind:"whatsapp", template_key:"W1"}|{kind:"email", template_key:"E3"}|null, next_try:{at, band}|null, flags:[Flag]}`. The front end shows `toast` with [Undo] for 10 s, then auto-advances after 1.5 s (or straight away on `Enter`).

---

## 11. Messages, templates and script ✅

**The server sends nothing itself.** WhatsApp opens `wa.me` on the device; email opens `mailto:` from info@ on the device (Monday). A staff text (owner, 14 Nov ~10:05) is queued with §9.22 and **sent by Claude through Dentally**, 08:00–21:00 only, after a re-check at claim time (§12.2.7). Logging "Text sent (from another system)" is owner-only (`text.log_external`) and is not built.

| # | Method and path | Permission | Request | Response |
|---|---|---|---|---|
| 11.1 | `POST /api/leads/{id}/whatsapp` | `leads.write` | `{template_key:"W1".."W6"\|"W3B", number:"main"\|"alt", answer_key?:"Q_…" (W6)}` | `{message_id, text, wa_url:"https://wa.me/447700900123?text=…", warnings:[{code:"claude_email_soon", text:"Claude is emailing Morag at about 15:05. Still send WhatsApp?", options:["send_anyway","cancel_claude_email","dont_send"]} \| {code:"cooloff", text} \| {code:"not_clinic_device", text:"This isn't marked as a clinic device."}]}`. `422 stop_on \| outside_window \| landline \| not_allowed_now ("Not on WhatsApp")`. **Approved templates only**; the merge fields are filled by the server (§12.5) |
| 11.2 | `POST /api/leads/{id}/email` | `leads.write` | `{template_key:"E1"\|"E2"\|"E3"}` | `{message_id, to, subject, body, mailto_url}`. `422 stop_on`; `not_allowed_now` (no email, or bounced) |
| 11.3 | `POST /api/messages/{message_id}/confirm` | `leads.write` | `{result:"sent"\|"not_sent"\|"not_on_whatsapp", cancel_claude_email?: bool}` | `{lead: LeadRow, activity?: Activity}`. Effects (§5.11):<br>• `sent`: logs it with the template key, sets `last_contact_at`, and sets the next step (+1 working day `check_reply` unless one is set)<br>• `not_on_whatsapp`: sets `whatsapp_ok = 0`<br>• no answer at all: the item stays in "WhatsApps to confirm" (week 1) |
| 11.4 | `GET /api/templates?channel=&lead_id=` | `templates.read` | – | `{templates:[{key, channel, name, use, subject, body, rendered:{subject, body}\|null, status:"approved", approved_at, version}]}`. **Blocked terms are never sent to a browser.** `rendered` is filled when `lead_id` is given |
| 11.5 | `GET /api/script?lead_id=` | `templates.read` | – | `{sections:[{key:"S1", title:"Hello", text}], show_family: bool, voicemail:{key:"V1"\|"V2", text, allowed, left_at, struck_text?:"already left Sat"}, answers:[{key:"Q_NHS", chip:"Is it NHS?", text, also?}], never_say:"No opening date or month · No other practice or group · Private only if they ask · Never 'text us' · No prices · Never 'first come, first served', 'limited places', 'taking on / accepting / registering NHS patients'"}`. Merged with `{first}`, `{me}`, `{family_words}`, `{missing}` and `{signup_where}` |

Template texts are seeded word for word from §12 (`app/migrations/0002_seed.php`, approved; hard-coded until the week-2 editor ships). `tests/test_00_lint.php` fails the build if any seeded patient-facing text breaks the owner's 14 Nov wording rule.

---

## 12. Claude sync `/api/v1`

### 12.1 Auth, scopes, idempotency, limits
- `Authorization: Bearer kd_…` over **HTTPS only** (`403 https_required` on plain http in production). If the host strips `Authorization`, Claude may send the same value as `X-KD-Authorization`.
- **No cookies and no CSRF.** A staff session cannot call `/api/v1`.
- The token is stored hashed, and is rotated or revoked in Settings › Claude & API.
- Scopes are those of §8.2. The installer's Claude token has every scope except `intake:create`, and its `import:write` **expires at the setting `import_scope_expires_at`: by default Mon 23 Nov 12:00 UTC** (it covers the Thu 19 Nov switch and the Mon 23 Nov fallback). The owner moves it in Settings › Claude & API (§7.10, re-auth, at most 14 days ahead), and the live token follows. If the installer runs less than 48 h before that time (or after it), the import stays open until install time + 48 h, rounded up to the hour (M26).
- A missing or expired scope gives `403 scope_missing`.
- **Every `POST`/`PUT` carries `Idempotency-Key`** (8–128 chars of `[A-Za-z0-9._:-]`):
  - the same key and the same request (method, path and byte-identical body) replays the stored response, with `Idempotent-Replayed: true`, and runs nothing again
  - the same key with a different body gives `409 idempotency_conflict`
  - `5xx` answers are not stored, so a retry runs again
  - recommended key: `{run_id}:{step}:{item}`
- Rate limit: 600 requests per 10 minutes per token (`429` with `Retry-After`).
- Every call is logged (no bodies) and every write is audited as `actor_type = claude`.
- Errors are §3 problem+json.

### 12.2 Endpoints

| # | Method and path | Scope | Request | Response |
|---|---|---|---|---|
| 12.2.1 ✅ | `GET /api/v1/ping` | any | – | `{ok, token, scopes:[active scopes], server_time}` |
| 12.2.2 ✅ | `POST /api/v1/runs` (heartbeat start) | `runs:write` | `{started_at?}` | `{run_id, server_time, paused, calling_window:{start, end, open, timezone:"Europe/London"}, staffed_now, hold_text_minutes, templates:{C1,T1,E1,E2,E3,E4:{subject, body, version}}, feed_head, audit_head:{seq, hash}}`. It closes an open `claude_down` flag. **Claude appends `audit_head` to the sheet's log tab every run** (§10.4 anchor; the 6pm email later) |
| 12.2.3 ✅ | `POST /api/v1/runs/{run_id}/finish` | `runs:write` | `{counts:{name:int}, errors:[{lead_id?, person_id?, code, message}], next_expected_at}` | `{run: Run, audit_head:{seq, hash}}`. Errors name records by public id; **never patient values**. They are stored encrypted (`claude_run.errors_enc`) and shown only to the owner; reception sees how many (M31). Claude logs `audit_head` as for the start |
| 12.2.4 ✅ | `POST /api/v1/leads:upsert` (alias `/api/v1/leads/upsert`) | `leads:write` | `{leads:[UpsertLead ≤ 100]}` | `{results:[{ref, id, result:"created"\|"updated"\|"unchanged"\|"duplicate_suspected"\|"erased", flags:[kind], warnings?:["meta_lead_id_ignored"]}]}`. A `meta_lead_id` that is not a Meta lead id (15–17 digits, no leading 0: never a phone number, a DOB or a row number) is dropped and the row says `warnings:["meta_lead_id_ignored"]` (17 Nov, B7). Match order: `meta_lead_id` → `sheet_row` (each also against every key folded in on Sunday, `lead_key`) → phone (`phone_hmac` of E.164) → email (`email_hmac`). A create fires **R1** and **R18**. **"She already got the opener":** the sign-up form's script has already texted and emailed her, so R1 queues **no text, ever** and no C1 unless Claude says the form's email did not go (see UpsertLead). An update fills **blank fields only**; a changed non-blank value raises a `details_differ` flag (§8.5); ids (`meta_lead_id`, `sheet_row`) only fill blanks |
| 12.2.5 ✅ | `GET /api/v1/leads/{id}` | `leads:read` | – | The lead with decrypted contact details and persons (DOB, first line) for Dentally. Audited `view_sensitive` as Claude. The Practice Patient is `404`. **Only while a `push_dentally` or `dentally_note` job for that person is waiting** (queued or claimed; B8, V37), else `403 forbidden` "Claude may read a person's details only while a Dentally update or note for them is waiting."; at most `api.lead_reads_per_day` (300) a day per token, then `429 rate_limited` and a `bulk_access` flag |
| 12.2.6 ✅ | `GET /api/v1/changes?since={seq}&limit=500` | `leads:read` | – | `{changes:[{seq, at, entity:"lead"\|"person"\|"stop"\|"outbox"\|"erase", id, op, fields}], next, head}`. `fields` carries names and non-personal values only. The feed keeps 30 days; Claude stores `next`. The Practice Patient never appears |
| 12.2.7 ✅ | `POST /api/v1/outbox/claim` | `outbox:run` | `{limit:1-100, actions:["push_dentally","dentally_note"] \| ["send_email","send_text"] \| ["staff_text"] \| …}` | `{items:[OutboxItem (+ previously_claimed_at when handed out before)], cancelled:[{id, action, cancel_reason:"stop_on"\|"text_already_used"\|"landline"\|"text_skip"\|"not_needed"\|staff-text reasons incl. "over_cap"}], deferred:n}`. 15-minute lease. **Re-checks at claim time:** Stop, the window (texts, and emails other than C1), Pause (P1), the one-text rule, landline and `text_skip`, **per person**: another sign-up with the same mobile already texted → `text_already_used`; the same mobile/email stopped → `stop_on`; a C1 when she already had an opener on any sign-up → `not_needed`. Items blocked only by the window or Pause stay queued, with `not_before` moved on. **Staff texts (15 Nov)** are re-checked like §9.22 at claim time and cancelled with the same `reason` codes (`stop_on`, `wrong_number`, `landline`, `no_mobile`, `not_mobile`, `phone_not_working`, `not_going_ahead`, `not_in_dentally`, and `wording` if the words no longer pass), with a history line "Text not sent: …"; outside 08:00–21:00 or under Pause they wait, and a text is **never handed out in the last 15 minutes before 21:00** (the lease must end inside the window: it waits for the next morning). Two backstops per person whatever queued the text (staff, the import): a staff text past the cap without the owner's override is cancelled `over_cap`, and only one staff text per mobile is with Claude at a time (a second waits 15 minutes). **An item handed out before** (its lease ran out, or a claim run deferred it after that) comes back with `previously_claimed_at` (ISO): **for a `staff_text` with `previously_claimed_at`, Claude checks Dentally's SMS log for that patient since that time before sending; if the same words went, it completes the item with that SMS id and does not send again.** **Claude sends nothing that wasn't claimed** |
| 12.2.8 ✅ | `POST /api/v1/outbox/{id}/complete` | `outbox:run` | `{result:"sent"\|"done", sent_at, provider_ref?}` | `{id, status:"done"}`. Sets `text_sent_at` (write-once: `422 text_already_used`), `first_email_sent_at` and `last_contact_*` as appropriate, then fires **R4**. The cool-off runs from `sent_at`, with the D9 exemptions for C1 and T1. **A `staff_text` needs `result:"sent"` and `provider_ref` = Dentally's SMS id** (alias `dentally_sms_id`; `400` without it): it sets `last_contact_*` (channel `text`, credited to the staff member who wrote it), adds ◆ Claude "Text sent through Dentally", and never touches `text_sent_at` (the opener). Any item Claude was ever handed can be completed, even if it is back in the queue or was cancelled since (a late report after the lease ran out is accepted, so the text is not handed out again); an item never claimed answers `422 not_allowed_now` |
| 12.2.9 ✅ | `POST /api/v1/outbox/{id}/fail` | `outbox:run` | `{error, retryable:bool, reason?}` | `{id, status:"queued"\|"failed", attempts}`. The 3rd failure raises an `outbox_failed` flag. **For a `staff_text`, `reason`** is one of `dentally_refused`, `no_mobile_in_dentally`, `opted_out`, `stop_on`, `wrong_number`, `landline`, `wording`, `other` (default `other`; anything else `400`): staff see "Not sent" with that reason in plain English, never `error`. **Never put names or message words in `error`.** `error` is scrubbed, kept out of the hash-chained audit row (encrypted in `audit_value`, so erasure removes it), and for a `staff_text` not stored on the outbox row at all (only `reason`). A final failure adds "Text not sent: …" to the history and does not count toward the 3-text limit; `opted_out` turns the person's texts off for good, `no_mobile_in_dentally` until their Dentally record is next updated (§9.22) |
| 12.2.10 ✅ | `POST /api/v1/persons/{id}/dentally` | `dentally:write` | `{status:"in_dentally"\|"error", patient_id?, error?}` | `{person:{id, dentally_status, dentally_patient_id, dentally_error}}`. Only Claude sets these. `error` raises a `dentally_error` flag (R9). `error` is scrubbed, then stored **encrypted** (`person.dentally_error_enc`; it can name the patient), never in the plain column or the audit chain (M31) |
| 12.2.11 ✅ | `POST /api/v1/leads/{id}/contact-events` | `leads:write` | `{kind:"email_bounced"\|"text_failed", at, detail?}` | `{lead:{email_status, …}}`. A bounce sets `email_status = bounced` |
| 12.2.12 ✅ | `POST /api/v1/leads/{id}/replies` | `replies:write` | `{channel:"email"\|"sms", received_at, text, reading:"details"\|"stop"\|"callback"\|"question"\|"other", extracted?:{persons:[DetailsPerson], new_phone?}, suggested_action?:{kind:"callback", at}\|{kind:"answer", answer_key}\|{kind:"add_details"}\|{kind:"ask_hamza"}, external_ref}` | `{result:"handled"\|"flagged", activity_id, flag_id?}`. R12: complete details → pending (R8); `stop` → Stop; otherwise a `reply_to_check` flag. `external_ref` (the Gmail message id) de-duplicates |
| 12.2.13 ✅ | `POST /api/v1/leads/{id}/stop` | `stop:write` | `{channels:["all"]\|[…], how:"sms"\|"email", note?}` | `{lead:{stop…}}`. The same effect as a staff Stop |
| 12.2.14 ✅ | `POST /api/v1/ad-metrics` | `metrics:write` | `{metrics:[{date:"YYYY-MM-DD", ad_id, ad_name, spend_pence, impressions, clicks, meta_leads}]}` | `{upserted:n}`. Upsert on `date + ad_id` |
| 12.2.15 ✅ | `POST /api/v1/import` | `import:write` (by default until Mon 23 Nov 12:00 UTC; §12.1) | `{leads:[ImportLead ≤ 100], dry_run?:bool, refresh?:bool}` | `{results:[{ref, id, result:"created"\|"updated"\|"unchanged"\|"skipped", persons:[id], warnings:[…]}], dry_run, refresh}`. Sunday migration (§6.12). **`refresh: true` (6 Dec):** a ref already imported is brought up to date instead of skipped (`updated`, or `unchanged` when nothing differed), under the sign-up lock, one transaction per lead (`dry_run` rolls it back). It updates name, phone, email, postcode, source (not to `other`), ad, form fields, background, stage and next step (mapped as on create; a next step the Lead Desk set is kept unless a follow-up is given, the stage leaves the active ones or comes back into them), adds tags (never removes one), sets a full Stop through the same path as 12.2.13 from a stop-like tag or `stop:"sms"\|"email"\|true` (never lifts one), adds Facebook lead ids and sheet rows not held yet, matches persons by Dentally id, else name + DOB, else name (the main person last), updates DOB / first line / postcode when given and different (same encryption and blind index as create). **Work in the Lead Desk wins (6 Dec review):** once a lead or one of its people has been changed since its import by staff, by the patient's own form or by Claude from a reply (reads don't count), the refresh keeps its stage, next step, name, phone, email, postcode and person details, fills only empty ones and reports each difference as `crm_newer:<field>` (`crm_newer:persons.N`); a phone marked wrong stays wrong (`phone_still_marked_wrong`). Persons are matched by Dentally id, name + DOB, DOB alone in the same role (`person_name_differs:persons.N`, the Lead Desk's spelling kept), name (the same role first), then the main person; an unmatched one is not added while the household holds an erased person (`person_not_added_erased:persons.N`) or, on a worked lead, while someone there is left unmatched (`person_unmatched:persons.N`); no history is appended while the household holds an erased person (`history_not_added_erased`). Filling a Dentally id also cancels a `push_dentally` Claude has already claimed (`dentally_push_in_flight:persons.N`: check Dentally for a second patient). The history key is a keyed blind index. The sign-up lock is taken per lead, fills an empty Dentally id (→ `in_dentally`, cancelling a queued `push_dentally` for that person), adds new family members (`not_yet`, never `pending`), never deletes a person, and appends only history rows not already there (kind + time to the second + outcome + keyed text hash; new rows carry it as `external_ref`). **A refresh queues nothing** in the outbox: no text, email, `push_dentally` or Dentally note; `staff_texts` are ignored. Audited as Claude, reason `Claude (import)` (`import_update`, `import_person_update`, `import_person`, `tag_add`, `stop_set`, summary `import_refresh {ref, fields, count}`). `staff_texts`: sent ones first (they count toward the cap), then waiting ones, which are queued only while the person has none waiting and fewer than 3 sent or waiting; the rest are dropped with `staff_text_dropped:staff_texts.N` and a history note (as are waiting words that break the house rules) |
| 12.2.16 🔧 week 3 | `POST /api/v1/erasures/{outbox_id}/complete` | `erase:run` | `{sheet_removed:bool, dentally:"noted"\|"archived"\|"left (patient)"}` | `{ok:true}` |
| 12.2.17 ✅ (week 1 SHOULD, built early) | `POST /api/v1/intake` | `intake:create` | `{lead: UpsertLead}` | Create-only, from the website form's Apps Script |

**`UpsertLead`**: `{ref, meta_lead_id?, sheet_row?, signed_up_at, source, ad_id?, ad_name?, name, phone?, email?, postcode?, form_people?:1-4, form_who_for?:"adult"|"child"|"family", form_registered_elsewhere?:"yes"|"no"|"not_sure", consent:{source:"meta_form"|"website_form", at, text_version?}, marketing_opt_in?:bool, first_email_sent_at?:ISO|null, text_sent_at?:ISO|null}`. Claude never sets a stage (§8.5).
- **The opener (14 Nov, "she already got the opener").** The Facebook poller (`leads/meta-leads.gs`) and the website form (`leaflet/apps-script.gs`) text and email every sign-up the moment they sign up. So:
  - `first_email_sent_at` / `text_sent_at` **left out** = the form's script sent its opener at `signed_up_at` (the default). A time = it went then (from the sheet's SMS/Email status). `null` = it did not go.
  - R1 **never queues a `send_text`**. It takes the one-text slot at once: `done` (with `text_sent_at`) when a time is given, otherwise `cancelled` with `cancel_reason` `opener_sent_by_sheet` (form texted, time unknown), `no_texts` (it didn't) or `landline`. The meter reads "Text: sent by the sign-up form".
  - C1 is queued only when `first_email_sent_at` is `null`, she has an email, and **no other sign-up with the same mobile or email** (merged ones included) had a first email or a C1 queued/claimed/sent, nobody with that contact is stopped, and the sign-up is not a suspected duplicate.
  - A new sign-up with the same mobile or email as a stopped one **keeps that Stop** (L1).
- **The Meta link (15 Nov, §17).** Every sign-up, from Claude's upsert, intake, the Meta webhook or the 5-minute poll, goes through one door (`Domain/Signups`) under a server-wide lock. If the lock is held, upsert and intake answer **`503 busy`** with `Retry-After: 5` (retry the batch with the same `Idempotency-Key`: a 5xx is never stored). For Facebook/Instagram form sign-ups the webhook usually creates the person first, so Claude will mostly see **`updated`** or **`unchanged`** for its sheet rows: that is expected, not an error. A new result, **`erased`** (`id: null`), means this Meta lead id, or (17 Nov, B7) this sheet row with the same sign-up time, belongs to someone who was erased: don't recreate her, and **clear the row's cells (never delete the row**: the rows below would move up a number). A live person matching on her Meta lead id, phone or email always wins, and a different sign-up on an erased row's number is a new person (the erased record gives the number up). Claude must send `meta_lead_id` for every Facebook/Instagram row that has one (H3). The first time Claude's row matches a person the webhook created, the opener is reconciled (M28).

**`OutboxItem`**: `{id, action, lead_id, person_id, template_key, idempotency_key, lease_until, attempts, payload}`. The payload depends on `action`:

| `action` | `payload` |
|---|---|
| `send_email` | `{from:"info@kirkcaldydental.co.uk", to, subject, body, headers:{"X-KD-Outbox": idempotency_key}}`, fully rendered |
| `send_text` | `{to:"+447700900123", sender:"KirkDental", body, client_ref: idempotency_key}`. T1, rendered, ≤ 160 GSM-7 characters, **once per lead ever** (a unique key in the database). Nothing queues one any more ("she already got the opener") |
| `staff_text` (15 Nov) | `{to:"+447700900123", dentally_patient_id:"61020", sender:"KirkDental", body, chars, queued_by:"Amy", client_ref: idempotency_key, send_between:{start:"08:00", end:"21:00", timezone:"Europe/London"}}`. Exactly the words staff wrote (≤ 160 plain characters, already checked). Claude sends it with Dentally's SMS API to that patient, records it in Dentally and the sheet, then calls `complete` with Dentally's SMS id, or `fail` with a `reason`. Any number of these per lead (the generated one-text key covers `send_text` only), at most 3 sent or waiting per person unless the owner overrides |
| `push_dentally` | `{mode:"create"\|"update", person:{first_name, last_name, dob, address_line1, postcode, phone?, email?}, household:{lead_id, main_person_id, dentally_patient_ids:[…]}, note:"Details confirmed by phone, read back, 16 Nov 09:33 (Amy)"}`. Phone and email go with the main person only. **This site only** |
| `dentally_note` | `{patient_ids:[…], note:"Do not contact" \| "Not going ahead: {reason}"}` |
| `summary_email` | `{to, subject, body}` (week 1, R19) |

After a crash between sending and `complete`, Claude checks its own sent log for the `idempotency_key` (the `X-KD-Outbox` header, or the SMS client reference) before sending again (§8.4).

**`ImportLead`** (prototype → tool, mapping per §6.12): `{ref, name, phone?, email?, postcode?, source, ad_name?, signed_up_at, meta_lead_ids?:[string], sheet_rows?:[int], form_who_for?, form_people?, stage, follow_up?:{at, has_time}, owner_email?, attempts?:int, tags?:[…], background?, first_email_sent_at?, text_sent_at?, consent:{source:"import"|…, at}, persons:[{role, first_name, last_name, dob?, address_line1?, postcode?, dentally_patient_id?, pending?:bool}], activity:[{at, actor:"claude"|"user:<email>", kind, outcome?, text?}]}`.

**Import rules (important):**
- **R1 does not fire on import.** People in the prototype have already had their first contact: "she already got the opener".
- Claude MUST send `first_email_sent_at`, and `text_sent_at` for anyone already texted. The server sets them, so:
  - the one-text meter reads "used"
  - **no** new C1 or T1 is queued
  - the database's one-text key then refuses any later `send_text`
- If the prototype doesn't know the exact text time but the person was texted, Claude sends `signed_up_at` as `text_sent_at`. It must never leave it empty.
- Claude sends **every** Facebook lead id and sheet row it folded into the tracker person (`meta_lead_ids`, `sheet_rows`). They are kept (`lead_key`; the first of each also on the lead), so Monday's upsert of any of her rows matches on a stable key and fills blanks. A key another lead already has is dropped with the warning `key_in_use`; a Meta lead id that is not one (15–17 digits) with `meta_lead_id_invalid`.
- A `follow_up` with a time becomes a call-back for **anyone on shift** (`next_step_user_id` null): the rota isn't entered yet on Sunday.
- `stage` maps 1:1. `followUp` with a time becomes a `callback`.
- `needs[]` is recomputed.
- Every row is audited as "Claude (import)".
- **`staff_texts` (15 Nov, optional, up to 10):** `[{status:"sent"|"queued", body, sent_at?, queued_at?, by?:"user:<email>"}]`, the prototype's own Dentally outbox. Sent ones become `staff_text` rows marked done (they show as Sent and count toward the 3-per-person limit). Queued ones become waiting `staff_text` rows that Claude sends from the Lead Desk with every re-check (warning `staff_text_queued`). Queued words that break the house rules are not carried over: they stay in the history and the result warns `staff_text_dropped:staff_texts.N`.
- `crm/tools/import_from_prototype.py` builds these from the prototype's export and posts them (`--offline`, `--dry-run`, then the real run). Its mapping choices are I1–I10 in `crm/README.md`. **By default it refuses an export with texts still `queued`** (deliver or block them in the prototype first); `--queued-texts carry` sends them as above, `--queued-texts note` keeps them as history only. A Stop tag in the prototype becomes `POST /api/v1/leads/{id}/stop` after the import, because ImportLead has no Stop field.

---

## 13. Decisions where DESIGN.md is silent (simplest sound choice; change by agreement)

| # | Decision | Why |
|---|---|---|
| F1 | `user.role` is `VARCHAR` referencing a `role` table, not an ENUM | D28: a new role is data, not a migration |
| F2 | `phone_e164` is **not stored in plain**. `phone_enc` holds E.164; `phone_hmac` is its exact-match blind index (upsert match). (Superseded by M33: there is no `phone_gram` any more; a partial search decrypts and checks the stored numbers.) | Encrypting the phone is pointless if the plain number sits next to it |
| F3 | `person.dob_hmac` (exact DOB blind index, for the name+DOB duplicate check) and `person.proposed_enc` (new details that differ from Dentally, §5.3) added | §4.5 duplicate banner; §5.3 "does not overwrite" |
| F4 | `lead.next_step_source` (`staff` \| `rule` \| `import`) added | R4 must see "no staff-set next step" |
| F5 | Extra flag kinds `outbox_failed` and `audit_broken`; flags have `dedupe_key` plus a generated unique `open_key`, so the same open flag is never raised twice | §8.3 "after 3 failures: a flag"; §10.4 daily check |
| F6 | Session `state` (`mfa_pending` \| `totp_setup` \| `active`) plus `last_active_at` for the idle lock; `X-KD-Background: 1` polls don't count as activity | Otherwise a visible polling page never idle-locks |
| F7 | An owner without TOTP gets a `totp_setup` session that can only set 2FA up **while the switch "owner 2FA required" is on** (§2.1; off for now, owner 15 Nov). The 20-character passphrase fallback of §10.2 is not needed, because TOTP is built | "Owner TOTP 2FA is required", then "that can be done later" (15 Nov) |
| F8 | (Superseded by M24, then M31: `kd-audit-v3`.) Audit hash: SHA-256 over length-prefixed `kd-audit-v1, prev_hash, seq, at, actor_type:actor_id, session_id, ip, user_agent, action, entity, entity_id, canonical(before), canonical(after), reason`. Personal values are replaced in the JSON by `{"$v": value_hash}` (an HMAC), so the chain covers them and still verifies after erasure. `seq` is assigned under a row lock on `audit_head`, inside the caller's transaction | §10.4, plus ip/user agent so they can't be edited unseen |
| F9 | Triggers make `audit` refuse `UPDATE`/`DELETE` where the host allows triggers (migration 0003 is optional; if it is refused it's recorded as `skipped`) | Hostinger's hPanel can't grant per-table rights |
| F10 | Invite, reset and (16 Nov) device links live in `invite_link` (SHA-256 of a 256-bit token; purpose `invite`\|`reset`\|`device`). Accepting an invite or reset signs the person in (reception straight to `active`; an owner with TOTP to `mfa_pending`; an owner without TOTP to `totp_setup` while the switch is on, `active` while it is off). A device link (§2.2) signs that phone or laptop in for 90 days with no password, and is refused (`409`, not used up) on a browser where someone is signed in | D15; the link is the owner's proof |
| F11 | `template.channel` adds `answer` (the §12.4 approved answers); the script lines are `script`/`voicemail` templates | One store, one checker |
| F12 | Emulated PDO prepares (values always bound; a named parameter may repeat). Every table name `lead`/`user` is back-quoted (**LEAD is reserved in MySQL 8**). SQL never uses `NOW()`: time is bound from `Clock`. All three are enforced by `tests/test_00_lint.php` | Portability to MySQL 8 and testable time |
| F13 | `*_by` columns hold `Actor::tag()`: a user's numeric id as a string, or `claude` / `system` / `patient` / `installer` | §6 "user id, or claude" |
| F14 | Idempotency replies are stored encrypted for 7 days (`idempotency`); the API call log keeps 14 days, login attempts 90 days, expired sessions 30 days | Replies can hold rendered messages |
| F15 | The installer accepts only a local database host (`localhost`/`127.0.0.1`) unless `install_allow_remote_db` is set. Knowing this host's DB password is the proof of control before the owner exists | Nobody else can claim the installer first |
| F16 | Per-IP sign-in limit counts **failures** (20 in 15 min) | Two staff behind one clinic IP shouldn't block each other |
| F17 | The 20th failure from an IP, and the 5th for an account, already answer `429`/`account_locked` | The person sees it straight away |
| F18 | `GET /api/me` works in every state (also while idle) and reports `session.state`; the front end routes on it | One boot call |

---

## 14. Who builds what, and the house rules every endpoint must keep

**Foundation (done):** see `api/README.md` for the layout, local set-up and tests. The building blocks to reuse:

| Need | Use |
|---|---|
| Time | `Clock::now()`, `Clock::db()`, `Clock::iso()`, `Clock::london()` |
| SQL and transactions | `Db::one/all/val/exec/insert/update/tx` |
| Audit | `Audit::record($action, $entity, $publicId, $before, $after, ['lead_id'=>…, 'reason'=>…])` (pass plain values; personal fields are split out for you) |
| Change feed | `ChangeFeed::record('lead', $publicId, 'stage', [...])` |
| Flags | `Flags::raise($kind, [...dedupe_key])`; owner alerts `Flags::alert('security'\|'bulk_access', $dedupe, $text)` (M36, M38) |
| Erasure and export | `Erase::lead($lead, $why)`, `Erase::member($person, $why)`, `Erase::export($lead)`; `Erase::PLAN` lists every personal column (M37). A new table or `*_enc` column with someone's values goes into `PLAN` (the test fails otherwise) |
| Contact fields and search | `ContactIndex::phoneColumns/emailColumns/altPhoneColumns/searchDigits/searchEmail`; the staff notes through `FreeText::get/columns` (M32); `Phone::*`; `Text::nameNorm/postcode` |
| Encryption | `Crypto::encrypt/decrypt/blindIndex/emailIndex` |
| Rules and settings | `CallingWindow::isOpen/status`, `Shifts::onShiftAt/staffedAt`, `Settings::get/put` |
| Rate limits | `RateLimiter::hit($key, $limit, $window, $weight)`; the session read bucket: route option `reads` (`ReadGuard`, M38) |
| Sign-in | `RecoveryCodes::generate/consume/left/clear`, `AuthController::checkSecondStep` (code or recovery code), `UsersController::clear2fa` (M35) |
| Errors | throw `HttpError::rule('stop_on', 'Stop is on')`, `HttpError::conflict($current)`, `HttpError::validation([...])` |

**Domain engineer (done 14 Nov, see §15):**
- Every Monday route in §8–§12.
- The `TODO(domain)` markers in `app/src/Cron/Jobs.php` (R5, R11, lock expiry and Finish these, R15).
- `PracticePatient::reset()`.
- `d/index.php` (week 1).
- Unit tests for the queue, the ladder, the cool-off, the call-back windows, household completeness, the outbox re-checks and the one-text constraint (§13 Tests).

**Front-end engineer:**
- `crm/web/` (Preact + Vite + TypeScript), consuming this contract.
- Build to `crm/web/dist/`; deploy = `api/public_html/*` + `web/dist/*` into `public_html/` (keep `api/`, `d/`, `install/`, `.htaccess`, `.user.ini` and `robots.txt` from `api/public_html`).
- **CSP is `script-src 'self'; style-src 'self'`:**
  - no inline `<script>`, no inline `style="…"` attributes in the HTML, no `eval`
  - Preact's `el.style.x = …` is fine
  - self-host the Inter and Playfair woff2 files, with no Google Fonts
  - don't emit `.json` or source maps (`.map`) into `public_html` (both are denied); name the manifest `manifest.webmanifest`
- Local dev: `KD_CONFIG_DIR=… php -S 127.0.0.1:8080 api/dev/router.php`, which serves `web/dist` plus the API with the same headers.

**House rules every endpoint must keep (from DESIGN.md §1, §7.1 and the owner's 14 Nov wording rule):**
1. **The server never sends a text; Claude sends staff texts through Dentally (owner, 14 Nov).** No rule queues the opener (`Outbox::enqueue` refuses `send_text` and `staff_text`; R1 only takes the one-text slot, because the sign-up form's script sends the opener). The claim re-check cancels any `send_text` row per person (the same mobile already texted on another sign-up → `text_already_used`); the DB unique key and write-once `text_sent_at` remain. The only other texts are staff texts (§9.22): max 160 plain characters, the house wording rule, Stop / wrong number / landline / Phone not working / Not going ahead blocked, a Dentally id required, one waiting at a time, 3 per person unless the owner overrides with a re-auth, re-checked at claim, sent 08:00–21:00 only.
2. **Stop** removes the contact buttons (the API returns `allowed:false`, the UI doesn't draw them) and refuses every contact for that channel with `422 stop_on`, from anyone, Claude included.
3. **08:00–21:00 Europe/London on the server clock** for claim, dial, WhatsApp and texts (`422 outside_window`).
4. At most 2 tries a day, one voicemail, no follow-ups on Sundays; a 3-hour cool-off across channels.
5. **No bulk messaging endpoint exists**, and none may be added.
5a. **The server talks to Meta, and to nobody else (15 Nov, §17; META_INTEGRATION §1.3).** Only `KD\Meta\Graph` builds a Graph URL, and only `Meta/Transport/CurlTransport.php` opens a connection (Graph v27.0, `graph.facebook.com` only; `test_00_lint` enforces both). It reads Facebook form sign-ups, and, only if the owner switches "Share lead quality with Meta" on, tells Meta each sign-up's stage by Meta's own lead id (no personal data). **Nothing replies by itself**, including Meta's own automations; no chat or message send exists in this build, and the send guard refuses one. **Nothing leaves a server that isn't production** (`env = production` and `app_url` on team.kirkcaldydental.co.uk): dev and test reach only a fake Graph server on 127.0.0.1. One message per person per day (L8) is part of the chats spec and arrives with them.
6. **Patient-facing wording comes only from approved templates.** The practice is "a new NHS dental practice, opening soon". Never use or allow:
   - "NHS patients welcome"
   - "taking on / accepting / registering NHS patients"
   - "get you registered"
   - "limited places"
   - "first come, first served"
   - "find an NHS dentist"
   - "NHS waiting list"
   - prices
   - an opening date or month
   - any other practice or a group

   Mention private treatment only if the patient asks. No opening date is stored anywhere.
7. Logs carry ids, never patient values. API responses and problem bodies never echo blocked terms.
8. The Practice Patient never reaches the change feed, Claude or the numbers. Its buttons work at any hour (M16).

---

## 15. Domain notes: decisions, additions and changes (14 Nov)

### 15.1 Where the code is
- `api/app/src/Domain/`:
  - `Queue` (eligibility, tiers, why-now, claim), `Ladder` (§5.2), `Callbacks` (§5.5)
  - `Outcomes` (§5.1.4), `Details` (§4.5), `Household` (§6.11), `Stops` (§5.8), `Undo` (§5.13)
  - `Outbox` (claim re-checks, complete/fail, the one-text rule), `Rules` (R1–R7, R18, R20)
  - `Texts` (staff texts through the Dentally outbox, §9.22, M25)
  - `Templates` + `HouseRules` (§12.5, §12.6, plus `smsProblems` for texts), `Script`, `Lists` (§3.6), `Stats` (§9, Numbers v1), `Views` (§5 shapes), `Leads`, `Activity`, `Hours`
- `api/app/src/Controllers/`: `Home`, `People`, `Queue`, `Message`, `Sync`.
- Cron (`Cron/Jobs.php`):
  - every minute: R11 missed call-backs, Finish these and lock expiry, R5
  - daily: R15 retention review
- Migration `0004_domain.php` adds:
  - `lead.lock_since` and `lead.import_ref`
  - `activity.undo_enc` and `activity.external_ref`
  - the `staff_message` table
  - the setting `self_serve_live` (false)
- `0005_opener.php`: `lead.fresh_until` and `lead_key` (14 Nov). `0006_staff_texts.php` + `0007_staff_text_seed.php` (15 Nov): outbox action `staff_text`, `outbox.body_enc` / `override_by`, template channel `sms` with X1–X6, setting `staff_text_cap`, permissions `texts.send` / `texts.override`, the L3 wording, and the import permission default (Mon 23 Nov 12:00 UTC)

### 15.2 Shape changes the front end must follow (all additive except the first)

| Where | Change |
|---|---|
| 8.3 Overview | **Changed.** `needs_you` holds the **4 most urgent** flags, in this order: Claude down, missed call-back, Ask Hamza, reply, not reached, can't reach, Dentally error, and then the rest. Each is in compact form, with no `person_id`, `created_by` or `resolved_at`. New `needs_you_total` is the full count, so show that number, not `needs_you.length`. Reason: eight full flags alone were 3.8 KB, and Overview must stay under 4 KB |
| 8.2 Today | `ring_next.first_up.why` is the why-now **text** (a string) |
| 8.5 Team | `callbacks.missed[].at` is an ISO time |
| 5.9 / 8.8 Flag actions | See the table in §15.4. `open` and `compare` mean "go to the person": the front end does this itself and never POSTs them. Every other key is a valid `action` for `POST /api/flags/{id}/resolve` |
| 9.6 stage, 9.7 next-step, 9.10 details | Add `activity_id` and `undo_until`, for the 10-second Undo. `undo_until` is null when the change set a Stop |
| 9.8 callback-options | `check.message` is added, for example "17:30 is after your shift, so it goes to Hamza." |
| 9.17 `DELETE /api/leads/{id}/tags/{tag}` | Send `version` in a JSON body or as `?version=` |
| 10.7 dials | Adds `lock_token`: the same token, or a fresh one if the lock had lapsed and nobody else took it. Keep using the returned one. Practice Patient: `tel_url: null` plus `practice_text` |
| 10.9 OutcomeResult | Adds `details` (a DetailsResult) after `got_details`. A call outcome with no `dial_id` and no `dial_source: "other_phone"` answers `400 validation_failed` with detail "Rang from another phone?". `skip` and `ask_hamza` need no dial |
| 11.1 / 11.2 | Practice Patient: `wa_url: null` or `mailto_url: null`, plus `practice_text` |
| 11.1 W3 / W3B / W6 | W3 and W3B need a booked call-back (otherwise `422 not_allowed_now`, "Book the call-back first…"), so the server never invents `{callback_when}`. W6 needs an approved `answer_key` (`Q_…`), otherwise `400` |
| 12.2.7 `send_text` payload | Adds `wording`. While `self_serve_live` is false (until the `/d` link ships), `body` is `null` and `wording` is `"lead_text"`: Claude sends its own approved leadText() wording (§12.7). Once the link is live, `body` is the rendered T1 and `wording` is `"T1"` |
| 10.1 queue (integration, 14 Nov) | `rows` also holds people who are due but **on someone else's call**, at their place in tier order, with `lead.lock` set (`mine: false`), so the pane draws the charcoal "Amy is on this call" pill (DESIGN §4.4.1 "Locked rows show a charcoal pill … and are skipped"). They are never claimed, `total` counts only the people the viewer can claim, and they are still in Hidden right now with reason `locked` |
| 8.3 Overview tiles (integration, 14 Nov) | `compare.text` carries no ▲/▼ ("2 more than at 09:37 yesterday"). The front end draws the glyph from `better` (green ▲ good, burnt-orange ▼ worse), and none when `delta` is 0 |
| 12.2.15 import | Echoes `dry_run`. Warnings: `dob_invalid:persons.N`, `address_invalid:…`, `phone_invalid`, `email_invalid`, `owner_unknown`, `tag_unknown`, `bad_time:<field>`, `callback_without_time`, `possible_duplicate`. `skipped` comes with `already_imported` or `matches_existing_lead` (with `refresh`, `erased` or `merged`). Refresh only: `push_dentally_not_queued:persons.N` (a new pending member, left `not_yet`), `dentally_not_updated:persons.N` (details changed for someone in Dentally: Claude updates Dentally itself), `dentally_id_differs:persons.N`, `stop_dentally_note_not_queued` (a Stop on someone in Dentally: add the "Do not contact" note by hand), `person_without_name:persons.N`, `staff_texts_not_refreshed`, `stop_invalid`, `crm_newer:<field>` / `crm_newer:persons.N`, `phone_still_marked_wrong`, `person_name_differs:persons.N`, `person_unmatched:persons.N`, `person_not_added_erased:persons.N`, `history_not_added_erased`, `dentally_push_in_flight:persons.N` |

### 15.3 Decisions where DESIGN.md is silent (M-series)

| # | Decision |
|---|---|
| M1 | The queue is evaluated in PHP over the live leads in an active stage (hundreds, not millions). The claim itself is the conditional `UPDATE` of §5.1.1, and it bumps `version` as that SQL does. Renew, dial and release don't bump it. Claiming lets go of the caller's other locks that have no open dial |
| M2 | Lock renewals (every 30 s) are **not** audited. Claim, release, break, dial and abandon are |
| M3 | `attempts_today` counts unanswered tries only (No answer, Voicemail). The 2-a-day cap applies to the queue and to `POST /api/dials`; a call-back inside its window is exempt at dial |
| M4 | Ladder (§5.2): a try lands at the band's start or at now + cool-off, rounded up to 5 minutes. The best band is the best reach rate per band over 30 days (needs 10+ dials), otherwise afternoon, then morning, then evening |
| M5 | The cool-off clock (`last_contact_at`) is set by: every staff call outcome (No answer included), a WhatsApp or email confirmed "sent", and Claude's E1, E2 and E4. It is **not** set by C1, T1, replies or skips. Call-backs ignore the cool-off in the queue |
| M6 | One voicemail per person: a second answers `422 not_allowed_now` ("Don't leave another: log it as No answer") |
| M7 | Undo lasts 10 s, plus 2 s for the network. It reverses exactly what the action changed and returns the lock to her: lead columns, persons it added or changed, tags, outbox items it queued or cancelled, flags it raised, and the dial's status. **It refuses:** any Stop, including Not interested with "no more contact" (`422 not_allowed_now`, "Only Hamza can undo a Stop."), and anything Claude has already claimed (`undo_claude_acted`) |
| M8 | "Hidden right now" lists only people who are **due** but kept out by a rule: Stop, no usable number, a lock, tries, not reached, Skip, Ask Hamza or the cool-off. People who are simply not due yet are not listed |
| M9 | Call-back quick picks: Later today 17:30, This evening 18:00, {Tomorrow} 09:30, {Tomorrow} 17:15, where {Tomorrow} is the next working day. A rejected time answers `outside_window` (outside 08:00–20:45), `sunday`, or `not_allowed_now` (a time in the past) |
| M10 | R1, sign-up outside staffed hours: when C1 is queued (the form's email didn't go, or Add someone with an email), the next step is "ring" at +48 h and R4 re-dates it from the send time. When nothing is queued (the form's opener already went, which says "we'll call you"), the ring is due now. In staffed hours or within the hour before a shift (R2) the ring is due at once or at the shift start, and `fresh_until` = that + `hold_text_minutes` keeps her in T2; R4 does not push her out while it runs |
| M11 | R1 also runs for Add someone: C1 goes if there is an email (unless "Still add" was pressed over a possible duplicate, or the same mobile/email already had an opener). **Never a text**: the one-text slot is taken with `no_texts` |
| M12 | Upsert: a phone or email match whose `meta_lead_id`/`sheet_row` is different and non-null is a separate sign-up. It is created with a duplicate flag (`duplicate_suspected`); otherwise blank fields are filled. A changed non-blank value raises `details_differ`, and the tracker's value is kept |
| M13 | Import: `ref` is stored as `import_ref`, so re-runs skip. **Every imported person's one-text slot is taken**: `done` if `text_sent_at` was sent, otherwise `cancelled` with reason `imported`. The database's unique key then refuses any later text ("she already got the opener"). A person with `dentally_patient_id` is ✓ in Dentally. `pending` means pending plus a `push_dentally`. An impossible DOB or first line is dropped with a warning, never guessed |
| M14 | A text is silenced by a **full** Stop (there is no separate text channel to stop). At claim time it is also cancelled for: landline or wrong number, `text_skip`, a complete household (R3), or Not going ahead |
| M15 | Details that differ for someone already ✓ in Dentally are kept encrypted in `person.proposed_enc`, with a `details_differ` flag. "Use new" writes them, sets the person to pending and queues an update push. "Keep Dentally" discards them |
| M16 | Practice Patient: `claim {practice:true}` works outside calling hours, because it rings nobody, and (fixed 15 Nov) `LeadDetail.lead.allowed` never switches its Call, WhatsApp or email off for the window, so its page works out of hours too. Every write works, but the outbox refuses it (a staff text answers `practice_text`), the change feed skips it and the numbers exclude it. A reset deletes its timeline, dials, flags, messages, tags and added members, and resets the lead |
| M17 | Overview tile 2: `value` = all ad spend in pence ÷ Facebook/Instagram persons ✓ in Dentally; `sub` = "£x.xx/sign-up". Tile 4: the median contact-hour minutes from a reply arriving (Claude's `received_at`) to its flag being resolved, for replies handled today |
| M18 | `{family_words}` = "your family", or "the others" once a member is named. `{signup_where}`: on Facebook / on Instagram / on our website / from our leaflet / from our banner / over the phone / in person / (nothing) |
| M19 | S4 (read back) keeps `{dob_words}` and `{line1}` for the Got details sheet to fill from what is being typed, so the script endpoint never reveals a stored DOB or address |
| M20 | R5 (Waiting for reply → To call) runs on `GET /api/leads/{id}`, on claim and in the minute cron |
| M21 | Search is `digits` when the query has 4+ digits and no letters. Otherwise it matches: word starts of names (family members too), an exact email, a postcode prefix (with or without the space), or a Dentally id. Stopped people appear in search |
| M22 | People list: `who=me` matches the owner ("Looking after it") or the next-step assignee |
| M23 | Review fixes, 14 Nov. **Calls:** an outcome is refused with `stop_on` while Stop is on for calls (except stop, not interested, a question, skip, Ask Hamza, and details someone rings in with); `dial_source:"other_phone"` gets the same window (`outside_window`) and 2-a-day (`tries_exhausted`) checks as `POST /api/dials`; flag actions `ring_now`, `rebook`, `book_callback`, `try_again_7d` are refused on Stop. **Tries:** dials today with no outcome (open or no_outcome) count toward the 2-a-day cap, and a person with an unlogged dial is hidden from the shared queue (`finish_these`, "Rang at 09:31, outcome not logged") until it is logged or 3 h pass. The cool-off also follows the **mobile number** across sign-ups. **Email:** staff email compose is refused outside the window (`outside_window`), `allowed.email` is false then, and it returns the same `warnings` as WhatsApp. **Details:** any details save by the team (call, WhatsApp, email, staff form) skips the text; a new family member without a first name is `400` (`persons.N.first_name`). **Call-backs:** Today lists every call-back today with `assigned_to` (status `theirs` for someone else's); `PUT /api/leads/{id}/next-step` with the same time and `user_id` is a reassignment ("Take it": booked-by and what they said are kept); the badge `my_callbacks_today` keeps only the viewer's and anyone's |
| M24 | Security, 14 Nov. **Audit chain v2:** HMAC-SHA-256 keyed with a subkey of the hmac key (never in the database), prefix `kd-audit-v2`; the head is anchored outside the database through Claude's runs (`audit_head`) and the last anchor is kept (setting `audit_anchor`), so verify fails if the log is shorter than the anchor or the anchored row changed. **Roles:** promotion to owner needs the person's 2FA on (`422 not_allowed_now`, "Ask them to turn on 2FA first."); any role change signs them out everywhere; an active owner session without 2FA only reaches `totp_setup` routes (`403 totp_setup_required`). Since 15 Nov (M29) the first and the last apply only while **owner 2FA required** is on. **In-session tries:** unlock and re-auth check only the per-IP limit, never the sign-in page's account lock; wrong tries count on the session and the 5th signs that session out; they never feed the account lock |

| M25 | **Staff texts (15 Nov, owner 14 Nov ~10:05).** Outbox action `staff_text` (migration 0006): the words in `outbox.body_enc` (encrypted), `override_by` for the owner's 4th text; templates X1–X6 (migration 0007, the prototype's "Send a text" templates, checked by `test_00_lint`). A text counts toward the limit while waiting or once sent, per person (this sign-up and any other with the same `phone_hmac`); cancelled and failed ones don't. "Do not contact" is a full Stop (incl. Not going ahead with "no more contact"). A full Stop or Not going ahead cancels waiting staff texts at once (`stop_on` / `not_needed`); undoing Not interested restores them. A sent staff text sets the cool-off like a confirmed WhatsApp (M5). The prototype's `smsBlocked()` "already queued" rule is kept as one waiting text at a time, per person. Permissions `texts.send` (owner, reception) and `texts.override` (owner). **Review fixes (15 Nov):** per-person lock on queue; claim backstops (`over_cap`, one per mobile in flight); no hand-out in the last 15 minutes; `previously_claimed_at` and late completes accepted; the flattened wording check and the greeting-name exemption; accented letters made plain; "Write my own" untouched refused; `opted_out` / `no_mobile_in_dentally` block; `texts.per_hour`; the fail `error` kept out of the audit chain |
| M26 | **Import permission (15 Nov).** Setting `import_scope_expires_at`, default `2026-11-23T12:00:00Z` (migration 0007 moves the old Mon 16 Nov value). Owner-editable (§7.10, re-auth, future, ≤ 14 days ahead), and the live Claude token follows. The installer keeps it at least 48 h after install |
| M27 | **Numbers v1 (15 Nov).** `GET /api/numbers` for both roles, the prototype's Numbers tab (§9.24). Calls by person shows staff names to reception too, as the prototype did |
| M28 | **Opener reconciliation (15 Nov, META_INTEGRATION §1.7.5).** A person the Meta webhook or poll creates is given the sign-up sheet's opener on trust (R1 takes the text slot as `opener_sent_by_sheet`, `first_email_sent_at` = sign-up time, no C1), and her intake row is marked `opener_assumed`. The first time Claude's sheet row matches her (by `meta_lead_id`; or, until `meta-leads.gs` writes the Lead ID, by phone or email when Claude's row is a Facebook/Instagram sign-up within ±10 minutes of hers), `sheet_matched_at` is set and: Claude's `first_email_sent_at: null` clears the assumed time and runs the C1 decision once (an email, no opener for that contact, not stopped, not a suspected duplicate; `not_before` the next 08:00 London if she was contacted today), **never a text**; a time replaces the assumed one; left out changes nothing. This is the only case where an update touches opener fields. People the webhook created that no sheet row has matched 45 minutes on, with a Claude run since, raise one `meta_down` flag (`sheet_lag`) |
| M29 | **Owner 2FA switch (15 Nov, owner: "that can be done later. I just want it live for the caller").** Setting `owner_2fa_required` (§2.1): code default on, migration 0010 seeds on, the installer records it off (2-step page: **Skip for now** finishes the install normally, audited `totp_skip`; setting up still works as before). Off: an owner without TOTP signs in to `active` with a password, and promotion to owner needs no 2FA; anyone with TOTP on is still asked. On: exactly the earlier behaviour; an owner without a code is moved to `totp_setup` (next sign-in, or the session already open: `GET /api/me` says `totp_setup`, that session is never idle-locked, enabling upgrades it). Flipped in Settings › My account (`PATCH /api/settings`, re-auth, audited) |
| M30 | **No-password device links (16 Nov, owner: "I don't even want there to be a password… Just make the data secure, make it encrypted"; he chose one-tap links, §2.2).** Migration `0011_device_links` (each step checks information_schema, so it is idempotent; built in a closure because `require` runs in `Migrator::run()`'s scope): `user.sign_in_method` (`password`\|`link`, default `password`), `session.kind` (`password`\|`device`, default `password`), `invite_link.purpose` + `device`, `invite_link.used_session_id` (**no foreign key**: the cron deletes old sessions), `login_attempt.kind` + `link`, `flag.kind` + `new_device` (appended to the column's current type, so `meta_down` and later values are kept), settings `device_session_days` 90 and `device_idle_days` 30 (a changed value survives a re-run). **Decisions:** **D-A** owners keep a password: link sign-in only for a role holding none of `Permissions::NEVER_ON_LINK` (the 0002 owner-only set + `texts.override` + `meta.manage`), checked by permission because roles are data (D28), at create, update, link and accept; `Ctx::can()` also drops those permissions on a device session (`Ctx::require` → `403 ask_owner`), and `/api/me` leaves them out; `SessionManager::requireReauth()` (the Kernel's re-auth step and the three in-handler sites: settings, the TOTP set-up, the text override) answers `ask_owner` for a device session as a second backstop. **D-B** `POST /api/users` without `sign_in_method` means `password` (backward compatible); the web form sends it and defaults Reception to a link. **D-C (please confirm)** signing one device or all devices out needs **no re-auth**: it only removes access, it is the stolen-phone action, and 7.5 already worked this way; this departs from the target text ("all of these need the owner's re-auth"); the literal alternative is `'reauth' => true` on 7.22 and 7.5. **D-D** the web budget is raised from 80 to 82 KB gzipped (owner-requested sign-in change); **Give {name} a password instead** (P2) is not built (the API's `PATCH /api/users/{id} {sign_in_method:"password"}` then a set-password link does it: DEPLOY tells Hamza to ask Claude); **Switch to one-tap link** is. On a link device My account lists the devices but has no **Sign out other devices** (a sign-out there lasts until Hamza makes a new link; he signs devices out from Team). **D-E** no idle lock for device sessions (nothing to unlock with): instead 30 days without use signs the device out (`device_idle_days`, counted on non-background activity, also revoked by the daily cron as `device_unused`), plus the phone's own lock, which the person confirms at sign-in (audited `device_link_used {lock_ack:true}`). **D-F** no periodic rotation of the 90-day cookie; a fresh 256-bit id and CSRF token at acceptance. The cookie's `Max-Age` is the lifetime + 14 days (§2.2), so a device whose time has run out says so instead of showing a password form. **D-G** the link reuses `/invite/{token}` (no `.htaccess` change). **D-H** a browser holding a live session (any state) never uses a link up (`409 signed_in_here`; GET says `here`), so Hamza tapping Amy's link "to check it" changes nothing; a dead cookie is replaced. **D-I** link users still have an email (identity, audit, a later switch to password); they never type it. **Route option `password_session`** (unlock, re-auth, me/password, TOTP set-up/enable/disable): a device session gets `403 ask_owner`, not counted, never signed out. **Counting:** only unknown tokens count toward the per-IP limit (a known dead link records nothing on GET, and `device_link_refused` is audited on POST only); link rows in `login_attempt` always have `email_hmac` NULL and the password window restarts only after a password or code success, so a device sign-in never resets the 5-tries count; the account lock never blocks a link. **Expiry:** effective expiry `min(expires_at, created_at + current device_session_days)`, so lowering the setting shortens every device at once. **Limit:** 5 live devices per person, the least recently used is signed out. **Owner told:** a `new_device` flag per acceptance ("{name} signed in on a new device: {device}, {time}. Not expected? Team & logins › Devices › Sign out."), resolved when he opens that person's Devices, or after 7 days. **Credentials never in the audit:** a switch to link clears the password hash and TOTP secret through a separate UPDATE; the audit records only "(removed)". **Old schema + new code** (the zip is unpacked before `migrate.php`): password paths never write the new columns and read them with a `password` default; device paths answer `503 updating`. **Residual risks (not changed in v1):** the token is in the URL path, so the hosting access logs hold live tokens for up to 24 h (only people with full hosting access can read them; upgrade path: a `#fragment` plus a POST body); a JavaScript-running mail scanner could press the button (send by WhatsApp, single use, the `new_device` flag); Safari Private Browsing or "Clear history" signs the person out; on some iPhones the home-screen icon needs its own sign-in; no cookie rotation (D-F); passkeys (Face ID, still no password) are the future upgrade. **People (Art. 5(1)(c), DEPLOY):** a login only for people who need patient details for their job (someone who only looks after the hosting needs none); anyone who needs owner settings is an Owner with a password; one link per person, never shared; Hamza looks at Team & logins › Devices once a month |
| M31 | **Security hardening, stage 1 (17 Nov; plan Step 0, B1, B9; findings V11, V14, V17–V20, V24–V27, V43, V46; owner approved).** **Audit allow-list (B1, V11):** `Audit::SAFE_FIELDS` lists the keys whose values stay readable in `before_json`/`after_json` (ids, codes, counts, times, switches, setting values), checked at every depth (a list item's keys, a nested object's keys). Every other key, whether listed personal (`PERSONAL_FIELDS`, now with `postcode_key`, `error`, `dentally_error`, `birth_year`) or unknown, is replaced by `{"$v": hash}` and encrypted in `audit_value` under its path (`patterns.0.start`); an unknown key also logs `audit_unclassified` (the path only) and the suite fails on any. `CODE_FIELDS` (`reason`, `cancel_reason`, `lost_reason`, `outcome`, `result`) stay readable only while the value is a code (`[A-Za-z0-9_.:-]{1,64}`); `MAP_FIELDS` (`counts`, `forms`) only while every key is a code and every value a scalar code; a key that is not an identifier (it could itself be data) is renamed `$k1`, `$k2`… and stored with its value. **Decision (UNCERTAIN in the plan, "move or chain over HMAC"):** both: `reason`, `ip` and `user_agent` are encrypted in `audit_value` as `@reason`, `@ip`, `@user_agent` and the new `audit.ctx_json` holds only their value hashes, so they are inside the chain; the plain columns are left `NULL`. The hash is `kd-audit-v3` (v2's parts without ip, user agent and reason, plus `canonical(ctx_json)`); rows with `ctx_json NULL` keep the v2 hash, so an older chain still verifies, and in the minute between unpacking and `migrate.php` new rows use v2. `@reason` carries the lead and person (erased with them); `@ip`/`@user_agent` don't (they are the staff member's). **Decision:** other systems' ids (`dentally_patient_id`, `ref`, `sheet_row`, `ad_id`) are allow-listed, like our own public ids in `entity_id`. Reveal's once-per-page-view check now reads `view_id` from `after_json` (it used the reason). No backfill: go-live is a fresh install after 0012. **Error text (V14), decision "encrypt, not a fixed code list"** (Claude's `error` contract stays free text): `person.dentally_error_enc`, `claude_run.errors_enc` + `error_count` (migration `0012_audit_allow_list`), `outbox.result_json` no longer keeps `error` at all (nothing read it; it is in the audit, encrypted); `/api/claude/status` gives only the owner the errors. **V17:** `Views` decrypts field by field: a value that won't decrypt shows `(unreadable)` (a phone or email is left out) and raises one `unreadable` owner flag per lead and field (dedupe), instead of a 500. **V18:** the daily cron deletes `storage/logs/*.log` older than 60 days (by the date in `app-YYYY-MM-DD.log`, else by modification time; real time, not test time). **V20:** `.user.ini` `error_log` = the absolute `storage/logs/php-error.log` and `zend.exception_ignore_args = On`; `bootstrap.php` sets the same file under the web server; `.htaccess` denies a file named `error_log`. **V24:** no `X-Forwarded-Proto` exception to the HTTPS redirect. **V25:** password sessions get a browser-session cookie (device sessions keep their persistent one). **V26:** while the idle curtain is up the app renders only the curtain (every screen unmounted, the GET cache and the Add-someone prefill cleared); after Unlock the screens load fresh. **V27:** `autocomplete="off"` on the names, the other contact and the note fields (and the reason/note sheets). **V19:** a production install refuses to run without Argon2id (dev/test only warn). **V43:** the installer writes `config/installed.lock` when it finishes (then locked without the database) and, with `secret.php` present, a database error counts as installed (fails closed). **V46, decision:** `KD_CONFIG_DIR`/`KD_STORAGE_DIR` are honoured only from the CLI or `php -S`, and never when a real `config/secret.php` next to `app/` says (or defaults to) `production`; `KD_APP_DIR` and `KD_INSTALL_ENV` only under `php -S` (and the CLI for the latter). **Step 0** (owner and deploy, no code): DEPLOY C0, C1, C3, C4, A8, D4; `PROMPT-for-computer-Claude.txt` steps 1.3, 2, 2.6 and 4 |

| M32 | **Security hardening, stage 2: the staff notes encrypted (17 Nov; plan B2, finding V10).** `lead.alt_contact_name`, `next_step_note`, `callback_said`, `stop_reason`, `lost_note` and `flag.resolution_note` are stored only in `<name>_enc` (BLOB, `Crypto::encrypt`). Migration `0013_free_text_enc` adds the columns. `KD\Domain\FreeText` is the one place that knows: `Leads::update`/`create` and `Flags::resolve` take the plain names and write `*_enc` (and `NULL` in the old column while it exists); readers call `FreeText::get` (decrypts, falls back to the old column, `(unreadable)` + one flag like V17). Callers, the audit (personal, so encrypted in `audit_value`), the change feed (names only) and undo (the encrypted value is restored as stored) are unchanged. **The backfill** is a PHP job, `php app/cron.php backfill` (`KD\Cron\Backfill`): rows `WHERE plain IS NOT NULL AND enc IS NULL`, 500 a batch, one transaction a batch, encrypt, write enc, plain `NULL`; no version bump, audit or feed row; it prints how many remain and is safe to re-run (`--print` gives JSON). **Dropping the plain columns:** `0014_drop_plain_text` checks first and drops them only when not one row holds a plain value; otherwise it **waits**: migrate.php stops there without recording it, says how many are left and to run the backfill, and exits 3 (`KD\Core\MigrationWaiting`; nothing else changes in the Migrator). **Decision (UNCERTAIN: Stop's note):** the plan says drop the plain copy because the Stop activity already holds the note encrypted; the person page's Stop detail still shows the latest note, so it is kept, encrypted, as `stop_reason_enc` (a Stop without a note keeps the earlier one, as before). **Decision:** the Practice Patient reset clears the four notes it cleared before, in every schema state. A schema test lists every text column of the database: each is encrypted or on an explicit allow-list with its reason (names and postcodes until S2, staff details until S4, codes, JSON written by code, the legacy columns written `NULL` since 0012) |
| M33 | **Security hardening, stage 2: no phone-fragment index (17 Nov; plan B3, finding V13).** `phone_gram` (8-byte hashes of every 4-digit window, only 10,000 possible values, so a database reader could turn them back into numbers) is dropped by 0013, with `Crypto::digitGrams` and `ContactIndex::writeGrams`. `ContactIndex::searchDigits` reads `phone_enc` and `alt_contact_phone_enc` of leads that are not erased, newest first, in batches of 1,000, decrypts and checks "the national number contains the digits": the same hits as before. Caps: 20,000 rows per search and the caller's limit (People 1,000, search 40, then the live filter). A number that won't decrypt is skipped. `phone_hmac` stays for exact matches and duplicates. **Deferred:** the per-session read bucket of B8 (built in stage 3, M38) |
| M34 | **Security hardening, stage 2: search text out of addresses (17 Nov; plan B4, finding V22).** `POST /api/search {q}` and `POST /api/people {q, …filters}` (§9.1–§9.2). `GET /api/search` answers `405`; `GET /api/people` keeps the filters but answers `400` if it carries `q`. Both POST routes are `leads.read` session routes, so CSRF and Origin are checked. **Decision (UNCERTAIN in the plan, "does idempotency apply only when the header is present?"):** checked: `Idempotency` runs only for API-token writes, so a session search was never stored; to be sure the routes are marked `'idem' => false` and the Kernel's error paths also skip storing for such a route, even with a token and an `Idempotency-Key`. The web app keeps the People search text in memory only (`peopleQ`), never in the hash or history; the top-bar Enter opens People with it; an old link with `?q=` is moved into memory and removed from the address; the idle curtain clears it. The client sends these POSTs as reads (`read: true`: no write retries or "Not saved"). After deploy, the old access logs age out (Hostinger keeps them for a limited time) or Hamza asks Hostinger to clear them |
| M35 | **Security hardening, stage 3: sign-in and 2FA (17 Nov; plan B5, findings V35, V36, V40, V41; owner approved).** **V36:** with the 6-digit code on, `POST /api/auth/reauth` takes only a code: the authenticator's (replay-protected) or a recovery code; `{password}` alone answers `400 validation_failed` and is not counted (nothing was checked). The app's one "Password or 6-digit code" box sends 12 digits as `password`, so the server takes a password shaped like a recovery code as the code. **V35:** `POST /api/me/totp/setup` and `/enable` always need a re-auth. **Decision (the plan is silent on the forced set-up):** a `totp_setup` sign-in gets `reauth_at` = now (the password was just typed), because the set-up screen has no re-auth box; after 5 minutes it is told "For safety, sign out and sign in again, then set up your code.", and `/api/auth/reauth` also accepts a `totp_setup` session. **Recovery codes:** table `recovery_code` (migration `0015_access_erasure`): ten 12-digit codes, only `Crypto::blindIndex('recovery', code)` stored (a database reader can't try the 10^12 codes offline), made by every enable (so "Move to a new phone" gives new ones; the old ones stop working) and by the installer when the owner sets his code up there (shown once on its done page), used up atomically at the sign-in step or a re-auth (audited `recovery_code_used {count: left}`, a `security` flag), deleted when the code is turned off or reset. `POST /api/me/recovery-codes` (re-auth) makes new ones. **Reset:** `POST /api/users/{id}/reset-2fa` (owner, re-auth, never yourself) and `php app/reset-2fa.php <email> --yes` (CLI, the locked-out owner's last resort) remove the secret, a pending set-up and the codes in a separate statement and sign every session out (`totp_reset {reason}`). **V40:** a wrong current password on `POST /api/me/password` goes through `LoginGuard::sessionFail` (the per-IP limit, the 5th signs the session out; never the account lock). **V41** was already met by the device-link work (`Passwords::verify` always runs, a fixed dummy hash for an unknown email or a link user); now tested by timing. **Device sessions** answer `ask_owner` from every new step (`password_session` on the recovery-codes route; `erase`/`export` are `NEVER_ON_LINK`). **Web, decision (the 82 KB budget had 18 bytes left):** the app shows the recovery codes in a box to close after the code is turned on and accepts them in the sign-in code box and the re-auth box; the owner's **Reset 2FA** and **New recovery codes** buttons are not in the app yet (API, CLI and "Move to a new phone" cover them). To make room, stale "week 2 / later this week" lines, the unused "Not built yet" panel and two duplicated sentences were trimmed |
| M36 | **Security hardening, stage 3: token ends and owner alerts (17 Nov; plan B6, findings V34, V37).** **Every scope ends:** a new or rotated token's scopes end `api.token_days` (default 90, 7–365) later, `import:write` at its own setting; **decision (migration "none, or a backfill"):** no backfill: a scope stored with no end (a token from before) is read as ending 90 days after the token was made (`ApiTokens::scopeExpiry`); the daily cron raises a `security` flag 14 days before a live token's first scope ends. **`erase:run`** is in no token and refused at creation (`ApiTokens::NOT_YET`) until Claude's half of an erasure exists. **Password change, decision:** a change (or a reset link) by someone holding `api_tokens.manage` turns off every live **Claude** token, not the create-only **intake** token (it can only add sign-ups, and turning it off would stop the website form); the reply says `api_tokens_revoked` and the owner gets a `security` flag to make a new one, because Claude stops syncing until then. **Owner alerts** (flag kind `security`, added by 0015, owner only): a new token, a new login, a promotion to owner, a token used from a new connection (`api_token_ip` keeps `blindIndex('token_ip', ip)`, never the IP; the first connection is just recorded; one open flag per token until he looks), a token about to end, tokens turned off; and a password sign-in from a device label or IP not seen in that person's kept sessions (about 30 days) raises the existing `new_device` flag, one open per person until he looks (a phone on mobile data changes address often; the first sign-in ever says nothing; one-tap links already flag every use). In the minute between unpacking and `migrate.php` the new kinds don't exist yet: `Flags::alert` logs instead |
| M37 | **Security hardening, stage 3: erasure and the single-person export (17 Nov; plan B7, findings V21, V32; high compliance priority).** §9.30–9.32. `KD\Domain\Erase::PLAN` is the table-and-column list as data and `test_98` checks every `*_enc` and `*_hmac` column in the schema is in it or in `Erase::NOT_ABOUT_A_SIGN_UP` (staff 2FA, Meta keys, and the tables handled their own way). **Decisions:** (1) erase works on the **sign-up** (main person, family, merged records), with `POST /api/persons/{id}/erase` for one family member; (2) **kept**: row ids, codes, times, counts, `meta_lead_id`, `sheet_row`, Dentally ids (so nothing recreates her: Claude's upsert by sheet row now answers `erased` too, `Signups::erasedSheetRow`, but only for the same sign-up time and when no live person matches, because a deleted sheet row renumbers the rows below; a non-Meta value in `meta_lead_id` or `lead_key` is removed, not kept), and the audit rows (only hashes of values; `Audit::eraseValues` deletes the encrypted values; the chain verifies); (3) `why` is a code and the typed name is never stored, so the `erase` audit row has no lead id and stays whole; (4) Claude's half (`POST /api/v1/erasures/{id}/complete`) stays 🔧: no outbox `erase` item is made, the change feed has `erase/erase`, and the reply's `still_to_do` lists the owner's own steps (DEPLOY "Erasing someone"); (5) the export is JSON (the browser saves it), never cached, its free-text reason encrypted with her; (6) the app has one owner button, **Export or erase**: type EXPORT (then the reason) for the file, their name to erase the sign-up, or one family member's first name to erase only them (the server sets `why`: `retention` while the review flag is open, else `asked`); (7) the export covers the merged older sign-ups, flags and their notes, undone history, proposed details, Dentally's error and the audit's earlier values, and reads `(unreadable)` for a damaged value; (8) flag audit values carry the flag's lead and person (`Flags::raise`, `Flags::resolve`), and `test_99` checks the whole suite's. Not erased: the hosting's logs (60 days, no personal values by design) and backups (DEPLOY) |
| M38 | **Security hardening, stage 3: bulk-read limits and the lead-read gate (17 Nov; plan B8, findings V37, V38).** Route option `reads` (Router) puts People, search, a person's page, Show, the board and Hidden right now under the staff member's limits (`KD\Auth\ReadGuard`; keyed on the user, not the session, after review: signing in again started a fresh bucket): 1 per request plus 1 per 100 rows a list sends back, `read_limit` (a setting, default 600, minimum 50) per 10 minutes; and different people in list replies, each counted once an hour (`rate_limit` rows `seen:h:u<id>:<lead>`), `read_people_limit` (default 600, minimum 20) an hour, with an alert-only `read_people_day_alert` (default 1,000) a day. Over a limit: `429 rate_limited` with `Retry-After`, one `bulk_access` flag (kind added by 0015) and one `bulk_access` audit row per person and window. **Sizing, decision (review):** the old per-request weight let a 10-minute window copy about 30,000 rows; a working day (the board shows at most 350, People 100 a page, Ring next 30) stays under 600 different people an hour, while paging through a 1,200-person list trips it. **Tuning, decision:** background re-reads count too (a script would just leave the header off): a person's page re-reads itself twice a minute, People with 1,500 people costs 16, so a busy shift stays well under 600; tests use a limit of 50. A person's page with earlier notes writes `view_lead {field:"background_notes"}` once an hour per session and person (the page re-reads every 30 s). **Claude:** `GET /api/v1/leads/{id}` only while a `push_dentally` or `dentally_note` job for that lead is queued or claimed, else `403`; `api.lead_reads_per_day` (300) per token, then `429` and a `bulk_access` flag. The other plan items (splitting Claude's token into a sync and a reader token) are not built: the gate makes the reader scope useless outside a Dentally job |
| M39 | **Red-team fixes (6 Dec, R1–R13).** **R1:** `GET /api/v1/leads/{id}` opens only for a waiting `push_dentally`/`dentally_note` job queued by staff or the system (`outbox.created_by` ≠ `claude`); one Claude queued itself (a Stop, a STOP reply, an import) never opens it (its claim payload carries what the job needs). **R2:** `GET /api/leads/{id}` and `POST /api/persons/{id}/reveal` count the person they show toward the different-people limits (`'reads' => 'lead'|'person'`). **R3:** the personal `*_enc` columns in `Crypto::BOUND` (lead phone, email, other contact's number and name, the five notes, earlier notes; person DOB and first line) are sealed as `0x03` (XChaCha20-Poly1305, associated data = table, column, row public id); migration `0016_bind_field_encryption` re-seals older values and writes a marker in the storage folder; after it, `0x01` in those columns is refused. **R4/R5:** the blind-index residual risk is documented (DESIGN §6). **R6:** `POST /api/v1/leads/{id}/replies` with `reading:"stop"` sets a Stop only for a token that also holds `stop:write`; otherwise `flagged` with `suggested.check:"stop"`. A `new_phone` different from a number on file is never applied (`flagged`, `check:"new_phone"`); it still fills a blank phone. **R7:** a per-token daily sign-up budget: `api.creates_per_day` (1,500; upsert, import unless `dry_run`) and `api.intake_creates_per_day` (150; intake); over it `429 rate_limited` and one `bulk_access` owner flag a day. **R8:** `POST /api/v1/ad-metrics` refuses a date outside the last 730 days to tomorrow, an ad id that isn't letters/digits/`_.:-` (1–64), spend over 2,000,000 pence, impressions over 50M, clicks over 10M or over the impressions, Meta leads over 100,000 (`400`); a day over £200 and 5× that ad's highest day in the 4 weeks before is saved and raises one `security` flag. **R9/R10:** `audit_anchor` is signed with the chain key; a second anchor is kept outside the database (`storage/audit-anchor-*.json`, signed, only moves forward, written by `anchorHead()` and every good `verify()`); `GET /api/audit/verify` adds `anchor:"created"|"checked"` and `guard:"ok"|"missing"|"not_installed"`; it fails on a forged anchor; `cron.php daily` raises `audit_broken` (`audit_guard`) while the triggers are missing. **R11:** row-lock waits are `db.lock_wait_seconds` (8); still locked after the retry, any write answers `503 busy` (`Retry-After: 5`), never `500`. **R12:** the Apache configs load `mod_reqtimeout` (DEPLOY, "Slow clients"). **R13:** 5 sign-in failures lock the account **from that connection** for 15 minutes (and flag the owner); `login.account_max` (30) failures from all connections lock the whole account (`locked_until`) |
| M40 | **Patient names encrypted at rest (6 Dec; plan S2, names only; finding V12; design `docs/NAME_ENCRYPTION.md`).** **Stored:** `lead.name_enc`, `lead.first_name_enc`, `person.first_name_enc`, `person.last_name_enc` as **bound values** (red-team R3's scheme, M39: they are in `Crypto::BOUND` and `Crypto::NAMES`): format `0x03`, XChaCha20-Poly1305-IETF with the `enc:field-v3` subkey and associated data `kd-field-v3\0{table}\0{column}\0{row public_id}`, over `sodium_pad(name, 64)` (only the name columns are padded), so a value copied to another row or column does not open (it reads `(unreadable)` with the one owner flag of V17); a `0x01` value is never accepted in a name column, not even before `0016_bind_field_encryption` has run, and `Crypto::decrypt()` refuses `0x03`. (The names branch's own `0x03`/`0x04` format with the `enc:name` subkey was never deployed and is gone.) **One index:** `name_hmac` = `blindIndex('name', Text::nameKey(full name))` (a fixed fold table, never intl, so the cron CLI and the web agree; ß/ss, curly/straight apostrophes, O'Neil/ONeil and Smith-Jones/Smith Jones count as the same name) on lead and person (`ix_*_name_hmac`), used only for exact equality: R18 "same name and postcode" and the name + DOB `409 duplicate` (§9.6). **Search, decision:** no partial-name index (whole-word HMACs would show which rows share a first name or surname and how often; prefix HMACs repeat the phone-fragment weakness of M33). `KD\Domain\Names::search` decrypts the names of live sign-ups and their people that are not erased (cap 20,000 rows a table) on `Text::nameKey`: the name starts with the query or has it at the start of a later word ("Sarah Mur", "Mur", accents, apostrophes and hyphens aside, 2+ letters), or does so with the query's spaces ignored ("Mc Donald"), or after a word's Mc/Mac ("Donald"), or each query word starts a later word in order ("Mary Grey" finds Mary Anne Grey). **What the database alone shows:** `name_hmac` equality; not the length of a name under 64 bytes; postcode and `birth_year` are still plain (rest of S2). Trade-off: a search costs a scan of about 1,000 small blobs today (a few ms) and grows with the list; past about 20,000 rows, whole-word HMACs as a prefilter are the documented next step. **Sort:** A-Z stays in PHP on the `name_norm` worked out after decryption (never stored). **Code:** callers keep the plain keys `name`, `first_name`, `last_name`, `name_norm` on rows; every loader hydrates through `Names::lead(s)` / `Names::person(s)` (`Leads::find/byId`, `Household::hydrate`) and every writer goes through `Names::leadColumns/personColumns/leadRow` (`Leads::create/update`, Details, the import and refresh, Practice Patient); a static test fails on a raw lead/person read that skips it. **Update path:** 0016 adds the columns and makes the plain ones NULL-able; from then on writes are encrypted with the plain copy set to NULL in the same statement, reads fall back to the plain column and exact matches use `(name_hmac = :h OR (name_hmac IS NULL AND name_norm = :n))`; `php app/cron.php backfill` (step "names": 500 rows a transaction, decrypts each new value and compares it before the plain copy goes, the batch rolls back on any difference, erased rows cleared and never encrypted and counted as cleared, counts only in the log; a plain name next to a different encrypted one is a **conflict**: kept, shown (the plain one is the newer edit by old code), one `details_differ` owner flag per row with ids only, exit 1, and settled by `backfill --adopt-plain-names` or an edit; then every 0x03 blob or stale `name_hmac` is rewritten, also after 0017: `--print` names gain `conflicts`, `adopted`, `upgraded`) then 0017, which waits (exit 3) while any plain name is left **or** a live sign-up has no encrypted name, and drops the plain columns and `ix_lead_name`/`ix_person_name`. Backfill `--print` gains a `names` object; its top-level `remaining` counts the steps that could run. **Erasure:** `Erase::PLAN` clears the blobs and `name_hmac` of the lead and everyone on it (the plain columns NULL after 0016); screens say `(erased)` from `erased_at`; an erased row has no hash left to match. **"(unreadable)" is never saved as a name:** a partial name edit whose other part won't decrypt is refused with `409 name_unreadable` (give the whole name), and a `push_dentally` for such a person waits at claim time. **Unchanged:** the change feed (`changed:["name"]`, never the value), the audit (`name`/`first_name` values only encrypted in `audit_value`), the Dentally payload (rendered at claim), every API shape. `lead.alt_contact_name_enc` stays on the 0x01 notes key. Postcodes and `birth_year` (the rest of S2) and staff names (S4) are not in this change |

### 15.4 Flag actions by kind (the first item is `primary`)

| Kind | Actions |
|---|---|
| `missed_callback` | `ring_now` · `rebook` (+`at`) · `give_to_me` |
| `ask_hamza` | `done` (with `note`: shown to her on the timeline) |
| `not_reached` | `try_again_7d` · `email_only` · `not_going_ahead` |
| `cant_reach` | `not_going_ahead` · `done` |
| `details_differ` | `use_new` · `keep_dentally` |
| `reply_to_check` | Claude's suggestion first: `book_callback` (uses `suggested.at`, or `at` in the body), `open` ("WhatsApp the answer" / "Add details"), or `ask_hamza`. Then `done` |
| `duplicate` | `compare` · `done` (not a duplicate). Merge is week 2 |
| `dentally_error` | `open` (Fix) · `done` |
| `retention_review` | `keep`, `open` ("Open to erase": the person page, **Export or erase**, §9.30; the reason is then `retention`) |
| `security`, `bulk_access` (17 Nov, M36, M38) | `done` (owner only) |
| others | `done` |

Reception may resolve `reply_to_check`, `missed_callback`, `dentally_error` and `details_differ`. Every other kind needs `flags.resolve_any` (owner), otherwise `403`.

### 15.5 Tests (`php api/tests/run.php`, 292 tests on 6 Dec incl. the import refresh and its safety review and 28 for the encrypted names, `test_99n_names`, M40; 132 + 39 for the Meta link, §17.9, + 29 for no-password device links, §2.2, + 16 for security hardening stage 1, M31, + 11 for stage 2, M32–M34, + 22 for stage 3, M35–M38)
- `test_93_redteam_fixes` (6 Dec, M39, 13 tests): one regression test per red-team finding R1–R13 (the self-unlocked lead read, one-by-one reads, bound ciphertext and the 0016 re-seal, the documented blind-index risk, replies:write limits, the sign-up budget, ad-metric bounds, the signed and outside audit anchors and the guard flag, 503 busy on a held lock, the Apache slow-client limits, the per-connection sign-in lock).
- `test_98_access_erasure` (17 Nov, M35–M38, 21 tests): a password alone never re-auths with the code on (not counted), a code does; the set-up and enable need a re-auth (a forced set-up has 5 minutes from sign-in, then "sign out and sign in again"); recovery codes (ten, 12 digits, HMAC only, single use at sign-in and re-auth, typed in the password box too, the owner told, new ones replace the old, gone when the code is off); the owner's Reset 2FA (re-auth, not for yourself, reception refused); `php app/reset-2fa.php` (`--yes`, audited as the system); wrong current passwords sign the session out on the 5th; unknown, link and known emails take about the same time; a device session gets `ask_owner`; every scope ends (90 days, rotate renews, an old no-end scope read as 90 days from creation, `erase:run` refused, the 14-day warning once); a token manager's password change turns Claude's tokens off but not the intake token; flags for a new login, a new device, a token from a new connection (HMAC only); the erase fixture (family, notes, history, texts, flags, `/d` link, Claude's read, a stored Claude reply, a run error, a Stop note, a merged older record) and then **no personal value anywhere in any table** (every column, every decrypted `*_enc`, every audit value), the chain verifying, the feed entry, the Meta row `erased`, Claude's upsert of the same sheet row answering `erased`; Erase owner only, re-auth, the typed name, a reason code, never the Practice Patient; a family member's erase; the export (owner, re-auth, reason, `no-store`, attachment, everything decrypted, the reason encrypted); `Erase::PLAN` covers every `*_enc`/`*_hmac` column; the read bucket (429, one flag, one audit row, the next window, rows weighting); `view_lead` once an hour; Claude's read gate and daily cap; the update window before 0015. Plus `test_05` (0015 fresh, re-run, from an install before it), `test_10` (ten recovery codes on the installer's done page; no `erase:run`; every scope ends), `test_20`/`test_22` (re-auth by code, the set-up's re-auth), `test_80` (the lead-read gate)
- `test_97_free_text_search` (17 Nov, M32–M34): every text column encrypted or on the allow-list; every writer (next step, Not going ahead, the other contact, Stop, a flag's note) stores ciphertext only, the screens, Claude's read and undo still show the words, nothing readable in `lead`/`flag`; `(unreadable)` with one flag; the update path on its own database (the update window with the old schema, 0013, 0014 waiting with exit 3, `cron.php backfill` twice with the same result, 0014 dropping the columns, the backfill then idle); `POST /api/search` and `POST /api/people` (GET refused), CSRF and Origin, no idempotency row. Plus `test_40` (no `digitGrams`, no `phone_gram`, erased leads, the limit, an unreadable number, the same hits as the old index on fixtures, exact match by `phone_hmac`), `test_05` (no `phone_gram`) and `test_99` (after the whole suite: nothing left for the backfill, every note decrypts, none in an audit row)
- `test_51_audit_allow_list` and `test_99_hardening` (17 Nov, M31): nested allow-list cases (a list item's unknown key, a map with a non-code key, free text under a code key, an odd key name), the encrypted and chained context (edits caught, erasure verifies), a v2 row and the update window in the same chain, every literal key in an `Audit::record` call classified; then, after the whole suite: no `audit_unclassified` line, every row v3 with empty plain context columns, no name, phone, email, postcode, IP, user agent or typed reason anywhere in an audit row, the chain verifying after a lead's values are erased; Dentally and Claude errors encrypted (reception sees a count), no outbox error text, `(unreadable)` with one flag, browser-session cookies, the installer lock and fail-closed, Argon2id required, the environment overrides, the log purge, `.user.ini`/`.htaccess`
- `test_96_auth_device_links` (16 Nov, §2.2, 24 tests) + additions to `test_05_migrations` (0011 fresh, re-run, an existing install, and new code on the old schema), `test_10_installer` (the owner keeps `password`), `test_30_security` (the device POST checks Origin and takes JSON only) and `test_00_lint` (`'reauth_required'` only in `SessionManager.php` and `Problems.php`): adding a link user (re-auth, owners refused, a role with an owner permission refused); GET never uses the link up; the POST guards; acceptance (cookie `Max-Age` 90 + 14 days, `device_label`, `lock_ack`, the `new_device` flag, `email_hmac` NULL); reuse and old links never counting; the parallel double tap (exactly one 200); no idle lock for 87 days; the 90-day and the lowered expiry; 30 days unused (background polls don't count; the cron); every password route → `ask_owner`; every re-auth route and owner route → never `reauth_required`, a forced owner role signs the device out, the Ctx cap; Reception's everyday screens; login refused for a link user, the lockout leaving links working and never reset by a link; a new link killing the old; method/purpose mismatch; the Devices list and per-device sign-out; the 5-device limit; turning off; method switches never auditing a credential; a signed-in browser (409, nothing used up); the per-IP limit; signing one or all devices out cancelling the unused link, and a dead link re-posted audited once; the fixed dummy hash at the real cost; the audit chain with no raw token; the update window (old schema)
- `test_10_installer` + `test_22_auth_owner_2fa` (15 Nov, §2.1): the install default (off, audited; the rest of the suite then runs with the switch on); an install with **Skip for now** on a second instance (no code, the switch off and audited, `totp_skip`, the token once, the keys line, locked, password-only sign-in audited as such, the chain verifies, the code turned on later is always asked; skipping without the owner's step cookie finishes nothing); off: an owner without a code goes straight to `active` (invite and sign-in), one with a code is still asked, reception can't see or change it; the role change follows the switch; on again: `totp_setup` at the next sign-in, the open session moved to the set-up and never idle-locked, enabling upgrades it; every flip re-auth'd and audited
- `test_70_domain_rules`:
  - the ladder, call-back windows, household completeness and the cool-off
  - the house-rules checker on every approved §12 template (literal and rendered) plus the banned-wording cases
  - the never-send-a-text checks: no route, nothing queues a `send_text` (R1 only takes the slot), the database's unique key, Stop/used/Practice refusals; the /d page wording
  - details validation
- `test_80_sync`, Claude over HTTP:
  - import: dry run, real run, re-run, and no first contact again
  - upsert with R1/R2/T2 (the form's opener: no C1, no text), a second sign-up for the same person (no second opener or text, Stop carried over, sheet rows folded in on Sunday), duplicates and details-differ
  - claim and complete with R4, and the write-once text
  - claim re-checks: Stop, landline, `text_skip`, R3, Pause, window
  - the Dentally round trip and the error flag
  - replies (STOP, question, call-back) and Claude Stop
  - the change feed carries no personal values and no Practice Patient
  - the decrypted read and its audit
  - fail ×3 → flag, ad metrics, and the import scope's expiry
- `test_85_ring_next`, staff over HTTP:
  - queue order and hidden reasons, the atomic claim (two parallel requests), lock pill, renew and break
  - dial, the ladder, cool-off, Undo (in time, expired, someone else's), one voicemail, 2 tries a day
  - every outcome, Got details validation and R3/R8/R20, the name + DOB duplicate
  - Stop and owner-only undo with re-auth, WhatsApp/email compose and "Sent?"
  - the calling window, including the 08:31 narrowing check
  - Finish these and abandon, R11/R5/R15
  - the person page actions, Add someone, Sundays, the Practice Patient
  - every home screen (Overview under 4 KB), Board guards, and the audit chain
- `test_87_texts` (15 Nov), staff and Claude over HTTP:
  - the six templates pass the house rules and fit one text with a 12-letter first name; emoji, the backtick, 161 characters, GSM-7 extension characters and banned wording are refused; curly quotes are made plain
  - every person-level block in plain English (Stop here and on another sign-up with the same mobile, wrong number, landline, no mobile, Not going ahead, Phone not working, not in Dentally)
  - queue (audit hides the words, the feed carries none), one waiting at a time, cancel by its author
  - Claude's claim (payload with the Dentally id), complete only with Dentally's SMS id, Sent on the page, the cool-off credited to the writer, the opener untouched
  - the 3-per-person limit across sign-ups, reception refused, the owner's override only after re-auth
  - claim re-checks (Stop, wrong number), 08:00–21:00 and Pause deferrals, fail with a reason
  - the Practice Patient (nothing queued; Call works out of hours), the import carrying the prototype's texts, Numbers v1 for both roles
  - review fixes (15 Nov): one waiting per person across sign-ups and the claim-time backstops (`over_cap`, one per mobile in flight); a lease that ran out (late complete accepted, `previously_claimed_at`, no staff cancel); no hand-out after 20:45; the flattened wording check, June/April/August/Jan, accented names, the named character; "Write my own" untouched; Dentally's opt-out and no-mobile blocks; the fail `error` kept out of the audit chain; 20 an hour; the import keeping one waiting and the cap; 0007 moving the token; 6 parallel queues on 2 sign-ups (a server with 8 workers) leaving exactly 3
- `test_85_ring_next` also covers No answer on a call-back missed by a day (moved to the first working day after now, "Call-back missed, was …"), and `test_70_domain_rules` "1st line" and "Flat 2/1" not being dates
- `test_80_sync` also covers the owner moving the import permission (re-auth, ≤ 14 days, the token follows), and `test_30_security` the Mon 23 Nov default and a late install

---

## 16. Integration run (14 Nov)

**The Monday acceptance check runs end to end:** `node crm/tests/acceptance.spec.js` (after `cd crm/web && npm run build`; about 6 minutes; local MariaDB user `kd_test`). It:
- stages the real Hostinger layout with `node web/scripts/stage.mjs <dir>` (`public_html/` = built front end + `api/index.php` + `d/` + `install/` + `.htaccess`; `app/`, `config/`, `storage/` next to it) and serves it with `php -S … -t <dir>/public_html crm/tests/router.php`, a router that mirrors `.htaccess` (denies, rewrites, the "Header set" block, the JSON-only CSP under `/api/`, cache rules). No `KD_CONFIG_DIR`/`KD_APP_DIR` overrides: the front controllers find `../app` and `../config` as on the server;
- runs the web installer (step 1, then the owner's 2FA step 2, where **Skip for now** is also offered, Claude's token shown once), imports 30 synthetic households (`crm/tests/lib/synthetic.js`) through `POST /api/v1/import` as Claude, then drives the §14.1 items in Playwright at 1280px and 390px;
- moves the server clock with `X-KD-Test-Now` (test env only) on every request, so it runs the same on any day: Claude imports Sunday 17:00, the team works Monday from 08:20. The minute cron is run at those times with `KD_TEST_NOW=<ISO> php app/cron.php minute`, honoured only when `secret.php` has env `dev`/`test` and `allow_time_travel` (exactly like the header; production ignores it).

**Integration fixes (both codebases):**
| Where | Problem | Fix |
|---|---|---|
| `web/src/screens/ringnext.tsx` | "Rang from another phone? → Yes, log it" sent No answer / Voicemail without `dial_source` (Preact state read before it updated), so the server answered `400` and the page threw an unhandled rejection | A ref carries the choice into the same tick; one-tap outcomes now toast any refusal instead of rethrowing (only Got details maps field errors back to its rows). `web/tests/mock-api.mjs` now enforces `dial_source` like the server, so the smoke run would catch it |
| `api/app/src/Domain/Queue.php`, `QueueController::queue` | The queue left out people on someone else's call, so the front end's lock pill never showed: acceptance item 2 failed on Hamza's screen | See §15.2 (10.1) |
| `api/app/src/Controllers/HomeController.php`, `web/src/screens/overview.tsx` | Tile comparisons showed "▲ ▲ 2 more…" (glyph in the server text and from the front end) | See §15.2 (8.3) |
| `api/app/src/Domain/Hours.php` (+ `Queue`, `Outcomes`, `QueueController`) | Mid-sentence day labels were lower-cased whole: "Signed up sun 8 nov, not rung yet", "check for a reply wed 18 nov" | `Hours::dayInline()` lower-cases only today / tomorrow / yesterday |
| `web/src/styles/app.css` | On desktop, toasts sat over the side sheet's fields (Got details) | With a side sheet open, toasts stay in the area to its left |
| `api/app/src/Core/Audit.php` | The owner's audit viewer printed live lock tokens in lock claim/release rows | `lock_token` joins the hidden (encrypted) audit fields |
| `web/src/screens/person.tsx` | "Quiet hours until 08:00" showed twice (the shell bar and the person banner) | The person page leaves it to the shell bar |
| `api/app/cron.php` | No way to run the cron at a test time | `KD_TEST_NOW`, test env only (above) |
| `web/scripts/stage.mjs` | Staged only to `web/release` | Optional output dir argument |
| `web/tests/apache-static.mjs` | The service-worker check was skipped (Chromium refused the SW script behind the self-signed test certificate; the error text also changed, so the skip stopped matching) | Chromium runs with `--ignore-certificate-errors` there, so the SW is now checked under Apache over TLS (22 of 22) |

**15 Nov, the Meta link (§17):** the acceptance run adds the item "Meta link": the fake Graph server on 127.0.0.1, the owner's set-up through the API (keys hint-only, Find my Page and forms keeping only the Kirkcaldy Page, forms Live/Test, the verify handshake, Connect Page, both switches on), a badly signed webhook refused, a signed leadgen webhook → the person in Lead Desk within the minute cron (Facebook, meta_form consent, no opener from Lead Desk), Claude's sheet row with the same lead id → `updated`, one person, no second opener, then "Signed up" and "Details complete" reaching the fake Graph server with only the lead id and the stage, and Settings › Meta connection showing Working. Result: 236 checks, 0 failed, 19 items.

**15 Nov (go-live additions):** the acceptance run adds the item "Staff text through the Dentally outbox" (Amy queues a text on the person page; Claude claims it with the Dentally patient id, is refused without Dentally's SMS id, completes with it; the page shows Sent and the count; landline and Not going ahead are blocked in plain English; the audit hides the words). Result: 222 checks, 0 failed, 18 items. After the review fixes (15 Nov, later): 224 checks, 0 failed (adds: after a reload and Cancel the composer is filled again; the phone fold has no card in a card). `web/tests/real-api.mjs` no longer depends on the time of day (M16), and `tools/verify_upload_zip.py` counts the migrations in the zip instead of expecting five.

**17 Nov, one-tap sign-in links on the real stack (§2.2):** `tools/verify_upload_zip.py` adds 9 checks under Apache + mod_php + TLS against the zip itself: the owner adds a Reception person with a one-tap link; a GET of the link names the person and does not use it up; one POST signs the device in as a device session; the `__Host-kd` cookie is persistent (`Max-Age` = (90 + 14) days), HttpOnly, Secure, SameSite=Strict; `/api/me` works on it; `POST /api/auth/reauth` answers `403 ask_owner`; the used link answers `404 invite_invalid` ("Ask Hamza for a new one") on another device; the owner sees the device; **Sign out all devices** ends it (`401` with `sign_in:"link"`). Result: 87 checks, 0 failed.


**17 Nov, the security hardening on the real stack (M31–M38, plan B1–B9):** `tools/verify_upload_zip.py` adds a section 7 (44 checks) against the zip itself, with the synthetic import loaded: (1) no phone, email, date of birth, address or note in any plain text column of any table, and surnames only in the name columns (`lead`/`person` name and postcode columns, plain until S2; the same list as test_97's `deferred_s2`), with a self-test that the scan sees real rows; no `phone_gram`, no plain note columns, no ip, browser or reason in audit rows; (2) `POST /api/search` by surname and by 6 digits of a mobile, `POST /api/people` with `q`, `GET /api/people?q=` → 400, `GET /api/search` → 405, no session → 401, another Origin → 403, no idempotency row, and no surname in Apache's access log; (3) `php app/cron.php backfill` as the web user: idle on a fresh install, then on a simulated upgrade (the old plain columns put back with 3 notes, 0014 un-recorded) `migrate.php` waits with exit 3, the backfill encrypts 3 and leaves 0, a re-run encrypts 0, `migrate.php` drops the columns, the screens read the notes back; (4) the export and erasure of one imported sign-up: a fresh 2-step code is needed for each (the password alone is refused, a used code is refused), the export is `no-store` and holds her decrypted note, a wrong typed name is refused, the erase removes her and 2 family members, and a full `mariadb-dump` afterwards holds none of her 9 values; search no longer finds her; the audit chain verifies (daily job and API); storage/ holds no personal value. The acceptance run starts its `php -S` with `opcache.revalidate_freq=0` (the Meta step rewrites `config/secret.php` mid-run; a 2-second OPcache window made it flaky after `npm run smoke:real`). Result: 131 checks, 0 failed.
---

## 17. Meta link ✅ (15 Nov)

The direct link between Lead Desk and Meta: **Phase 0** (foundations), **Phase A** (Facebook/Instagram instant-form sign-ups) and **"Share lead quality with Meta"** (the Conversions API). The build spec is `META_INTEGRATION.md` (§1–§10 and §11 for lead quality); this section is what was built, and it wins where the two differ. **Chats (Phases B and C: WhatsApp, Messenger, Instagram) are not built**: their routes don't exist, their settings keys are refused, and Settings shows them as "Coming later". **Every switch starts OFF.**

Code: `api/app/src/Meta/` (`Graph`, `Transport/{Transport,CurlTransport,FakeTransport}`, `SendGuard`, `Secrets`, `Webhook`, `Leadgen`, `LeadPoll`, `FormMap`, `Health`, `Status`, `Capi`, `Erasure`, `Jobs`, `Assets`, `JobState`), `Domain/Signups.php`, `Controllers/Meta{Webhook,Admin}Controller.php`, migrations `0008_meta.php` (the spec's `0006_meta.php`; 0006/0007 were taken) and `0009_meta_capi.php`. Front end: `web/src/screens/settings-meta.tsx` (Settings › Meta connection).

### 17.1 The public webhook

| # | Method and path | Auth | Request | Response |
|---|---|---|---|---|
| 17.1a | `GET /api/meta/webhook?hub.mode=subscribe&hub.verify_token=…&hub.challenge=…` | public | – | `200 text/plain` with the challenge, `Cache-Control: no-store`, when the mode is `subscribe`, the verify token matches (constant time) and the challenge is digits (Meta always sends an integer). Anything else `403 forbidden`. The query string is never logged |
| 17.1b | `POST /api/meta/webhook` | public, no Origin check, no CSRF (Meta sends neither; the signature is the control) | Meta's JSON | `200 text/plain` `EVENT_RECEIVED`, only once the rows are stored (a failed transaction is `500`, so Meta retries) |

POST, in order: `Content-Type: application/json` and `X-Hub-Signature-256: sha256=<64 hex>` are checked **before the body is read** (else `403 signature_failed`); the body is capped at 1 MiB (`413 too_large`, also without a `Content-Length`); no app secret saved yet → `503 meta_unavailable` with `Retry-After`; HMAC-SHA256 over the **raw bytes** compared with `hash_equals`, before any rate limit (a valid signature is never blocked; the legacy sha1 header is ignored); failures count per IP (30 in 10 minutes), after which they stop writing rate-limit rows and raise **one** `meta_down` flag (`sig_fail`); `json_decode` with `JSON_BIGINT_AS_STRING` (`400 invalid_json`). Each `entry[].changes[]` element is one item:
- **`page` / `leadgen`:** the Page must be the known Kirkcaldy Page (`value.page_id` and `entry.id`), and `created_time` within 8 days and not over 10 minutes ahead; otherwise the receipt is stored `ignored` with `unknown_asset` / `stale` and nothing else happens (no Graph call, ever). A known Page: a `meta_event` receipt (`done`, no payload) plus a `meta_lead_intake` row: `queued` (form Live or Test, instant sign-ups on), `held` (instant sign-ups off), `ignored_form` (an unknown or Ignored form; ids kept, nothing fetched), an `erased` row left alone. A repeat is a no-op (`INSERT … ON DUPLICATE KEY UPDATE`).
- **Anything else** (WhatsApp, Messenger, Instagram, other fields): a receipt stored `ignored` without payload (`object` / `field`). No payload is kept for anything in this build.

Any other path under `/api/meta/webhook/` is `404`. Dedupe keys are `prefix:` + hex HMAC (`blindIndex('meta_dedupe', id)`): never an id in clear.

### 17.2 Instant sign-ups (Phase A)

The minute cron (`cron.php minute`, after the core jobs, under its own non-blocking lock `storage/cron-meta.lock`, stopping 50 s after the process started; **no new cron line**; `cron.php meta` runs it alone) does:
1. **Erasure sweep** (§17.7).
2. **Held → queued** once `meta_leads_live` is on (rows under 90 days).
3. **Lead fetches:** each due `queued`/`failed` intake row of the known Page whose form is Live or Test: `GET /v27.0/{leadgen_id}?fields=id,created_time,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,form_id,field_data,platform,is_organic,custom_disclaimer_responses` with the Page token → `FormMap` (Appendix C; exact keys from the form's questions, else the `meta-leads.gs` heuristics) → `Signups::upsertOne` under the sign-up lock. The person is `source` facebook / instagram (`platform = ig`), `consent_source = meta_form`, `consent_text_version` = the form id, `ad_id`/`ad_name` (the id alone when the name is missing), `marketing_opt_in` from the optional box. **The opener is left out** (the sign-up sheet sends it): R1 takes the text slot as `opener_sent_by_sheet` and queues no C1 (M28). Audited `lead_create` as system with reason `meta_webhook` / `meta_poll`; change feed `lead/create`; rule **R21** fires. Results: `upserted` (+ `result` created/updated/unchanged/duplicate_suspected, `opener_assumed` when created), `ignored_test` (a Test form, an organic lead with no ad and an example.com email, or Meta's testing-tool values: **no person**; only the field names are kept, for "Last test sign-up 14:02 · fields found: name, phone, email, postcode"), `sample` (the dashboard's sample id, one digit repeated, failing 100/33: no person, no flag), `gone` (100/33 twice), `erased`, `failed` (`last_error`: `graph:190`, `net:timeout`, `map:no_name` (+ a `meta_down` flag `map`), `not_set_up:page_token`…; backoff 1, 5, 15, 60, 240 minutes, then 6-hourly; a `meta_down` flag `leads_failing` at 8 tries). The lock held → the row stays queued, retried in a minute. A token refused (190/10/2xx) or Leads Access revoked (103) → `meta_down` (`token`); the sign-up waits and is retried.
4. **The safety poll** every `meta_poll_minutes` (5–15), only while instant sign-ups are on, for each **Live** form: `GET /v27.0/{form}/leads?limit=100&fields=…&filtering=[{"field":"time_created","operator":"GREATER_THAN","value":<high water − 900>}]`, next pages rebuilt from `paging.cursors.after` (at most 5), **never** `paging.next`. A lead the webhook missed is intake'd with `via = poll` and processed with the lead already in hand (no second GET). `X-Business-Use-Case-Usage` ≥ 75%, or a rate-limit error (80005…), skips until access is regained. The first look-back for a form is 15 minutes before it was set Live.
5. **The hourly health check:** the system user token (`debug_token` with the app token `{app_id}|{app_secret}` in the header; valid, the 8 Phase A scopes, expiry: a `meta_down` flag `token` / `token_expiry` 14 days before), the Page token (`type = PAGE`; made again from the system user token if not), **"Require app secret" is on** (one call without `appsecret_proof` must be refused, else the Keys light is "Needs a look"), the Page subscription (`GET /{page}/subscribed_apps`; missing → the full field list POSTed again, audited `meta_resubscribe` as system; a flag `subscription` if that fails), the app's webhook subscription, form discovery (a new form is stored **Ignored** and shown as "New form: Live, Test or Ignore?"; its questions are mapped once it is Live/Test), lead access (daily; `has_lead_access` false → flag `lead_access`), and the Conversions API token (§17.6).
6. **"Not in the sheet"** (M28): one `meta_down` flag (`sheet_lag`), never a send.
7. **Lead quality** scan and send (§17.6).

Daily (`cron.php daily`): `meta_event` receipts after 30 days (never under 9), failed payloads after 7, `meta_lead_intake` after 120 days (so `erased` rows outlive Meta's ~90), sent/cancelled/dead lead-quality rows after 30 days; counts audited `meta_purge`.

### 17.3 Settings › Meta connection (owner, `meta.manage`; reception gets `403` everywhere)

| # | Method and path | Extra | Request | Response |
|---|---|---|---|---|
| 17.20 | `GET /api/meta/status` | background | – | `MetaStatus` (below). **Never a secret value** |
| 17.21 | `PUT /api/meta/secrets/{key}` | re-auth | `{value}` | `{key, set:true, hint:"…a9F2", set_at, check:{status, detail, expires_at}}`. `key` ∈ `app_secret` (32 hex), `system_user_token`, `capi_token`; the WhatsApp keys → `400` ("comes later"); anything else `404`. Checked at once (never fails the save): the system user token with `debug_token`, the Conversions API token by reading the dataset. A new system user token clears the Page token, which is made again. Audited `meta_secret_set` (key + hint only) |
| 17.22 | `DELETE /api/meta/secrets/{key}` | re-auth | – | `204`. Audited `meta_secret_cleared` |
| 17.23 | `POST /api/meta/verify-token` | re-auth | `{}` | `{verify_token, webhook_url}`: 32 random bytes as hex, **shown once**; it replaces the old one |
| 17.24 | `POST /api/meta/discover` | – | `{}` | `{business:null, system_user:{id,name}, page:{id,name}\|null, forms:[MetaForm], ad_account:{id}\|null, instagram:{id,username}\|null, hidden:{pages, ad_accounts, instagram}}`. Only the Page named exactly "Kirkcaldy Dental & Implant Center", its forms, `act_1207154818311419` and the Page's Instagram account are returned and stored; anything else is counted, never written to `meta_asset`, a log or the audit. Makes the Page token |
| 17.25 | `PUT /api/meta/assets` | re-auth, `version` | `{app_id, page_id, forms:[{id, mode:"live"\|"test"\|"ignored"}], version}` | `{status: MetaStatus, requeued}`. Only ids 17.24 stored. A form set Live/Test re-queues its `ignored_form` rows under 90 days (held while instant sign-ups are off) and maps its questions. Audited `meta_assets_set` |
| 17.26 | `POST /api/meta/subscribe` | re-auth | `{}` | `{subscribed_fields:["leadgen"]}` (Connect Page: `POST /{page}/subscribed_apps` with the full list for the live phases). Audited `meta_subscribe` |
| 17.27 | `POST /api/meta/check` | 1 a minute (`429`) | `{}` | `{status: MetaStatus}`: the health check now |
| 17.28 | `PATCH /api/meta/settings` | re-auth, `version` | `{key: value…, version}` | `{settings, version}`. Keys: `meta_leads_live`, `meta_opener_by_sheet` (only `true`: `false` → `422 not_allowed_now` until the opener has a new home, H2), `meta_poll_minutes` (5–15), `meta_inline_process`, `meta_sheet_alerts` (H18(b): hold webhook people 20 minutes because the sheet still texts staff "call now"), `meta_capi_enabled`, `meta_capi_dataset_id` (digits). `chat_daily_limit` and the chat keys → `400`. Instant sign-ups on needs the Page connected; lead quality on needs its token (`422 not_allowed_now`). Each change goes through `Settings::put` (one `setting_change` audit row) |
| 17.34 | `POST /api/meta/capi/test` | 5 per 10 minutes | `{test_event_code}` | `{received, at}`. §17.6. Audited `meta_capi_test` |

A stale `version` (17.25, 17.28) → `409 version_conflict` with the fresh `MetaStatus` as `current`.

```ts
type MetaLight = 'ok' | 'warn' | 'down' | 'off';      // ● Working · ▲ Needs a look · ■ Not working · ○ Not set up / Off
interface MetaStatus {
  graph_version: 'v27.0'; send_live_on_server: boolean;
  server: { curl: boolean; post_max_size: string; max_allowed_packet: number; finish_request: boolean; memory_limit: string };
  areas: { key: 'server'|'app'|'leads'|'tokens'|'capi'|'whatsapp'|'messenger'|'instagram'; light: MetaLight; label: string; detail: string; fix: string|null }[];
  secrets: { key: 'app_secret'|'system_user_token'|'page_token'|'verify_token'|'capi_token'; label: string; set: boolean; pasted: boolean;
             hint: string|null; set_at: string|null; set_by: string|null; check: { status: 'unknown'|'ok'|'warn'|'invalid'; detail: string|null; expires_at: string|null } }[];
  app: { app_id: string|null; page: {id, name}|null; ad_account: {id, name}|null; instagram: {id, name}|null; webhook_url: string; webhook_verified_at: string|null };
  forms: { id: string; name: string; status: string; mode: 'live'|'test'|'ignored'; new: boolean; last_lead_at: string|null }[];
  leads: { last_webhook_at; last_poll_at; caught_by_poll_24h: number; last_test: {at, fields: string[]}|null; held: number; waiting: number; opener: 'sheet' };
  capi: { enabled: boolean; dataset_id: string|null; token_set: boolean; events: string[]; last_sent_at: string|null; last_error: {at, code}|null;
          waiting: number; dead: number; sent_24h: number; backfill: 'running'|'done'|null; last_test: {at, result}|null };
  settings: Record<string, unknown>; version: number;
}
```
`whatsapp`, `messenger` and `instagram` are always `off` with detail "Coming later".

### 17.4 Secrets and the Graph client
- **Write-only**, in `meta_secret`, never in `setting`: AEAD `0x02` (XChaCha20-Poly1305, subkey `enc:meta_secret` of `keys.enc`), additional data `kd-meta-secret:{key}:{sha256(app_url)}`, plus `instance_hash`: a ciphertext copied into another key, a patient value pasted in its place, or a database copied to another `app_url` is refused (treated as not set).
- **Graph:** v27.0 from config; the token in the `Authorization` header and an `appsecret_proof` on every call; the app token in the header only; the Conversions API token without `appsecret_proof` (Events Manager makes it for Meta's own Conversions API app). Errors carry only `graph:{code}[/{subcode}]` and `fbtrace_id`; URLs are never logged, only the path pattern. GETs retry at most twice on 5xx/network errors; POSTs never. Timeouts 5 s connect, 10 s total (30 s for the poll); responses capped at 5 MB; no redirects; HTTPS with verification.
- **Transport:** production → cURL to `https://graph.facebook.com` only. Dev/test → a loopback fake Graph server when `meta.graph_base` is set (`http://127.0.0.1:…`), otherwise an offline fake ("Can't reach Meta"); real Graph off production only from a dev instance with `meta.dev_real_graph` (its own test app).
- **Send guard** on every POST: off production, only to the loopback fake; in production only with `app_url` on team.kirkcaldydental.co.uk; any message send (a path ending `/messages`) is refused (`422 sending_off`) in this build.
- **Logs:** `Log::write` scrubs every context string of `access_token=…`, `appsecret_proof=…`, `input_token=…`, `Bearer …`, `EAA…`, 32-hex app secrets and `{id}|{secret}` app tokens.
- `config/secret.php` may hold `meta => [graph_version, send_live (false), transport, graph_base (dev/test only), signup_lock_wait (10)]`; installs without the block get these defaults.

### 17.5 Tables (`0008_meta.php`, `0009_meta_capi.php`; every table `utf8mb4_unicode_ci`)
`meta_secret`, `meta_asset`, `meta_event`, `meta_lead_intake`, `meta_job` exactly as META_INTEGRATION §2.1; `meta_capi_event` (§17.6). `flag.kind` += `meta_down`. Permission `meta.manage` (owner). Rule **R21** (instant, on): "Facebook/Instagram form sign-up → in the tracker, usually within 2 minutes". Settings (all off): `meta_leads_live` false, `meta_opener_by_sheet` true, `meta_poll_minutes` 5, `meta_inline_process` false, `meta_sheet_alerts` false, `meta_capi_enabled` false, `meta_capi_dataset_id` "1640383664300956".

**Enums.** `meta_lead_intake.status`: `queued` · `held` · `upserted` · `ignored_test` · `ignored_form` · `sample` · `gone` · `failed` · `erased`. `meta_event.status`: `new` · `processing` · `done` · `ignored` · `failed` · `dead`; `error_code`: `unknown_asset` · `stale` · `object` · `field` · `bad_item`. `meta_capi_event.status`: `queued` · `sending` · `sent` · `failed` · `dead` · `cancelled`; `cancel_reason`: `erased` · `practice` · `merged` · `no_meta_lead` · `test` · `gone` · `changed` · `undone` · `too_old`. `meta_lead_intake.last_error` also takes `error:<Class>` (an unexpected error in that one row). `meta_down` flag dedupe keys: `sig_fail` · `token` · `token_expiry` · `subscription` · `lead_access` · `map` · `leads_failing` · `sheet_lag` · `capi_token` · `capi_dead` · `job_error` (one step of the Meta minute job threw; cleared after a clean minute).

### 17.6 Share lead quality with Meta (the Conversions API)
Owner switch **"Share lead quality with Meta"** (`meta_capi_enabled`), default **OFF**; re-auth and audited like every switch.
- **Sent:** `POST https://graph.facebook.com/v27.0/{meta_capi_dataset_id}/events` (dataset `1640383664300956` "Kirkcaldy Dental – website") with the Conversions API token (`capi_token`), body `{"data":[…]}`, each event exactly:
  `{"event_name": "Signed up"|"Details complete"|"Not interested"|"Wrong number"|"Booked", "event_time": <unix seconds of the change>, "action_source": "system_generated", "event_id": <deterministic>, "user_data": {"lead_id": <Meta's lead id, an integer>}, "custom_data": {"event_source": "crm", "lead_event_source": "Kirkcaldy Lead Desk"}}`. `lead_id` is only ever an id of **15–17 digits with no leading zero** (never a UK phone number in any form, a date of birth or a sheet row); the payload builder refuses anything else.
  **Nothing else, ever:** no name, phone, email, date of birth, address, note, health detail or any other personal data.
- **Stages:** Signed up = when she signed up (`signed_up_at`); **Details complete** = the household's main person has her own date of birth and first line of address (time: `details_taken_at`) — the quality stage Meta should optimise for; Not interested = Not going ahead for any reason except `duplicate` and `couldnt_reach` (`lost_at`); Wrong number = the Wrong number outcome or tag (its time); Booked = stage Booked, only while `practice_mode` is `booking` and for a booking made after booking mode started. Each stage once per Meta lead id: `event_id` = first 32 hex of `sha256("kd-capi-v1:{lead id}:{stage}")`.
- **Undo:** a stage other than Signed up is queued only once Undo's window (10 s + 2 s grace + 3 s) has closed, and every row is re-checked at send time: a stage no longer true is cancelled `undone` and never sent (if it really happens later, the row is queued again and goes once).
- **Imported people** (`import_ref`): a stage stamped by the import (within 2 minutes of her creation) is not sent; only Signed up goes for them, and stages after the import as usual.
- **Never for:** someone without a 15–17-digit Meta lead id, the Practice Patient, merged or erased people, test data (an intake row `ignored_test`/`sample`, a Test-mode form, no ad and an example.com email, or Meta's testing-tool values: "test lead"/"dummy data" in the name or the email test@fb.com). Checked when queued and again when sent.
- **Mechanics:** `meta_capi_event` (one row per lead id and stage, `UNIQUE event_id`) is filled by a scan of the sign-ups whose lead or main person changed since the last minute (so a new code path can't skip it); switching on starts the **backfill**, the same scan over everyone once (each person's current stage history, once). The minute cron sends in batches of 20 (a row that failed before goes alone), with backoff 1, 5, 15, 60, 240 minutes then 6-hourly, `dead` after 8 tries (one `meta_down` flag `capi_dead`); a refused token → flag `capi_token` and the run stops; **rate limited** (4, 17, 32, 613, 80001, 80005) → the run stops at the first refusal, the batch goes back to `queued` without using up a try, and nothing is sent for 15 minutes; a 5xx also stops the run. A batch whose answer never came is sent again (Meta drops repeats by `event_id`). Meta refuses events over 7 days old, so an older stage is cancelled `too_old`. **Switched off, nothing is sent** (rows wait). **Kept:** sent rows as long as the person is (Meta's id and the stage only: the once-only record), deleted on erasure; cancelled and dead rows 30 days, except `too_old`. Off production nothing leaves the server (send guard; tests use the fake Graph server).
- **Status lights:** last sent, last error, events waiting (`MetaStatus.capi`, the `capi` area).
- **Send test event** (17.34): one "Signed up" event with Meta's `test_event_code` and a made-up lead id (`100000000000000`), never a real person's; works while the switch is off; needs the token.
- **Erasure:** her rows are deleted, queued or sent (§17.7).

### 17.7 Erasure
`Meta\Erasure::forLead($lead)` (the week-3 erase flow must call it in its transaction) keeps her intake rows as `erased` (adding one for any Meta lead id she had, `lead_key` included), deletes her `meta_event` receipts and her lead-quality rows. The minute cron's sweep does the same for any lead whose `erased_at` is set and that still has a lead-quality row, an intake row not marked `erased`, or a Meta lead id (on the lead or in `lead_key`) with no `erased` intake row, so nothing Meta-related outlives an erasure by more than a minute. The webhook, the poll and Claude's upsert then answer `erased` and never recreate her; Claude's upsert also answers `erased` straight away for any Meta lead id in an erased person's `lead_key`.

### 17.8 Decisions where META_INTEGRATION is silent or was changed (15 Nov)
| # | Decision |
|---|---|
| X1 | Migrations `0008_meta.php` + `0009_meta_capi.php` (0006/0007 were the staff texts) |
| X2 | The verify challenge must be digits (Meta always sends an integer); anything else is `403`, never echoed |
| X3 | No payload is stored for any webhook item in this build (leadgen receipts carry ids only; everything else is ignored), so `meta_event.payload_enc` stays NULL until chats |
| X4 | The tests' fake Graph server is reached through the real cURL transport on 127.0.0.1 (dev/test only); the in-process `FakeTransport` uses the same route table for unit tests and is offline when no handler is given |
| X5 | The "App and webhook" light is one area (`app`) |
| X6 | `meta_opener_by_sheet` can't be switched off from the API in this build (H2 is undecided) |
| X7 | `meta_sheet_alerts` is the switch for H18(b) |
| X8 | Not built from Phase 0/A: automatic renewal of a 60-day system user token (H19; Lead Desk warns 14 days before it ends), the Graph-version reminder for `meta-leads.gs`, `DELETE /{leadgen_id}` on erasure, the `/wa` and partner webhooks, `MAX_BODY_WEBHOOK` use, `post_max_size = 8M` and the COOP change (all Phase B) |
| X9 | Settings › Meta connection is in the main bundle, not a lazy chunk: under the 80 KB total a second chunk plus Vite's preload helper cost 1.3 KB more than the screen (web/README W25) |
| X10 | Lead quality uses a change scan rather than hooks in each code path, and custom event names; the 7-day cut-off is Meta's |
| X11 | (Build review) The Meta minute job runs each step, and each intake row, on its own: an error is logged (class and place), the row backs off (`error:<Class>`), the step raises `meta_down` `job_error`; names are cut to the 80-character columns. `cron.php daily` waits up to 3 minutes for the Meta lock rather than skipping the purges. Refused `GET /api/meta/webhook` verifications are logged at most 30 times per IP per 10 minutes |

### 17.9 Tests
- `test_90_meta_webhook` (8): the handshake (and the capped refusal log); signatures (raw bytes, bad/missing/sha1/wrong secret/wrong type → 403, nothing stored); unicode escapes; batch of 3; a 1000-item batch under 2 s; 1 MiB cap with and without `Content-Length`; unknown Page/form → `unknown_asset` and no Graph call; stale and future items; other objects; HMAC-only dedupe keys; 31 failures → one flag and no more rate-limit writes, a good signature still 200; DB failure → 500.
- `test_91_meta_leads` (15): webhook → person in `cron.php minute` (consent, ad, no C1, no text, R21, audit as system); Claude's row by `meta_lead_id` → updated, `sheet_row` filled, `sheet_matched_at`; reverse order; webhook + poll → one person; phone match within ±10 minutes; reconciliation (C1 once, never a text, deferred to 08:00; a time replaces); "not in the sheet"; test/organic/sample; ignored/unknown forms and held → fetched; the lock (`busy` row and `503 busy`, a 1213 retry leaves it free, the 1062 fallback); parallel upserts → one person; erased stays erased; the poll (overlap, cursor paging, never `paging.next`, 80005, usage 80%); 190; `map:no_name`; custom keys; no ad name; H18 hold; the Practice Patient never matched; one failing row or step doesn't block the rest (a `job_error` flag, cleared after a clean minute) and a 90-letter first name is cut to fit; an erased person's second Meta id in `lead_key` is swept and answers `erased`.
- `test_94_meta_admin` (8): fresh status all off; reception 403 and re-auth everywhere; the owner's flow end to end; write-only secrets (grep logs, audit, audit_value, flags, meta_event for every fake secret handed out); the instance-bound encryption; health (re-subscribe, "Require app secret", scopes, expiry, lead access, a new form); the send guard; log scrubbing, the after-send hook, the in-process fake, GET retries / POST never, the daily purge.
- `test_95_meta_capi` (12): off by default; switch on (token, re-auth, audit) and the backfill with only lead id + stage (whole personal values and the allowed strings checked on the wire); live stages each once at their time; never for test data, the Practice Patient or the erased; retries, dead-letter, a refused token, `too_old`, switched off, the guard; Send test event; phone/DOB/row digits in the Lead ID never sent; Undo inside the window never sent (`undone`), then once when real; sent rows kept through the daily purge (no second "Details complete"); a throttle stops the run for 15 minutes without using tries; testing-tool values, Booked only in booking mode, imported stages; `cron.php daily` waits for the Meta lock.
- Also `test_00_lint` (curl only in `CurlTransport`, Graph's host only in `Graph`, no `paging.next`, no template sends, nothing replies from cron or the webhook; the seeded-wording lint over every migration), `test_05` (every table and column `utf8mb4_unicode_ci`; the Meta seeds), `test_70` (the two sheet scripts' fixed welcome emails pass the house rules).
- Front end: `web/tests/smoke.mjs` (Settings › Meta connection at 1280 and 390, 20 checks), `web/tests/real-api.mjs` (the screen from the real API, 2 checks), `tests/acceptance.spec.js` (item "Meta link", 12 checks).
