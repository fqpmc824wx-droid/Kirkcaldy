VERIFIED FINDINGS: Lead Desk encryption audit (/home/user/Dental/crm)

Scope and method:
- I only read code. I wrote nothing in /home/user/Dental, touched no database and ran no git command that changes state. HEAD is now 5031b1c, and the only uncommitted change is in website-update/.
- There is still no device-link code in api/app or web/src. The table handset_pairing exists only in the schema (0001:678-687); no code uses it.
- The relayed user line ("I wasn't referring to the WhatsApp") says what is out of scope, not what is in scope. So the list below does not cover WhatsApp transit. The orchestrator may want to ask Hamza what he did mean.

Verdict counts: 41 CONFIRMED, 12 PARTLY, 1 REFUTED sub-claim, 3 INFO-only items. The duplicates from the five lenses are merged into 47 entries.

Columns: ID | sources | verdict | severity (corrected) | evidence | fix | effort | works on Hostinger shared?

== KEYS AND HOSTING ==

V01 | AT-F3, KEYS-F1, LEAKS-3, AC-03 | CONFIRMED | HIGH (risk the owner accepted)
- Evidence:
  - DEPLOY.md:40 says every site on u780084456 runs as the same Unix user.
  - Config.php:76-81 loads db.* plus keys.enc and keys.hmac from one file, config/secret.php (template secret.example.php:14-25).
  - chmod 600 (Installer.php:452) and 700 on config/ do nothing against that same user.
- Fix: a separate Hostinger account or plan with its own hPanel login and 2FA, or a VPS. Until then, patch or remove the other sites.
- An environment-variable or .user.ini key split gives about zero gain here (I agree with KEYS-F10a).
- Effort: M. Hostinger: only with a separate plan (UNCERTAIN whether a second Cloud plan gets its own Unix user).

V02 | KEYS-F2, LEAKS-3 | PARTLY | HIGH
- Evidence: DESIGN.md:2028 ("Hostinger's daily backups"); DEPLOY.md:155 (a third-party "account holder" has hPanel); DEPLOY.md:157 and secret.example.php:7-9 ("never next to DB backups").
- The repo intent is confirmed. The backup scope (files plus DBs together) is UNCERTAIN, but very likely.
- Fix:
  - 2FA on every Hostinger login, and remove shared access.
  - A DPA with Hostinger and a written agreement with the account holder, or move the site (V01).
  - Optional: wrap the keys with an external KMS (envelope encryption). That only beats off-server copies.
- Effort: S-M. Hostinger: yes.

V03 | KEYS-F7, LEAKS-1, AC-03 | CONFIRMED | HIGH
- Evidence:
  - DEPLOY.md:84-99 and 323: arbitrary cron `command`, with output read back via the API.
  - PROMPT-for-computer-Claude.txt step 1.3 (expiry "1 year") and step 2 (stored as a network secret on the "Default" cloud environment, usable by every session there).
  - Step 2.6 keeps an older mcp.hostinger.com secret as well.
- Whoever holds the key can `cat config/secret.php` and gets all keys plus the DB.
- Fix: revoke the key right after go-live and mint a short-lived one per deploy. Remove the old Hostinger MCP secret if it is unused.
- Effort: S. Hostinger: yes (process change).

V04 | AT-F8, KEYS-F4 | CONFIRMED | MEDIUM
- Evidence:
  - Crypto.php:21 and 40 accept only version byte 0x01, with a single keys.enc and keys.hmac.
  - Meta secrets derive from enc (Crypto.php:113-116).
  - The audit chain and blind indexes derive from hmac (Crypto.php:82-91, 118-121).
- Fix:
  - Keyrings with a key id in the blob header.
  - A `cron.php rekey` batch job that re-encrypts, recomputes the *_hmac and phone_gram values, and rewraps meta_secret.
  - Start a new audit chain segment per key epoch.
  - A runbook for a suspected key leak.
- Effort: M. Hostinger: yes.

V05 | KEYS-F8 | CONFIRMED | LOW-MEDIUM
- Evidence: no key fingerprint or check value anywhere (grep for fingerprint/kcv/canary in src finds nothing). secret.php bundles the DB password with the keys. The weekly encrypted dump in DESIGN.md:2028 is not specified.
- Fix: show a key fingerprint in Settings, do a restore drill, move the keys into their own file, keep an offline paper copy, and encrypt dumps to a sealed-box public key.
- Effort: S. Hostinger: yes.

V06 | KEYS-F3 | CONFIRMED | MEDIUM (down from HIGH)
- Evidence:
  - Sessions and API tokens are looked up by unkeyed SHA-256 (SessionManager.php:58, 87, 113; ApiTokens.php:103, 122).
  - user.password_hash, role and totp_enabled are plain (0001:35-57).
  - The owner_2fa_required setting is plain.
- Someone with DB write access but no files can mint an owner session or token, or overwrite the password hash.
- Severity is lowered because that attacker is rare here: prepared statements throughout, a localhost-only DB, and phpMyAdmin access normally comes with File Manager.
- Fix:
  - Store HMAC(token) using a key from the file. This covers sessions, tokens, invite_link and link_token, plus the future device-link table and handset_pairing.
  - Row MACs on user, role_permission and the security settings.
- Effort: S + M. Hostinger: yes.

V07 | AT-F7, KEYS-F6, LEAKS-13 | CONFIRMED | LOW (down from MEDIUM)
- Evidence: secretbox with no associated data (Crypto.php:25-32), so a blob can be swapped between rows or columns without detection.
- It needs the same DB-write attacker as V06, who can do worse more simply.
- Fix: v2 format 0x02 || key_id || XChaCha20-Poly1305 with AAD "table.column:public_id", as in Meta/Secrets.php. Build it together with V04.
- Effort: M. Hostinger: yes.

V08 | AT-F9 | CONFIRMED | INFO
- Evidence: the raw enc key is both the secretbox key (Crypto.php:31) and the HMAC key for subkey derivation (Crypto.php:115). No known attack.
- Fix: HKDF subkeys in v2.
- Effort: S. Hostinger: yes.

V09 | AT-F12 | CONFIRMED | INFO-LOW
- Evidence: ciphertext length equals plaintext length + 41 bytes (Crypto.php:31).
- Fix: sodium_pad in v2.
- Effort: S. Hostinger: yes.

== DATA AT REST: PLAIN COLUMNS ==

V10 | AT-F1, KEYS-F5, LEAKS-2 | CONFIRMED (one sub-claim REFUTED) | HIGH
- Evidence: plain VARCHAR columns lead.alt_contact_name, next_step_note, callback_said, stop_reason and lost_note (0001:180, 203, 206, 233, 239) and flag.resolution_note (0001:434).
- Writers: PeopleController.php:558-562, 676-678 and 702; Stops.php:45; Flags.php:84.
- Stops.php:45 stores the stop note in plain, while Stops.php:77 stores the same note encrypted in activity.text_enc.
- REFUTED (KEYS-F5): PeopleController.php:760 does not put staff text into audit.reason. The reason is "view:{view_id}:{field}", and view_id is regex-limited.
- Fix: *_enc columns in a migration, with decryption in Views. None of these fields is searched in SQL.
- Effort: S-M. Hostinger: yes.

V11 | AT-F2, LEAKS-5 | CONFIRMED (one sub-claim REFUTED) | HIGH
- Personal values reach the unerasable audit chain. Audit.php:38-45 is a deny-list, and Audit.php:152-171 checks only top-level keys. Confirmed leaks:
  - (a) dentally_error goes into after_json in plain (SyncController.php:218-219).
  - (b) postcode_key goes into before/after JSON in plain through Leads::update (Leads.php:121-134) when PeopleController.php:462 changes a postcode. postcode_key is the full normalised postcode, not the outward code (Text.php:36-40), so KEYS-F5's "outward code" wording is wrong.
  - (c) audit.reason takes free text: the unstop reason (PeopleController.php:879-887 → Stops.php:106) and the lock-break reason, which also contains a staff name (QueueController.php:181-185).
  - (d) ip and user_agent sit in the chained columns (Audit.php:84-86 and 130-131).
- REFUTED: the Settings.php:59 callers pass only fixed strings.
- Not a leak: birth_year never reaches Details::write audits, which audit only $changes.
- 0003 adds triggers that block UPDATE and DELETE, but that migration is optional.
- Fix:
  - An allow-list of non-personal keys; everything else goes encrypted into audit_value.
  - Move reason, ip and user_agent into audit_value, or chain over their HMAC.
  - A test that fails on any unclassified key.
  - Do this before go-live.
- Effort: M. Hostinger: yes.

V12 | AT-F4, LEAKS-10, KEYS-F5 | CONFIRMED | MEDIUM
- Evidence: names, family first/last names, postcodes and birth_year are plain (0001:167-169, 178-179, 301-309; Details.php:357; SyncController.php:615).
- Search is word-prefix LIKE on name_norm (PeopleController.php:223-229); a PHP-side scan could replace it.
- Duplicate checks: Rules.php:290-291 and Details.php:411-415.
- Fix: name_enc plus HMAC values for exact dedupe; drop birth_year and derive it from the DOB; postcode_enc plus a plain outward code. This trades away some search convenience, so it is a decision for Hamza.
- Effort: M-L. Hostinger: yes.

V13 | AT-F5 | CONFIRMED | MEDIUM
- Evidence: phone_gram stores deterministic 8-byte HMACs of 4-digit windows (Crypto.php:69-79; ContactIndex.php:54-67), so there are only 10^4 possible tags.
- Attack: DB read plus roughly 1,000+ chosen sign-ups builds the dictionary. Overlapping windows then chain back to full numbers. Without chosen input, shared prefixes and identical gram sets still leak a lot.
- Fix: drop phone_gram, decrypt live phone_enc and alt_contact_phone_enc values and scan in PHP, and keep phone_hmac for exact matches.
- Effort: S. Hostinger: yes.

V14 | AT-F10, LEAKS-6, AC-13 | CONFIRMED | LOW-MEDIUM
- Log::scrub (Log.php:53-61) removes only quoted strings, runs of 4+ digits and emails; names and postcodes pass through. Stored plain:
  - person.dentally_error (SyncController.php:202 and 216)
  - outbox.result_json error (Outbox.php:570 and 590)
  - claude_run.errors_json, truncated but not scrubbed (SyncRunsController.php:95)
- errors_json is shown to reception through /api/claude/status with perm leads.read (routes.php:88; AdminController runView).
- Fix: accept only error codes from a fixed list, or encrypt the free text. Show only error counts to non-owners.
- Effort: S. Hostinger: yes.

V15 | AT-F11 | CONFIRMED | INFO
- Evidence: unkeyed sha256 of method, path and body (Idempotency.php:30). Bodies have high entropy and rows are purged after 7 days.
- Fix: Crypto::blindIndex('idem', …).
- Effort: S. Hostinger: yes.

V16 | AT-F13 | CONFIRMED | LOW
- Evidence: staff name and email plain (0001:38-39); session ip and user_agent (78-79); login_attempt.ip (110); api_token.last_used_ip. Purges exist (Jobs.php:58-59).
- Fix: optional email_enc plus email_hmac, and HMAC the IPs.
- Effort: S-M. Hostinger: yes.

V17 | AT-F14 | CONFIRMED | LOW
- Evidence: CryptoError is caught only in Audit.php:291. Everywhere else it becomes a generic 500 (Kernel.php:152-154).
- Fix: catch it per field in Views, show "unreadable" and raise a flag.
- Effort: S. Hostinger: yes.

V18 | AT-F15, LEAKS-11 | CONFIRMED | LOW
- Evidence: Log.php:28 writes daily files, and there is no unlink anywhere in src. Jobs.php purges DB tables only.
- Fix: delete logs older than 30-90 days in the daily cron.
- Effort: S. Hostinger: yes.

V19 | AT-F16 | CONFIRMED | LOW
- Evidence: Passwords.php:17 silently falls back to bcrypt when Argon2 is missing. PHP 8.3 on Hostinger very likely has Argon2 (UNCERTAIN).
- Fix: an installer check that fails or warns.
- Effort: S. Hostinger: yes.

V20 | LEAKS-7 | PARTLY / UNCERTAIN | LOW
- Evidence: public_html/.user.ini sets log_errors=On with no error_log path. The .htaccess:46 FilesMatch rule would not block a bare file named "error_log".
- Whether Hostinger's LSAPI writes such a file next to the script is UNCERTAIN; by default it usually goes to the server log.
- The front controllers catch Throwable, so only fatal or parse errors would reach PHP's log.
- Fix: set error_log to storage/logs/php-error.log, set zend.exception_ignore_args=On, and add `<Files "error_log">` deny.
- Effort: S. Hostinger: yes.

== GDPR / ERASURE ==

V21 | LEAKS-4, AC-12 | CONFIRMED | HIGH (compliance, not crypto)
- Evidence: routes.php:193 erasure is 'todo'; nothing ever writes lead.erased_at; Audit::eraseValues (Audit.php:302) is never called; there is no export route.
- Fix: build erase before real data goes in. It should blank the plain columns, null every *_enc column, delete phone_gram and idempotency rows, and call eraseValues and Meta Erasure. Add an owner-only, re-auth-gated export of one person.
- Interim: document a manual procedure.
- Effort: M. Hostinger: yes.

== IN TRANSIT AND BROWSER ==

V22 | AT-F6, DT-01 | CONFIRMED | MEDIUM
- Evidence: GET /api/search?q= and /api/people?q= (endpoints.ts:63-64; routes.php:110-111). The SPA puts q in history (shell.tsx:333 → router.ts:24-31, pushState or location.hash).
- The app's own api_call_log stores the route pattern only (Kernel.php:300-306). The exposure is LiteSpeed access logs (retention UNCERTAIN) and browser history.
- Fix: POST with a JSON body, keep q out of the URL, and clear the old access logs after deploy.
- Effort: S. Hostinger: yes.

V23 | DT-02 | PARTLY | LOW
- Evidence: HSTS is max-age=31536000 only (.htaccess:61; SecurityHeaders.php:34).
- Adding includeSubDomains on team.* only covers *.team.*, so it adds little. The real gain is preload on the apex, which first needs every subdomain on HTTPS.
- Fix: max-age=63072000, and preload the apex after checking the subdomains.
- Effort: S-M. Hostinger: yes.

V24 | DT-03 | PARTLY (no attack) | INFO
- Evidence: .htaccess:15-16 skips the redirect when the request carries X-Forwarded-Proto: https. Only the client can add that header; a victim's browser never does, and an on-path attacker doesn't need it.
- Fix: drop the condition.
- Effort: S. Hostinger: yes.

V25 | DT-04 | CONFIRMED | LOW
- Evidence: the session cookie has Max-Age/Expires of up to 12 hours (Response.php:61-64; SessionManager.php setCookie). The server still enforces the 30-minute idle lock.
- Fix: make it a session cookie with no Max-Age.
- Effort: S. Hostinger: yes.

V26 | DT-05 | CONFIRMED | LOW
- Evidence: <Curtain/> renders next to a still-mounted <Shell><Screen/> (app.tsx:91-99), so patient data stays in the DOM behind the idle lock.
- Fix: unmount the Shell while the curtain is open, clear client state, and set inert.
- Effort: S. Hostinger: yes.

V27 | DT-06 | PARTLY / UNCERTAIN | LOW
- Evidence: no autocomplete="off" at details.tsx:305, 308, 350 and 355 or person.tsx:560 and 593-594; the other PII inputs have it. These inputs are not in a submitted <form>, so how much browsers save is uncertain.
- Fix: add autocomplete="off" to them.
- Effort: S. Hostinger: yes.

V28 | DT-07 | CONFIRMED | LOW
- Evidence: kit.tsx:278 writes to the clipboard and never clears it.
- Fix: clear it after about 60 seconds (best effort), and turn off Clipboard History and cloud sync on clinic PCs.
- Effort: S. Hostinger: yes.

V29 | DT-08 | UNCERTAIN | LOW
- Evidence: index.html is served no-cache (.htaccess:72-74), and there is no pageshow handler (grep).
- Fix: reload on `pageshow` when e.persisted, or serve index.html no-store.
- Effort: S. Hostinger: yes.

V30 | DT-09 | CONFIRMED (hardening) | INFO
- Evidence: the CSP has no Trusted Types.
- Fix: require-trusted-types-for 'script', with a sprite policy.
- Effort: S. Hostinger: yes.

V31 | DT-10 | NOT VERIFIABLE IN REPO | INFO
- Fix: run SSL Labs, add CAA records, and confirm the Hostinger CDN is off.
- Hostinger: partly (ciphers are Hostinger's choice; DNS CAA is in Hamza's control).

V32 | DT-11 | CONFIRMED (export not built) | INFO
- Fix: when export is built, use no-store, re-auth and encrypted output; add a print stylesheet.
- Effort: S-M. Hostinger: yes.

V33 | DT-13 | CONFIRMED | INFO
- Evidence: installer cookies have no __Secure- prefix (Installer.php:146 and others).
- Fix: rename them with the prefix.
- Effort: S. Hostinger: yes.

== ACCESS PATHS THAT BYPASS ENCRYPTION ==

V34 | AC-01, KEYS-F9 | CONFIRMED | HIGH (owner choice)
- Evidence:
  - Installer.php:385-387 sets owner_2fa_required=false.
  - AuthController.php:58: an owner without TOTP goes straight to an active session.
  - Tokens are created with no expiry (AdminController.php:176).
  - A password change revokes sessions but not API tokens (MeController.php:139).
  - There are no alerts on new devices, tokens or users.
- Fix:
  - The owner turns on his code and then the switch.
  - Alert flags on those events.
  - Revoke tokens as well as sessions after a suspected compromise.
- Effort: S-M. Hostinger: yes.

V35 | AC-02 | CONFIRMED | MEDIUM (down from HIGH)
- Evidence:
  - totpSetup requires re-auth only when TOTP is already on (MeController.php:146-151).
  - totpEnable has no re-auth (MeController.php:163-198).
  - An owner cannot disable TOTP (MeController.php:204-206).
  - There are no recovery codes.
- A session thief can enrol his own authenticator and lock the owner out.
- Fix: re-auth before setup and enable in the active state, recovery codes, an owner "reset 2FA" for others, and a CLI recovery script.
- Effort: M. Hostinger: yes.

V36 | AC-06 | CONFIRMED | MEDIUM
- Evidence: re-auth accepts a password even when TOTP is enabled (AuthController.php:136-147). That re-auth gates the 2FA switch (AdminController.php:101-106), tokens, users and Meta secrets.
- Fix: accept only a code for re-auth when TOTP is on.
- Effort: S. Hostinger: yes.

V37 | AC-04, LEAKS-8 | CONFIRMED | MEDIUM
- Evidence:
  - The Claude token gets every scope except intake:create, all with no expiry except import:write. erase:run is included although the route is a stub (ApiTokens.php:24-28, 41-48).
  - /api/v1/leads/{id} returns decrypted phone, email, DOB and address (SyncController.php:106-143).
  - The limit is 600 requests per 10 minutes (Kernel.php:179-186).
- Fix:
  - Split it into a sync token and a reader token.
  - Allow lead reads only where an open push_dentally or dentally_note item exists.
  - A daily cap on reads, with a flag when it trips.
  - An expiry on every scope; drop erase:run for now.
  - A flag on use from a new IP.
- Effort: M. Hostinger: yes.

V38 | AC-05 | CONFIRMED | MEDIUM
- Evidence:
  - Sessions have no rate limiter (RateLimiter is used only for tokens, Kernel.php:181).
  - Lists decrypt phone numbers (Views.php:124).
  - Lead detail decrypts background_notes with no audit row (Views.php:461).
  - Reveal has no throttle (PeopleController.php:740-767).
- Fix: per-session read buckets with a bulk_access flag, plus a view_lead access row or masked notes.
- Effort: S-M. Hostinger: yes.

V39 | AC-07 | CONFIRMED | LOW-MEDIUM (availability)
- Evidence: the lock is keyed on email only, and 5 failures in 15 minutes lock the account (LoginGuard.php:45-58, 79-106). Sessions already open survive the lock.
- Fix: key on email+IP, let a correct password plus a correct code through, and add a CLI unlock.
- Effort: S-M. Hostinger: yes.

V40 | AC-08 | CONFIRMED | LOW
- Evidence: the current-password check has no LoginGuard limit (MeController.php:122-129).
- Fix: count failures with sessionFail and require re-auth.
- Effort: S. Hostinger: yes.

V41 | AC-09 | CONFIRMED | LOW
- Evidence: `$user === null ||` short-circuits past Passwords::verify, so the timing equaliser never runs (AuthController.php:35).
- Fix: always call `Passwords::verify($pw, $user['password_hash'] ?? null)`.
- Effort: S. Hostinger: yes.

V42 | AC-10 | CONFIRMED | LOW
- Evidence: invite and reset links last 24 hours (UsersController.php:208) and the token sits in the URL path.
- Fix: about 2 hours for resets, plus a notice when a reset is used.
- Effort: S. Hostinger: yes.

V43 | AC-11 | CONFIRMED, not exploitable | INFO
- Evidence: isLocked fails open on a DB error (Installer.php:96-107). But with secret.php present the setup step never rewrites it (Installer.php:88), and sign-in needs the owner's password.
- Fix: fail closed when secret.php exists, and deny /install/ after install.
- Effort: S. Hostinger: yes.

== OUTSIDE THE CRM ==

V44 | LEAKS-9 | PARTLY | MEDIUM
- Evidence: leaflet/apps-script.gs:130-135 and 275-290. The alert email to OWNER_EMAIL carries name, phone, email and postcode, plus address and DOB when the form sends them. Commit 30e8a07 says the live form has no DOB/address fields, so in practice those two are likely empty. The SMS alerts carry name and phone. The Google Sheet holds everything in plain.
- Fix: alerts send a first name and a Lead Desk link only; after cut-over, clear the sheet's personal columns and check who it is shared with.
- Effort: S. Hostinger: not applicable (Google side).

V45 | LEAKS-12 | CONFIRMED | LOW
- Evidence: the DB password is generated by Claude (DEPLOY.md:70-71), and the fallback hands it over in chat (DEPLOY.md:125). The plain export.json sits in Claude's container during cut-over (DEPLOY.md:208-219).
- Fix: Hamza always changes the DB password in hPanel (C1), and the export is shredded.
- Effort: S. Hostinger: yes.

V46 | KEYS-F11 | CONFIRMED | INFO
- Evidence: KD_CONFIG_DIR and KD_STORAGE_DIR are honoured in production (Config.php:67-68); the installer accepts only a localhost DB (Installer.php:181).
- Fix: ignore those variables in production and keep Remote MySQL off.
- Effort: S. Hostinger: yes.

== REQUIREMENTS FOR THE DEVICE-LINK WORK (merged from DT-12, AC-14 and KEYS-F3; not a finding) ==

V47 | requirements for the device-link work | INFO
- Single use, a TTL of minutes, bound to one user.
- Store HMAC(token) with a key from the file, not sha256. This also applies to the existing handset_pairing.code_hash (0001:680) and to the planned /d link_token: d/index.php's TODO says SHA-256 for 10-character codes, about 60 bits.
- A GET only renders the page; only a POST with an Origin check uses the link. Remove the token from the URL with replaceState.
- For owners, require the TOTP code after the link, otherwise a link stands in for the password while the switch is OFF.
- The resulting session gets the __Host- cookie and the same 12 h / 30 min / re-auth rules. Using the link never counts as a re-auth.
- Any remembered-device secret is hashed and lasts 30 days or less. It is revoked on password change, role change, turn-off and sign-out-everywhere.
- Rate-limit link use and audit both creation and use, with an owner flag on use.

== PRIORITY ORDER ==
1. Owner actions today: V03 (revoke or shorten the Hostinger key), V34 (owner 2FA on), and 2FA on hPanel (V02).
2. Before go-live, small code changes: V10, V11, V22, V13, V36, V35, V41.
3. V21 erasure, then V37 and V38.
4. A "crypto v2" change: V04 + V07 + V08 + V09 + V06 (HMAC token storage).
5. V12, a decision for Hamza.
6. V01, its own hosting account. Without it, items 2 and 4 protect only against attackers who reach the database but not the files.

== KEY FILES ==
- /home/user/Dental/crm/api/app/src/Core/Crypto.php
- /home/user/Dental/crm/api/app/src/Core/Audit.php
- /home/user/Dental/crm/api/app/src/Core/Config.php
- /home/user/Dental/crm/api/app/src/Core/Log.php
- /home/user/Dental/crm/api/app/migrations/0001_schema.php
- /home/user/Dental/crm/api/app/src/Domain/Stops.php
- /home/user/Dental/crm/api/app/src/Domain/Leads.php
- /home/user/Dental/crm/api/app/src/Domain/Details.php
- /home/user/Dental/crm/api/app/src/Domain/ContactIndex.php
- /home/user/Dental/crm/api/app/src/Controllers/SyncController.php
- /home/user/Dental/crm/api/app/src/Controllers/PeopleController.php
- /home/user/Dental/crm/api/app/src/Controllers/QueueController.php
- /home/user/Dental/crm/api/app/src/Controllers/MeController.php
- /home/user/Dental/crm/api/app/src/Controllers/AuthController.php
- /home/user/Dental/crm/api/app/src/Auth/ApiTokens.php
- /home/user/Dental/crm/api/app/src/Auth/SessionManager.php
- /home/user/Dental/crm/api/app/src/Auth/LoginGuard.php
- /home/user/Dental/crm/api/app/src/Install/Installer.php
- /home/user/Dental/crm/api/public_html/.htaccess
- /home/user/Dental/crm/api/public_html/.user.ini
- /home/user/Dental/crm/web/src/api/endpoints.ts
- /home/user/Dental/crm/web/src/lib/router.ts
- /home/user/Dental/crm/web/src/app.tsx
- /home/user/Dental/crm/DEPLOY.md
- /home/user/Dental/crm/PROMPT-for-computer-Claude.txt
- /home/user/Dental/leaflet/apps-script.gs