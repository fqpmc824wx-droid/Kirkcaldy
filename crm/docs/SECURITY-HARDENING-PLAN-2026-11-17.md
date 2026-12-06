LEAD DESK DATA PROTECTION: HARDENING PLAN (built only from findings V01-V47)

Repo state when I wrote this:
- HEAD is now 17dfa30 (a privacy-page commit made after the audit's 5031b1c).
- crm/api/tests/test_70_domain_rules.php has a new uncommitted change, probably from the parallel workflow.
- There is still no device-link sign-in code. One correction to V47: crm/api/public_html/d/index.php:4-13 is the patient self-serve details page (link_token), not staff device-link sign-in. V47's hashing rule still applies to it.
- I made no edits and changed no git state.
- WhatsApp is out of scope, per Hamza's relayed line.

======================================================
PART A: FOR HAMZA
======================================================

Score now: 6/10. Phone numbers, emails, dates of birth, addresses and notes are already locked with strong encryption. But some short notes are still saved as plain words, some details slip into the permanent history log, and your own login has no 2-step code.

After the fixes, on today's hosting: 8/10. With its own hosting account as well: 9/10.

What gets locked that isn't now:
- The short notes on each person: next step, what they said when we rang, why they stopped or were lost, the other contact's name, and notes on flags.
- Anything that lands in the permanent history log: error messages, postcodes, reasons, computer addresses.
- What staff type into search. It will stop showing up in the website's logs.
- Names and postcodes, if you agree. The catch is that name search works a bit differently and is a little slower.

Only you can do these:
1. Today: turn on your 2-step code in Lead Desk, then turn on "require 2-step for owners". Put a 2-step code on your Hostinger login too, and remove anyone else's access to it.
2. Keep the keys backup on paper or a USB stick in a drawer. Never keep it in email or cloud storage. If the server dies and there is no backup, the data is gone for good.
3. Decide on separate hosting. Right now Lead Desk shares one account with your other websites. A small private server costs roughly £5-15 a month. Please check Hostinger's current price.
4. After launch, ask Claude to cancel its Hostinger access key, and change the database password yourself.

Why shared hosting can never be 10/10: the lock and its key have to sit in the same account as your other websites, so anyone who breaks into any one of those sites can open both.

======================================================
PART B: ENGINEERING SPEC
======================================================

General rules for every change:
- Migrations return SQL only (migrations/*.php return $sql), so they cannot encrypt. Every backfill is a PHP job.
- Add one new subcommand: `php app/cron.php backfill`. cron.php:32 allows only minute, daily and meta, so the list must be extended.
- Each backfill step works the same way:
  - It selects rows WHERE plain IS NOT NULL AND enc IS NULL.
  - It works in batches of 500, one transaction per batch.
  - On each row it encrypts, writes enc and sets plain to NULL.
  - It is safe to re-run.
  - It reports how many rows remain.
- A later migration drops the plain columns, but only after a test or check shows zero non-null plain rows.
- The first new migration is 0011. Agree the number with the device-link workflow first (see the coordination section).
- Audit rows cannot be rewritten: 0003 adds triggers that block it, and rewriting would break the hash chain.
- Go-live therefore needs a fresh install, or an audit table reset, AFTER B1 ships. Then no test-era plain values stay in the chain.

----------------------------------------------
MUST DO BEFORE GO-LIVE
----------------------------------------------

Step 0. Process items for the owner and deploy (no code)
- Covers: V03, V34 (owner part), V02, V45.
- Hamza turns on TOTP and then owner_2fa_required.
- Hostinger hPanel 2FA, and the third-party account holder's access removed.
- The hPanel API key is revoked after deploy, and a short-lived key is minted for each deploy. The old mcp.hostinger.com secret is removed from the Default cloud environment.
- Hamza changes the DB password in hPanel (DEPLOY.md C1). export.json is shredded after cut-over.
- Docs: DEPLOY.md:84-99, 125, 155, 208-219 and 323; PROMPT-for-computer-Claude.txt steps 1.3, 2 and 2.6.
- Effort S. Risk: none to the code.

B1. Audit allow-list (V11, HIGH)
- What:
  - Replace the deny-list at Audit.php:38-45 with an allow-list of non-personal keys, checked recursively, not only top-level as at Audit.php:152-171.
  - Every key not on the list goes encrypted into audit_value.
  - Move reason, ip and user_agent out of the chained columns (Audit.php:84-86, 130-131) into audit_value. Or chain over HMAC(value) and store the value encrypted.
  - Callers to fix:
    - SyncController.php:218-219 (dentally_error)
    - Leads.php:121-134 (postcode_key)
    - PeopleController.php:879-887 → Stops.php:106 (unstop reason)
    - QueueController.php:181-185 (lock-break reason and staff name)
- Migration: add the audit_value columns if needed. No backfill (fresh chain at go-live).
- Search impact: none. Check that the chain verifier and Audit::eraseValues (Audit.php:302) still work over the new layout.
- Tests:
  - Run every audited action and fail on any unclassified key at any depth.
  - Assert that no plain personal value appears in the audit row bytes.
  - Verify the chain after erasure.
- Docs: CONTRACT.md and DESIGN.md audit sections.
- Effort M. Risk: medium, because it touches the chain format. Land it before any real data.

B2. Encrypt the remaining free-text columns (V10, HIGH)
- What: add *_enc columns for:
  - lead.alt_contact_name, next_step_note, callback_said, stop_reason, lost_note (0001:180, 203, 206, 233, 239)
  - flag.resolution_note (0001:434)
- Writers to change: PeopleController.php:558-562, 676-678 and 702; Stops.php:45 (drop the plain copy; the encrypted copy already exists at Stops.php:77); Flags.php:84.
- Views decrypts these fields.
- Migration: 0011 adds the columns. `cron.php backfill` encrypts and nulls the plain values. 001x drops the plain columns later.
- Search impact: none, because none of these fields is searched in SQL.
- Tests:
  - A schema test that every free-text column is either *_enc or on an explicit plain allow-list.
  - The backfill is idempotent (run it twice and get the same result).
- Docs: CONTRACT.md field list.
- Effort S-M. Risk: low.

B3. Drop phone_gram (V13, MEDIUM)
- What:
  - Remove Crypto::digitGrams (Crypto.php:69-79) and its use in ContactIndex.php:54-67.
  - Partial phone search becomes a PHP scan over decrypted phone_enc and alt_contact_phone_enc on non-erased leads.
  - Keep phone_hmac for exact match and dedupe.
- Migration: DROP TABLE phone_gram.
- Performance: secretbox decrypt costs microseconds per row, so a few thousand leads per search is fine. Cap the results and use the session read bucket from B8.
- Tests: partial-digit search returns the same hits as before on fixtures; exact-match dedupe still works.
- Docs: DESIGN.md search section.
- Effort S. Risk: low.

B4. Keep search text out of URLs (V22, MEDIUM)
- What:
  - Change /api/search and /api/people?q= to POST with a JSON body (routes.php:110-111; endpoints.ts:63-64).
  - Stop shell.tsx:333 and router.ts:24-31 from writing q to history or the hash. Keep q in memory only.
  - The POST must go through the existing CSRF/Origin checks.
  - Search must not be stored as an idempotent reply. Check the Kernel idempotency path. UNCERTAIN whether it applies only when the header is present.
- After deploy, ask Hostinger to clear the old access logs, or let them age out.
- Tests: no "q=" in any request URL (web test); the API rejects GET with q.
- Docs: CONTRACT.md endpoints.
- Effort S. Risk: low.

B5. Sign-in and 2FA hardening (V36, V35, V41, V40, MEDIUM/LOW)
- What:
  - V36: when TOTP is on, re-auth accepts only a code (AuthController.php:136-147).
  - V35: re-auth is required before totpSetup and totpEnable in every state (MeController.php:146-198). Add recovery codes (a hashed table). Add an owner "reset 2FA" for other users. Add a CLI recovery script.
  - V41: always call Passwords::verify($pw, $user['password_hash'] ?? null) (AuthController.php:35).
  - V40: count current-password failures with LoginGuard (MeController.php:122-129).
- Migration: a recovery_code table.
- Tests:
  - A password-only re-auth is refused when TOTP is on.
  - Enrolling an authenticator needs re-auth.
  - Recovery codes are single use.
  - Response time is the same for unknown and known users (loose bound).
- Docs: README.md owner guide, DESIGN.md auth.
- Effort M. Risk: medium, because these are the same files the device-link work touches (see the coordination section).

B6. Token and owner-alert basics (V34 code part, V37 short part)
- What:
  - A password change revokes API tokens as well as sessions (MeController.php:139).
  - Every token scope gets an expiry (AdminController.php:176; ApiTokens.php:24-48).
  - Drop erase:run from the Claude token until erase exists.
  - Raise owner flags on a new token, a new user, a sign-in from a new device or IP, and token use from a new IP.
- Migration: none, or an expires_at backfill on existing tokens.
- Tests: revoke-on-password-change; expired token refused; a flag is raised on each event.
- Effort S-M. Risk: low.

B7. Erasure and single-person export (V21, HIGH compliance)
- What: replace the 'todo' at routes.php:193 with an owner-only, re-auth-gated erase. It:
  - blanks the plain columns (names and postcodes until S2)
  - sets every *_enc column to NULL
  - deletes the matching idempotency rows (and phone_gram rows if B3 has not landed yet)
  - calls Audit::eraseValues and Meta Erasure
  - sets lead.erased_at
- Add an owner-only, re-auth-gated export of one person with Cache-Control: no-store (V32).
- Tests:
  - After erase, a grep of every table for the person's values finds nothing.
  - The audit chain still verifies.
  - Export needs re-auth and is no-store.
- Docs: a manual erase procedure in DEPLOY.md as an interim; update the privacy page wording.
- Effort M. Risk: medium (many tables). Write the table list as data and test that it covers every *_enc column.

B8. Bulk-read limits (V38, plus the V37 lead-read gate)
- What:
  - A per-session read bucket on lists, detail, reveal and search, with a bulk_access flag (Kernel.php:179-186; Views.php:124 and 461; PeopleController.php:740-767).
  - A view_lead access row when background_notes is decrypted.
  - /api/v1/leads/{id} (SyncController.php:106-143) answers only while an open push_dentally or dentally_note item exists, with a daily cap.
- Tests: the bucket trips and flags; a lead read with no open item gets 403.
- Effort S-M. Risk: low to medium, because tight limits can annoy reception, so tune them on fixtures.

B9. Error text, logs and small fixes
- V14: store only error codes from a fixed list, or encrypt the free text. Places: Outbox.php:570 and 590, SyncController.php:202 and 216, SyncRunsController.php:95. Show only error counts to non-owners on /api/claude/status (routes.php:88).
- V18: the daily cron deletes storage/logs older than 60 days (Jobs.php).
- V20:
  - .user.ini: error_log=storage/logs/php-error.log and zend.exception_ignore_args=On.
  - .htaccess: add <Files "error_log"> deny.
- V24: drop the X-Forwarded-Proto condition (.htaccess:15-16).
- V25: make the session cookie a session cookie, with no Max-Age (Response.php:61-64; SessionManager setCookie).
- V26: unmount Shell while the Curtain is up, clear client state, and set inert (app.tsx:91-99).
- V27: add autocomplete="off" at details.tsx:305, 308, 350 and 355 and person.tsx:560 and 593-594.
- V17: catch CryptoError per field in Views, show "unreadable" and raise a flag.
- V19: the installer warns or fails without Argon2 (Passwords.php:17).
- V43: isLocked fails closed when secret.php exists, and /install/ is denied after install.
- V46: ignore KD_CONFIG_DIR and KD_STORAGE_DIR in production (Config.php:67-68).
- Tests: a scrub test on stored errors; cookie attributes; curtain DOM empty; installer refuses to run when secret.php exists.
- Effort S each. Risk: low. SessionManager.php, Response.php and app.tsx overlap with device-link work (see the coordination section).

----------------------------------------------
SOON AFTER GO-LIVE
----------------------------------------------

S1. Crypto v2 and token HMAC (V04, V07, V08, V09, V06, V15)
- Blob format: 0x02 || key_id || XChaCha20-Poly1305 with AAD "table.column:public_id", sodium_pad, and HKDF subkeys for enc, mac, index and meta. Model it on Meta/Secrets.php.
- Crypto::decrypt reads both 0x01 and 0x02 (Crypto.php:21 and 40). The keyring in secret.php holds a current key plus retired keys.
- `cron.php rekey` re-encrypts every row whose header is not current, recomputes the *_hmac values, rewraps meta_secret and starts a new audit chain segment. It is idempotent by header.
- V06: store HMAC(file key, token) for:
  - sessions (SessionManager.php:58, 87, 113)
  - API tokens (ApiTokens.php:103, 122)
  - invite links, link_token and handset_pairing.code_hash (0001:680)
  - the device-link table
  Add a helper, Crypto::tokenHash(). Add row MACs on user, role_permission and the security settings.
- V15: Idempotency.php:30 uses Crypto::blindIndex('idem', …).
- Migration: no schema change for blobs. Token tables: dual lookup (HMAC, then sha256) for one release, or force re-login.
- Tests:
  - Round-trip of v1 and v2.
  - AAD swap between rows fails.
  - Rekey run twice gives the same result.
  - Chain verifies across epochs.
  - A DB-only attacker cannot mint a session from a known token.
- Docs: DESIGN.md crypto section, plus a key-leak runbook in DEPLOY.md.
- Effort M-L. Risk: high, because this touches every encrypted read. Ship it behind full test coverage.

S2. Names, family names, postcodes, birth_year (V12; Hamza decides)
- **Status (6 Dec): names done** (lead and family names encrypted, 0017/0018 with the backfill, exact dedupe on `name_hmac`, search by decrypt-and-scan, sort in PHP; CONTRACT M40, `docs/NAME_ENCRYPTION.md`). **Deferred:** postcodes (`postcode_enc` + outward code) and `birth_year`.
- Columns: 0001:167-169, 178-179, 301-309; Details.php:357; SyncController.php:615.
- Changes:
  - Add name_enc and family *_enc.
  - Exact dedupe moves to an HMAC of the normalised full name (+ DOB where present). Places: Rules.php:290-291, Details.php:411-415.
  - Word-prefix search, now LIKE on name_norm (PeopleController.php:223-229), becomes a PHP scan of decrypted names; sort by name moves to PHP too.
  - Drop birth_year and derive it from dob_enc.
  - postcode_enc, plus a plain outward code for area stats.
- Backfill: the same `cron.php backfill` pattern.
- Tests: search, sort and dedupe parity on fixtures; Stats still group by outward code.
- Effort M-L. Risk: medium (slower search and many queries change).

S3. Keys hygiene (V05)
- Move keys out of secret.php into their own file, read by Config.php:76-81 (template secret.example.php, Installer.php:452).
- Show a key fingerprint in Settings.
- Keep an offline paper copy and run a restore drill.
- Encrypt the weekly dump to a sealed-box public key (DESIGN.md:2028).
- Effort S.

S4. Staff data and remaining hardening
- V16: email_enc + email_hmac, and HMAC the IPs.
- V39: lockout keyed on email+IP, a correct password plus code gets through, and a CLI unlock (LoginGuard.php:45-106).
- V42: resets last 2 hours, with a notice on use (UsersController.php:208).
- V23: HSTS max-age=63072000, then apex preload once every subdomain is on HTTPS (.htaccess:61; SecurityHeaders.php:34).
- V30: Trusted Types.
- V28: clear the clipboard after 60 seconds (kit.tsx:278).
- V29: reload on pageshow when e.persisted.
- V33: __Secure- prefix on the installer cookies.
- V31: run SSL Labs, add CAA records, confirm the CDN is off.
- Effort S each.

S5. Outside the CRM (V44)
- The Apps Script alerts (leaflet/apps-script.gs:130-135, 275-290) send a first name and a Lead Desk link only.
- After cut-over, clear the Sheet's personal columns and audit who it is shared with.
- Effort S. Google side, not Hostinger.

S6. Own hosting account (V01, V02)
- Move to a separate account or a VPS with its own login and 2FA, and sign DPAs.
- UNCERTAIN whether a second Cloud plan gets its own Unix user. A VPS is the sure option.
- Until then, B1-B9 and S1 protect only against attackers who reach the database but not the files.

----------------------------------------------
COORDINATING WITH THE DEVICE-LINK WORK
----------------------------------------------

Files both are likely to touch (edit these in sequence, never in parallel):
- api/app/src/Controllers/AuthController.php (B5)
- api/app/src/Auth/SessionManager.php (B9 V25, S1)
- api/app/src/Controllers/MeController.php (B5, B6: sign-out-everywhere and revoke)
- api/app/src/Core/Kernel.php (B8)
- api/app/routes.php (B4, B7)
- api/app/src/Core/Crypto.php (S1, and the tokenHash helper)
- api/app/migrations (number collision at 0011; reserve the numbers up front)
- 0001_schema.php handset_pairing
- api/public_html/d/index.php (link_token hashing)
- web/src/app.tsx (B9 V26)
- web/src/lib/router.ts and web/src/api/endpoints.ts (B4)
- api/tests/test_70_domain_rules.php (currently has an uncommitted change)

Recommendation: land Crypto::tokenHash() (HMAC with a file key) first, as a tiny standalone commit, so device-link stores HMAC from day one and does not need migrating later.

Device-link must also meet V47:
- single use, a TTL of minutes, bound to one user
- GET renders the page; only a POST with an Origin check uses the link; replaceState removes the token from the URL
- owners must enter their TOTP code after the link
- the session gets the __Host- cookie and the same 12 h / 30 min rules; using a link never counts as a re-auth
- any remembered-device secret lasts 30 days or less and is revoked on password change, role change, turn-off and sign-out-everywhere
- rate-limit link use, audit both creation and use, and raise an owner flag on use

Files referenced: /home/user/Dental/crm/api/app/cron.php, /home/user/Dental/crm/api/app/migrate.php, /home/user/Dental/crm/api/public_html/d/index.php, and the key-files list in the verified findings.