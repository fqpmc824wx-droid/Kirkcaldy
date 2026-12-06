# Putting the Lead Desk live (switch: Thursday 19 November, 08:00)

This guide is for Hamza and for Claude. It ends with the Lead Desk at **https://team.kirkcaldydental.co.uk**, the waiting list moved across, Claude's scheduled tasks pointing at it, and Amy signing in on Thursday at 08:00.

**Who does what**
- **Claude** sets up the hosting through the Hostinger API, after Hamza says OK (part A). About 30 minutes, plus waiting.
- **Hamza** adds **one DNS record** at Squarespace (part B, 5 minutes), then does the steps only the owner can do: locking down hPanel (C0), the installer, his 2-step code, the keys backup and Amy's one-tap sign-in link (part C, about 30 minutes). Amy, the IT person and the cousin need no password (16 Nov); Hamza's own login keeps its password because it can see and change everything. **Security review, 17 Nov (Hamza approved):** before any real patient is in the Lead Desk, Hamza turns on his own 2-step code and then **Ask every owner for the code** (C3), puts a 2-step code on his Hostinger login and removes anyone else's access to it (C0), and Claude's Hostinger key is cancelled straight after the deploy (A8).
- **Both**: the Wednesday 18:00 go/no-go, then the overnight switch (part D).

**Plan:** Monday 16 Nov Amy works on the old tracker (the prototype), as now. The Lead Desk switches on **Thu 19 Nov 08:00**. If the go/no-go fails, we fix it and switch on **Mon 23 Nov 08:00** instead.

| When | What | Who |
|---|---|---|
| Tue 17 Nov, when Hamza says OK | Part A1–A5: the website, PHP 8.3, the database, the upload | Claude |
| As soon as Claude gives the go | Part B: the one DNS record | Hamza |
| Once the address works | Part A6: free SSL | Claude |
| Tue or Wed evening | Part C: hPanel locked down (C0), installer, 2-step code and "Ask every owner for the code" (C3), keys backup; then A7: the two cron jobs, then A8: Claude's Hostinger key cancelled | Hamza, then Claude, then Hamza |
| Wed 18 Nov daytime | D1: live checks; Claude prepares its new scheduled-task prompts (not switched yet) | Claude |
| Wed 18 Nov 17:30 | D2: Amy's one-tap sign-in link, the rota, a test reception login | Hamza |
| Wed 18 Nov 18:00 | D3: the go/no-go (Practice Patient only) | Hamza + Claude |
| Wed 18 Nov 20:45 → 23:00 | D4: last texts out, the prototype frozen after its last run (21:50), export, import, counts checked | Claude |
| Wed 23:00 → Thu 06:30 | D5: Claude's scheduled tasks switch to the Lead Desk (nothing runs overnight) | Claude |
| Thu 19 Nov 06:30 / 08:00 | D6: Claude's first Lead Desk run / Amy signs in | Claude / Amy |
| Any time after the switch (Hamza's choice) | Part E: the direct Meta link (instant Facebook sign-ups, lead quality to Meta). Everything is off until then | Hamza (+ Claude for the update) |

---

## The hosting, in one paragraph

The Lead Desk goes on the **existing Hostinger Cloud Enterprise account `u780084456`** (order `200854614`), the account that already hosts kirkcaldydental.co.uk on **88.222.219.199**. It costs nothing extra: Cloud Enterprise allows more websites, PHP 8.3, MySQL databases, cron jobs and free SSL. `team.kirkcaldydental.co.uk` is set up as **its own website** (not a sub-folder of the main site), with the four folders side by side:

```
/home/u780084456/domains/team.kirkcaldydental.co.uk/
  public_html/   the only folder the internet can see (index.html, assets/, api/, d/, install/, .htaccess)
  app/           PHP code, cron.php, migrate.php
  config/        secret.php (the keys; written by the installer; 700)
  storage/       logs/ (ids only, never patient details; 700)
```

**Good to know.** Every website on one Hostinger account runs as the same server user, so a hacked site elsewhere on `u780084456` could read the Lead Desk's keys. Hamza accepted the shared account on 15 Nov ("we trust the guy"), and again on 17 Nov (own hosting declined for now). Keep every other site on the account up to date, keep the keys backup (C4) safe, and keep the hPanel login to yourself with a 2-step code (C0): **whoever can sign in to hPanel, or holds an hPanel API key, can read the keys and the whole database.**

**Logs.** `storage/logs/` holds the Lead Desk's own logs (`app-YYYY-MM-DD.log`, ids only) and PHP's error file (`php-error.log`, set by `public_html/.user.ini` and the code). The daily cron renames `php-error.log` to `php-error-YYYY-MM-DD.log` and deletes any log older than 60 days.

**A fresh install for go-live.** The audit history can't be rewritten (it is chained), so go-live always uses a **new, empty database** installed with this version (migration 0012 or later; the 17 Nov security changes). Never carry a test or practice database over to the real site.

---

## Part A. Claude, through the Hostinger API (after Hamza's OK)

Rules for Claude:
- Base `https://developers.hostinger.com`, header `Authorization: Bearer <Claude's Hostinger key>`. The key never goes in the repo, a log or a chat.
- **The key is as strong as the hPanel login.** A cron job can run any command on the account and the API reads its output back (A5, A7, "Updating later"), so whoever holds the key can read `config/secret.php` and every patient's details. So the key is **short-lived and made for one deploy**: Hamza makes it just before (expiry: the shortest Hostinger offers), and it is cancelled straight after (A8). A later update gets a new key the same way.
- **Touch only `team.kirkcaldydental.co.uk`.** Read-only calls may list the account. Never change kirkcaldydental.co.uk, its database, its cron jobs or its files.
- Write down each id the API returns (setup id, cron uids). Tell Hamza in plain words what was done.

**A0. Look first (read-only)**
1. `GET /api/hosting/v1/orders`: order `200854614` is active.
2. `GET /api/hosting/v1/websites?username=u780084456`: kirkcaldydental.co.uk is there, and `team.kirkcaldydental.co.uk` is not yet.
3. `POST /api/hosting/v1/domains/verify-ownership` `{"domain":"team.kirkcaldydental.co.uk"}`: expect `is_accessible: true` (the main domain is already on this account). If it is `false`, it returns a TXT record: Hamza adds that too (the only extra record, ever), and Claude retries after 10 minutes.

**A1. Make the website (its own folder, next to the main site's)**
1. `POST /api/hosting/v1/orders/200854614/onboardings` `{"domain":"team.kirkcaldydental.co.uk"}` (no `type`: an empty website).
2. Every 10–15 s: `GET /api/hosting/v1/onboardings?domain=team.kirkcaldydental.co.uk` until `status: completed`.
3. `GET /api/hosting/v1/websites?domain=team.kirkcaldydental.co.uk`: check `root_directory` is `/home/u780084456/domains/team.kirkcaldydental.co.uk/public_html`. Everything below uses its parent folder (`SITE=/home/u780084456/domains/team.kirkcaldydental.co.uk`).
4. Find the IP for part B (the same server as the main site: expected `88.222.219.199`). Give Hamza the go for part B.

Don't use `POST …/websites/kirkcaldydental.co.uk/subdomains`: that would put the Lead Desk inside the main site's folder.

**A2. PHP 8.3 with the four extensions**
1. `GET /api/hosting/v1/accounts/u780084456/websites/team.kirkcaldydental.co.uk/php/details`
2. `PATCH …/websites/team.kirkcaldydental.co.uk/php/version` `{"version":"8.3"}`
3. If `pdo_mysql`, `sodium`, `mbstring` or `curl` is off: `PATCH …/websites/team.kirkcaldydental.co.uk/php/extensions` `{"enable":["pdo_mysql","sodium","mbstring","curl"]}` (`curl` is only for the Meta link, part E; it is normally on already)
4. If the site has a CDN or cache switched on (`GET …/cdn/status`, `GET …/cache/status`), turn it off (`POST …/cdn/disable`, `PATCH …/cache/toggle`). The Lead Desk sets its own no-store headers.

**A3. The database and its user**
- `POST /api/hosting/v1/accounts/u780084456/databases` `{"name":"u780084456_leaddesk","user":"u780084456_leaddesk","password":"<32 random characters>","website_domain":"team.kirkcaldydental.co.uk"}`
- The password: see C1. It only ever works from the server itself (the installer accepts only `localhost`).

**A4. Upload the zip (TUS; it can only land inside `public_html`)**
1. Check `crm/dist/kd-team-upload.zip` against `kd-team-upload.zip.sha256`.
2. `POST /api/hosting/v1/files/upload-urls` `{"username":"u780084456","domain":"team.kirkcaldydental.co.uk"}` → `url`, `auth_key`, `rest_auth_key`.
3. `POST {url}/kd-team-upload.zip?override=true` with `X-Auth`, `X-Auth-Rest`, `Tus-Resumable: 1.0.0`, `Upload-Length: <bytes>`, `Upload-Offset: 0` → `201`.
4. `PATCH {url}/kd-team-upload.zip?override=true` with the same auth headers, `Content-Type: application/offset+octet-stream`, `Upload-Offset: 0` and the file → `204`, `Upload-Offset` equals the size.
5. `GET /api/hosting/v1/accounts/u780084456/domains/team.kirkcaldydental.co.uk/files`: the zip is there, with the right size.

The zip holds code only: no keys, no passwords, no patient data (`tools/package.py` refuses to build it otherwise).

**A5. Unpack it next to `public_html` (a one-off cron job)**
1. `POST /api/hosting/v1/accounts/u780084456/cron-jobs` with
   `{"time":"* * * * *","command":"cd /home/u780084456/domains/team.kirkcaldydental.co.uk && unzip -oq public_html/kd-team-upload.zip && rm -f public_html/kd-team-upload.zip public_html/default.php && chmod 700 config storage && echo KD-UNPACKED"}`
2. After 2 minutes: `GET /api/hosting/v1/accounts/u780084456/cron-jobs/{uid}/output` says `KD-UNPACKED`. Then `DELETE /api/hosting/v1/accounts/u780084456/cron-jobs/{uid}` straight away.
3. If the output says `unzip: command not found`, use the same job with PHP instead of `unzip`:
   `cd … && php -r '$z=new ZipArchive; $z->open("public_html/kd-team-upload.zip")===true && $z->extractTo(".") && print("KD-UNPACKED\n");' && rm -f public_html/kd-team-upload.zip public_html/default.php && chmod 700 config storage`
4. `GET …/domains/team.kirkcaldydental.co.uk/files`: `index.html`, `.htaccess`, `api/`, `assets/`, `install/` and no zip.

**A6. Free SSL (once Hamza's record works)**
1. Check `team.kirkcaldydental.co.uk` resolves to the IP from A1.
2. `POST /api/hosting/v1/accounts/u780084456/websites/team.kirkcaldydental.co.uk/ssl/setup`
3. Poll `GET …/websites/team.kirkcaldydental.co.uk/ssl/status` until `active` (it can take 15 minutes or more; `failed` comes with `last_error`).
4. Check `https://team.kirkcaldydental.co.uk/api/health` answers `{"ok":true,…,"installed":false}`, and `https://team.kirkcaldydental.co.uk/install/` shows ✓ on every line. Tell Hamza he can do part C. (The Lead Desk forces HTTPS itself; hPanel's redirect switch can stay as it is.)

**A7. The two permanent cron jobs (after Hamza says "installed")**
1. `POST /api/hosting/v1/accounts/u780084456/cron-jobs` `{"time":"* * * * *","command":"<PHP 8.3> /home/u780084456/domains/team.kirkcaldydental.co.uk/app/cron.php minute"}`
2. `POST …/cron-jobs` `{"time":"30 7 * * *","command":"<PHP 8.3> /home/u780084456/domains/team.kirkcaldydental.co.uk/app/cron.php daily"}`
3. `<PHP 8.3>` is `php` if that is 8.3 on this account; on Hostinger's CloudLinux servers the 8.3 binary is usually `/opt/alt/php83/usr/bin/php`. The installer's last page shows the exact path of `cron.php`.
4. After 3 minutes, `GET …/cron-jobs/{uid}/output` for the minute job is empty (no "PHP 8.2 or newer is required", no "command not found"). Later, `storage/logs/app-YYYY-MM-DD.log` has `cron_minute` lines.

**A8. Cancel Claude's Hostinger key (straight after A7)**
1. Claude tells Hamza "the deploy is done: please cancel the key". Claude makes no more Hostinger calls from then on.
2. Hamza: hPanel › profile › **API** › the token **Claude Lead Desk** › **Delete** (or **Revoke**).
3. Hamza (or his computer Claude, `PROMPT-for-computer-Claude.txt`): claude.ai/code › Settings › Environments › **Default** › Edit › Network secrets: **delete** the `developers.hostinger.com` secret, and the old `mcp.hostinger.com` one (the Lead Desk never used it). An environment secret can be used by every session in that environment.
4. For a later update (see "Updating later"), Hamza makes a new short-lived key the same way and cancels it afterwards.

---

## Part B. Hamza: the ONE DNS record at Squarespace (5 minutes)

DNS for kirkcaldydental.co.uk is at Squarespace.

1. Sign in to Squarespace › **Domains** › **kirkcaldydental.co.uk** › **DNS** › **Custom records**.
2. Press **Add record**:
   - **Host:** `team`
   - **Type:** `A`
   - **Data / IP address:** `88.222.219.199` (or the IP Claude gives you)
   - **TTL:** leave the default
3. Save. Tell Claude. It can take from 10 minutes to a few hours to work.

**Do not touch anything else:** not the MX records (your email), not the TXT record starting `v=spf1`, not `google._domainkey` or `_dmarc`, not the existing `@` and `www` records, and never the nameservers.

---

## Part C. Hamza's own steps (about 30 minutes: laptop, phone, password manager)

### C0. Lock down hPanel first (10 minutes)
1. hPanel › profile › **Account security** (or Security): turn on **two-factor authentication** for your Hostinger login, with your authenticator app. Save the backup codes on paper with the keys backup (C4).
2. hPanel › **Account sharing** (or "Access management" / "Manage access"): **remove everyone else** (the account holder who set the account up included). If the account is in someone else's name, ask Hostinger to move it into yours first, and have them remove their own access afterwards.
3. Check the list is empty again a week after go-live.

### C1. The database password (always)
In hPanel › **Websites** › **team.kirkcaldydental.co.uk** › **Databases**, press **Change password** next to `u780084456_leaddesk`, let your password manager make a long one, and save it there. **Always do this**, even though Claude set one in A3: the password Claude made has passed through Claude's container, yours never does. There is no chat fallback: if you can't sign in to hPanel, do C0 first.

### C2. Run the installer
1. Open **https://team.kirkcaldydental.co.uk/install/**. Every line at the top must have a ✓.
2. Fill in:
   - **Database:** host `localhost`, port `3306`, name `u780084456_leaddesk`, user `u780084456_leaddesk`, and the password from C1.
   - **Address:** `https://team.kirkcaldydental.co.uk`
   - **Owner login:** your first name, the email you'll sign in with, a password of 12+ characters from your password manager.
3. Press **Install**. It writes the keys file, builds the database, makes your login and adds the Practice Patient (a pretend person for training).

### C3. Your 2-step code (before any real patient is in, 17 Nov)
On 15 Nov you said the code could wait ("I just want it live for the caller"); the 17 Nov security review (which you approved) asks for it **before go-live**, because your login can see and change everything. The page shows a square code with two choices:

- **Set it up now (do this):**
  1. In your authenticator app, add an account and scan the square code.
  2. Type the 6-digit code. Press **Continue**.
  3. Write the text key under the square code on paper, for the clinic safe.
  4. The last page also shows **ten recovery codes** (12 digits each), **shown only once**. Write them on the same paper. If you lose your phone, each one signs you in once instead of the 6-digit code (type it in the code box). Never keep them in email or cloud storage.
  5. Once you are signed in (C5): **Settings › My account › 6-digit code (2FA) › Ask every owner for the code** (your code first: once your code is on, the "Check it's you" box takes the code, never the password alone). From then on no owner can sign in without a code.
- **Skip for now** still exists (the install finishes the same way), but then do Settings › My account › **Set up the code** and **Ask every owner for the code** before D3.

**Later, without any update** (Settings › My account › 6-digit code (2FA)):
- **Set up the code** turns on your own code (it asks you to check it's you first). From then on you always need it to sign in. Once it is on, the Lead Desk never skips it. It then shows ten recovery codes once, in a box: write them down before you close it.
- **Move to a new phone** (new phone, or lost the old one after signing in with a recovery code): scan the new square code. It also gives ten new recovery codes; the old ones stop working.
- **Ask every owner for the code** makes the code a must for every owner (it asks for your password first, and it is logged). An owner who has no code yet is taken to the set-up screen straight away, or the next time they sign in, so nobody is locked out. Nobody can be made an owner until they have a code.
- **Stop asking owners for it** turns that rule off again (password first, logged).

The last page says **Installed. The installer is now locked.** It also shows:
- **Claude's API token** (starts `kd_`), **shown only once.** Save it in your password manager. Give it to Claude **only through the secure credential form Claude opens** for `team.kirkcaldydental.co.uk`. Never in a chat, an email, WhatsApp or the Google Sheet. If it ever leaks: **Settings › Claude & API › Rotate**. Its permissions end after **90 days**: 14 days before, a flag says so; **Rotate** gives a new token and a new 90 days (give it to Claude the same way).
- **Changing your password turns Claude's token off too** (the website form's token is kept), so after a suspected break-in one change shuts everything. Afterwards make a new token (**Settings › Claude & API**) and give it to Claude, or Claude stops syncing.
- **Two cron lines.** Just tell Claude "installed": Claude adds them (A7).

### C4. Back up the keys file
Without `config/secret.php`, every encrypted phone number, email, date of birth and address is unreadable forever.
1. hPanel › **Websites** › **team.kirkcaldydental.co.uk** › **File Manager** › `config` › `secret.php` › **Download** (your own hPanel login, C0; nobody else downloads it).
2. Keep it **offline**: print it (or copy it to a USB stick) and keep it in a drawer or the clinic safe, with your 2-step backup codes. Delete the copy in Downloads and empty the bin.
3. Never keep it in email, Google Drive or any cloud storage, or next to database backups. If the server dies and there is no copy, every encrypted detail is gone for good.

### C5. Sign in
**https://team.kirkcaldydental.co.uk** › email and password › the 6-digit code (only if you set it up in C3) › read the house rules › **I've read these**. You land on **Overview**.

### C6. Amy's sign-in link (Wednesday 17:30, see D2)
Kept for Wednesday, because the link lasts 24 hours. Amy gets a **one-tap link**: no password, ever (your choice, 16 Nov). Your own login keeps its password because it can see and change everything; your caller, IT person and cousin need none.

**Who gets a login:** only people who need patient details for their job (calls). Someone who only looks after the hosting needs none. Anyone who needs owner settings is an Owner with a password (links are never allowed for owners). Each person gets their own link, never a shared one, and keeps patients' details confidential. Once a month, look at **Settings › Team & logins › Devices** for each person.

**Shared clinic computer:** for someone who signs in on a computer other people also use, choose **Password** instead of One-tap link. Switching someone from a one-tap link back to a password isn't in the app yet: ask Claude.

---

## Part D. The go/no-go and the switch

### D1. Wednesday daytime: Claude's live checks (read-only)
- Claude asks for `LEAD_DESK_TOKEN` through the secure credential form (host `team.kirkcaldydental.co.uk`; Bearer, or the `X-KD-Authorization` header if LiteSpeed strips `Authorization`).
- `GET /api/health` (installed, the right version and `build`: the `build` line `tools/package.py` printed for this zip); `GET /api/v1/ping` (scopes, with `import:write` until **Mon 23 Nov 12:00 UTC**: Hamza can move it in **Settings › Claude & API**, at most 14 days ahead).
- Headers (HSTS, CSP, `no-store` on `/api/`), denies (`/app/`, `/config/secret.php`, `/storage/` must not be served), the cron output and the log lines.
- `POST /api/v1/runs` then `…/finish`: Overview shows "Claude checked in".
- Claude writes its new scheduled-task prompts for the Lead Desk API (DESIGN.md §8.6), **without switching yet**:
  - upserts carry the opener times (`text_sent_at`, `first_email_sent_at`)
  - `GET /changes` from the stored `next`
  - outbox claim/complete for `push_dentally`, `dentally_note`, `send_email` and **`staff_text`** (Dentally's SMS API; complete with Dentally's SMS id, or fail with a reason code and an `error` with no names or message words in it)
  - **a `staff_text` with `previously_claimed_at`** was handed out before (a lease ran out): check Dentally's SMS log for that patient since that time first; if the same words went, complete it with that SMS id and don't send again (CONTRACT §12.2.7). A late `complete` is accepted
  - texts are never handed out after 20:45 (the 15-minute lease must end by 21:00): anything waiting then goes after 08:00
  - replies, Stop and `runs/finish`, with `audit_head` written to the sheet's log tab
  - the WhatsApp/Messenger helper (`inbox-claude`) is re-pointed or paused at the same moment
- Hamza approves the new prompts.

### D2. Wednesday 17:30: Hamza
1. **Settings › Team & logins › Add a team member**: first name `Amy`, her email, **Reception**, **How they sign in: One-tap link** › **Make sign-in link** (your password or code). WhatsApp it to Amy yourself (not email). **Don't open it yourself**: on a device where you're signed in it won't work (nothing is used up, it just says someone is signed in here), and on a device where you're not signed in it would sign that device in as Amy. On her own phone she opens it (in Safari or Chrome, not inside an app) and taps **Sign in on this device**. It stays signed in for 90 days, or until it goes 30 days unused. Her phone must lock with a passcode, fingerprint or Face ID. You get a flag saying she signed in. The link works once and lasts 24 hours, so she opens it Thursday morning.
   - **Each phone or laptop needs its own tap.** For a second device (the laptop, the clinic mobile), press **Make sign-in link** on her row once the first link has been used (a new link stops an unused older one) and send her that one.
   - **iPhone:** use it in Safari. Sign in in Safari first, then **Add to Home Screen**. If the home-screen icon shows a password form, delete the icon and use Safari (or add it again from Safari). A private window or "Clear history" signs you out.
2. **Settings › Shifts**: Amy's days and hours (and yours if you take calls). The rota decides who rings imported call-backs.
3. A **test reception login** for D3: Add a team member `Test`, email `reception-test@kirkcaldydental.co.uk` (it doesn't need to be a real mailbox), **Reception**. A one-tap link is fine: open it in a **private window** (it ends when the window closes) and tap **Sign in on this device**, then read the house rules. Keep that window open. Afterwards turn the test login off in Team & logins.

### D3. Wednesday 18:00: the go/no-go (Hamza and Claude, on the live site)
On the laptop, with the test login's private window open. **All eight must pass.** Use only the Practice Patient: there is no real person in the Lead Desk yet.

- [ ] **1. HTTPS.** `http://team.kirkcaldydental.co.uk` switches to `https://` with the padlock and no warning.
- [ ] **2. Two logins, two roles.** You see **Overview**, **Team** and **Settings › Team & logins**. The test login opens on **Today**, has no Overview or Team, and **Audit log** says "Owner only".
- [ ] **3. The lock.** You: **Today › Start practice**, leave it open. Test login: **Today › Start practice** must say **"Hamza is on this call. Wait, or ask Hamza first."**
- [ ] **4. Stop.** On the Practice Patient: **Call** rings nobody ("Practice: this would ring 07700 900000"); **They said stop › Stop everything › Phone › Next › Yes, stop all calls, WhatsApps and emails**; Call and WhatsApp are gone. Then press **Reset the Practice Patient** straight away.
- [ ] **5. The calling window.** **Settings › Calling hours**: set **Calls close** and **Last call-back** to 2 minutes from now. Save. After 3 minutes **Ring next** says **"Calls open at 08:00."** Put them back to `21:00` and `20:45`.
- [ ] **6. Send a text (nothing is sent).** On the Practice Patient's page, **Send a text**: pick **Address only**, the counter says "…/160 characters · 1 text", type an emoji and it says "Plain letters only…", take it out, **Send text**: "Practice: nothing is sent." Claude confirms its outbox claim for `staff_text` returns nothing.
- [ ] **7. Numbers and the audit log.** **Numbers** shows the four tiles. **Audit log › Verify the chain** says "Chain checked: … entries, nothing changed."
- [ ] **8. Claude.** Overview shows Claude checked in. Claude's dry-run import of a fresh prototype export (`--dry-run`) reports no errors and no NOT SENT lines (or Claude knows why).

**All eight pass: GO.** Turn the test login off (**Settings › Team & logins › Test › Turn off**). Carry on with D4.
**Any one fails: NO-GO.** Thursday runs on the old tracker. Claude fixes it, and we repeat D2–D6 on **Sunday 22 Nov** for a **Monday 23 Nov 08:00** switch. Claude's import permission lasts until Mon 23 Nov 12:00 UTC; if we need longer, Hamza moves it in Settings › Claude & API.

### D4. Wednesday evening: the cut-over (Claude; the order matters)
1. **20:45** Amy and Hamza queue no more texts in the old tracker.
2. **By 21:00** Claude's last prototype run delivers or blocks every text still queued in the prototype's outbox (texts only go 08:00–21:00). The outbox must show **no "queued"**.
3. **22:00**, after Claude's last prototype run of the day (the hourly job's 21:30 run and the 21:50 quick check), the prototype is frozen: Claude makes it read-only with the banner **"Moved to team.kirkcaldydental.co.uk from Thursday 08:00"**. None of Claude's tasks run between 21:50 and 06:30, so no sign-up is lost: the Google Sheet keeps them for Claude's first Lead Desk run.
4. Claude exports the prototype (`leads`, `activity`, `outbox`, `users`) and runs:
   ```bash
   export LEAD_DESK_TOKEN=…      # from the secure credential store, never on the command line
   python3 tools/import_from_prototype.py export.json --offline     # maps and checks here; sends nothing
   python3 tools/import_from_prototype.py export.json --dry-run     # the server checks every lead, saves nothing
   python3 tools/import_from_prototype.py export.json --report import-report.json   # the real import (safe to re-run)
   ```
   - If the tool stops with **"texts still waiting in the prototype's outbox"**, step 2 missed one. Either deliver/block it in the prototype and export again, or re-run with `--queued-texts carry` (the Lead Desk queues it and Claude sends it through Dentally after 08:00, with every check again) or `--queued-texts note` (history only, never sent).
   - The prototype's sent staff texts come across as Sent and count toward the 3-texts-per-person limit.
   - Nobody gets a message from the import. Everyone already had their opener from the sign-up form; the import records it.
   - `export.json` and the reports stay in Claude's scratch folder, **never in the repo** or anywhere else.
5. Claude checks the counts against the prototype's Numbers tab (sign-ups, people incl. family, per stage), the Stops carried over, and 3 people Hamza names (stage, next step, history, "Text: sent by the sign-up form"). Then **shreds** `export.json`, `import-report.json` and any `--out` file (`shred -u <file>`; they hold personal data) and tells Hamza it is done.

### D5. Overnight: Claude switches its scheduled tasks
Between 23:00 and 06:30 (none of its tasks run then), Claude switches the hourly job and the :05, :20 and :50 quick checks from the prototype's artifact data to the Lead Desk API, using the prompts approved in D1, and re-points or pauses the WhatsApp/Messenger helper. The old prompts are kept, for a rollback.

### D6. Thursday 19 November
- **06:30** Claude's first Lead Desk run: overnight sign-ups are upserted; Overview shows the heartbeat. Claude checks the run, the outbox and Needs you.
- **08:00** Amy opens her sign-in link on her phone or laptop and taps **Sign in on this device** (no password), reads the house rules, does the Practice Patient, then **Ring next**. For the clinic mobile, Hamza makes her a second sign-in link from her row once the first is used. Hamza is around for the first hour.
- Claude watches the first day's runs, the outbox (incl. staff texts) and the Needs you flags.

**Rollback** (if the Lead Desk breaks on Thursday): Claude puts its old prompts back and lifts the prototype's read-only banner. Anything done in the Lead Desk that day is re-entered in the prototype by hand. Then we fix it and try again for Monday 23 Nov.

---

## Part E. The direct Meta link (after go-live, when Hamza chooses; everything is off until then)

This connects Lead Desk straight to Facebook, as Hamza asked on 15 Nov ("connect my CRM directly to Facebook", and Meta's "24% lower cost per quality lead if you connect your CRM with Meta's Conversions API"). Two parts, each with its own switch, **both off** after the update:
- **Instant sign-ups:** a Facebook or Instagram form sign-up is in Lead Desk within about 2 minutes instead of waiting for Claude's run. The sign-up sheet keeps running and **still sends the welcome text and email**; Lead Desk never sends either, and nobody is added twice.
- **Share lead quality with Meta:** Lead Desk tells Meta, by Meta's own lead id, which sign-ups went on to complete their details (also: not interested, wrong number; booked, once booking opens). Never a name, number, email, date of birth or address. An outcome undone within its 10 seconds is never shared.

**Business Verification is not needed for this part** (instant sign-ups or lead quality): Phase A needs a Live app, the system user token and the Page subscribed; lead quality needs only the Events Manager token. If Meta refuses to let Lead Desk read sign-ups (E3 step 8), it wants App Review for `leads_retrieval`, which may then ask for verification [Meta's docs conflict: META_INTEGRATION R6]. Start Business Verification anyway (META_INTEGRATION §9.1): WhatsApp, Messenger and Instagram all need it later.

The full spec is `META_INTEGRATION.md` (§9 owner steps, §11 lead quality); the contract is `CONTRACT.md` §17. WhatsApp, Messenger and Instagram chats are a later phase and show as "Coming later".

**No new cron line.** The Meta jobs ride on the existing `cron.php minute` job (Hostinger's Single plan allows two cron jobs, and both are used; on bigger plans `cron.php meta` can run on its own). Updating: Claude uploads the new zip and runs `migrate.php` once (see "Updating later"): it adds migrations `0008_meta` and `0009_meta_capi`.

**Rules for every step (Hamza):** never paste a key, token or secret into a chat, an email, WhatsApp or a message to Claude: only into Lead Desk › Settings › Meta connection, which locks it away and never shows it again. Stay the only admin on the Meta app and the business portfolio. Nothing is sent to patients at any point.

### E1. Before anything (Now; META_INTEGRATION §9.1)
1. Business Settings › Security Centre: **two-factor required for everyone**; check you are the only Admin.
2. Check the Page, the ad account `1207154818311419` and the Instagram account are all in the practice's one business portfolio.
3. Tell Claude which sign-up script runs (`pollMetaLeads`, `fbsSync` or both: Waiting List sheet › Extensions › Apps Script › Triggers).

### E2. The Meta app and its system user (Now; §9.2 steps 2–7)
1. **Create the app:** developers.facebook.com › My Apps › Create app › name **"Lead Desk – Kirkcaldy Dental"** › the practice's business portfolio › use case **"Capture & manage ad leads with Marketing API"**. Settings › Basic: the gold logo icon, category "Business and pages", privacy policy `https://kirkcaldydental.co.uk/privacy.html`, data deletion `https://kirkcaldydental.co.uk/privacy.html#delete`, app domains `kirkcaldydental.co.uk` and `team.kirkcaldydental.co.uk`.
2. **Require app secret: On** (App settings › Advanced), before any token exists.
3. **The system user:** Business Settings › Users › System users › Add › name **"Lead Desk"**, role **Employee** (not Admin). Assign, Kirkcaldy only: the **Page** with **Leads**, **Ads** and **Community activity** (not Messages, not Insights); the **ad account** with **View performance** only; the **app** with Manage app.
4. **Leads access:** Business Settings › Integrations › Leads access › the Page › CRMs › Assign › tick "Lead Desk" (if there is no CRMs tab, nothing is needed).
5. **A TEST form:** Meta Business Suite › Instant forms › "TEST – Lead Desk (do not use)", same questions, sharing Restricted, **never attached to an ad**, and **in neither sign-up script** (not in `META_FORM_IDS`, not in Meta's Google Sheets connection).
6. **The two sheet scripts** (Claude prepares the exact text; H22): `meta-leads.gs` → `v27.0`, add `"Lead ID": l.id` and `"Form ID": l._form`, and the welcome-email wording fix; `fb-sheet-sync.gs` → the welcome-email wording fix. Before **21 Jan 2027** (Meta then quietly moves the old script to a newer Graph version).

### E3. Connect Lead Desk (after the update; §9.2 steps 9–14)
1. **App secret:** Meta app › Settings › Basic › App secret › Show › copy → Lead Desk › Settings › **Meta connection** › **App secret** › paste › Save (your Lead Desk password).
2. **System user token:** System users › Lead Desk › Generate new token › app "Lead Desk" › expiry: **Never**, or **60 days** if you prefer (H19; Lead Desk shows "Needs a look" and a Needs-you flag 14 days before a token ends, and you make a new one: automatic renewal isn't built) › tick `leads_retrieval`, `pages_show_list`, `pages_read_engagement`, `pages_manage_metadata`, `pages_manage_ads`, `ads_read`, `ads_management`, `business_management` › Generate. **Shown once:** paste it straight into **System user token** › Save. Don't keep a copy.
3. **App id:** type it in Settings › Meta connection › Page and forms (App Dashboard › Settings › Basic; not a secret).
4. **[Find my Page and forms]:** Lead Desk keeps only "Kirkcaldy Dental & Implant Center", its forms and the clinic's ad account (it says how many others it hid: that's fine). Mark **Waiting list form (3049644222050365): Live** and the **TEST form: Test** › **[Save]**. The Keys light turns ● Working once the token checks out.
5. **[Connect Page]** (subscribes the Page to sign-ups).
6. **The webhook:** Lead Desk › **[Make a new verify token]** › Copy (shown once). Meta: App Dashboard › Use cases › Capture leads › Customize › **Webhooks** › product **Page** › Callback URL **`https://team.kirkcaldydental.co.uk/api/meta/webhook`** › Verify token: paste › Mutual TLS: off › **Verify and save** › subscribe the field **leadgen** (v27.0). The App and webhook light shows "Meta verified it".
7. **Publish the app** (App Dashboard › Publish › Live). Webhooks and real leads only work once it is Live.
8. **One test sign-up:** developers.facebook.com/tools/lead-ads-testing › the Page › the **TEST form** › Create lead. Within a few minutes Settings › Meta connection shows "Last test sign-up … fields found: name, phone, email, postcode", and **no person is created**. Delete the test lead in the tool. If Lead Desk can't read it (a "permission" problem on the Keys or Instant sign-ups light), Meta wants App Review for `leads_retrieval` (§9.2 step 13).
9. **Instant sign-ups: On.** At the same time decide H18: switch off the sheet's "NEW LEAD … call now" texts to staff (recommended; Claude prepares the one-line change), or keep them and turn on "The sheet still texts a team member 'call now'" so Lead Desk holds the person back 20 minutes. The next real sign-up is in Lead Desk within a few minutes; Claude's run then says `updated`/`unchanged` for her sheet row (expected).

### E4. Share lead quality with Meta (the Conversions API; META_INTEGRATION §11)
1. **The privacy page first:** the staged privacy page adds to the Meta advertising sentence wording that covers **every stage Lead Desk shares** (the main session publishes it; META_INTEGRATION §11.7): "…including whether you went on to complete your details, told us you weren't interested, or the phone number we had for you was wrong. We share only Meta's own reference for the form you filled in and that step, never your name, contact details, date of birth or address." (When booking opens, add "…, or booked an appointment" before booking mode is switched on: "Booked" is only shared in booking mode.) Don't switch on before it is live.
2. **The token:** Events Manager › dataset **Kirkcaldy Dental – website** (`1640383664300956`) › Settings › **Conversions API** › **Generate access token** › copy → Lead Desk › Settings › Meta connection › **Conversions API token** › paste › Save. It checks the token can read the dataset ("Dataset Kirkcaldy Dental – website"). Shown once by Meta; Lead Desk never shows it again.
3. **Test it:** Events Manager › the dataset › **Test events** › copy the test code › Lead Desk › Test code › **[Send test event]**. A "Signed up" event (with a made-up lead id, never a real person's) shows in Test events within a minute.
4. **Share lead quality with Meta: On.** Lead Desk sends each sign-up's history once (only stages from the last 7 days: Meta refuses older ones), then each change within a minute. The lights show last sent, events waiting and the last error.
5. **Later (Meta decides when it has enough events):** Ads Manager can optimise the lead ads for conversion leads, with **Details complete** as the quality stage.

### E5. The order, in one list
1. Claude: upload the zip, `migrate.php` (0008, 0009). Every switch is off; Settings › Meta connection shows every light ○ Not set up.
2. Hamza: E1, E2 (the app, Require app secret, the system user, Leads access, the TEST form, the script changes).
3. Hamza: E3 steps 1–7 (keys, Page and forms, Connect Page, the webhook, Publish).
4. Hamza: E3 step 8 (the TEST lead): seen, and nobody created.
5. Hamza: **Instant sign-ups: On** (E3 step 9, with the H18 choice).
6. The privacy page sentence (E4 step 1).
7. Hamza: the Conversions API token and a test event (E4 steps 2–3).
8. Hamza: **Share lead quality with Meta: On** (E4 step 4).

**To stop either part at once:** switch it off in Settings › Meta connection. **If a key leaks:** Business Settings › System users › Lead Desk › Revoke tokens; reset the app secret (App Dashboard › Settings › Basic › Reset) and paste the new one; Events Manager › the dataset › Conversions API › revoke and generate a new token; to stop webhooks meanwhile, remove the app from the Page (Business Integrations) (META_INTEGRATION §7.2).

| What you see | What to do |
|---|---|
| App and webhook ■ "Not working" or a "badly signed webhook calls" flag | The app secret in Lead Desk isn't Meta's current one: paste it again (Settings › Basic › App secret) |
| Keys ▲ "Turn on Require app secret" | Meta app › App settings › Advanced › Require app secret: On |
| Keys ■ "has lost 'leads_retrieval'" (or another permission) | Make a new system user token with every box in E3 step 2 ticked, and paste it |
| Instant sign-ups ■ "Page not subscribed" | Press **Connect Page** |
| Instant sign-ups ▲ "the 5-minute check caught N sign-ups the instant link missed" | The webhook is missing some: check App Dashboard › Webhooks › Page › leadgen is subscribed and the callback URL is exactly as in E3 step 6 |
| A flag: "N Facebook sign-ups … are in Lead Desk but not in the sign-up sheet" | The sheet's welcome text and email may not have gone: check the sheet script is running |
| Lead quality ■ or a "Meta refused the Conversions API token" flag | Generate a new token in Events Manager (E4 step 2) and paste it |
| Lead quality ▲ with last error `graph:4` / `graph:17` / `graph:80001`… | Meta asked Lead Desk to slow down: it waits 15 minutes and carries on by itself, nothing to do |
| A flag: "Part of the Meta link stopped with an error (…)" | Lead Desk keeps retrying every minute and the flag clears itself once a minute runs cleanly; if it stays more than an hour, tell Claude (the log has the place, never a patient's details) |

---

## If something goes wrong

| What you see | What to do |
|---|---|
| The address doesn't open after a few hours | Check the Squarespace record: Host `team`, Type `A`, `88.222.219.199`. Nothing else needs changing |
| A padlock warning | SSL isn't ready yet. Claude checks `ssl/status` and re-runs `ssl/setup` |
| Installer: ✕ next to PHP or an extension | Claude re-does A2 (PHP 8.3, `pdo_mysql`, `sodium`, `mbstring`, `curl`) |
| Installer: ✕ "The config folder is writable" | `config` must be 700: Claude re-runs the `chmod` part of A5 |
| "Couldn't connect to the database" | Use the full names with the `u780084456_` prefix, host `localhost`, and the password from C1 |
| "This database already has a Lead Desk in it" | Claude makes a new, empty database (A3) |
| The code is refused | Your phone's clock must be set automatically. Use the newest code |
| You skipped the code and want it now | Settings › My account › **Set up the code**. To make it a must for every owner: **Ask every owner for the code** |
| A page says "Something went wrong" | Note the reference it shows. The details are in `storage/logs` (never patient details; kept 60 days) |
| A date of birth shows as missing on someone who had one, with a "saved date of birth can't be read" flag | The same as the next row. The lists keep working; take the date of birth again on their page (that replaces the unreadable one), and nothing goes to Dentally for that person until then |
| A field shows "(unreadable)" and a "can't be read" flag | A saved value no longer decrypts: the `config/secret.php` on the server is not the one this database was made with, or the row was changed outside the Lead Desk. Tell Claude; restore the right `secret.php` from your offline copy (C4) |
| The installer says "Already installed" but the install never finished | It locks as soon as `config/secret.php` exists and the database can't be read (it fails closed). Claude empties the database (A3) and deletes `config/secret.php` and `config/installed.lock` with a one-off cron job, then you run the installer again |
| Installer: "This PHP has no Argon2id" | Claude re-does A2 (PHP 8.3 with `sodium`); the installer refuses to store passwords any weaker |
| Claude's import is refused ("scope missing") | The import permission ended. **Settings › Claude & API**: move the end (at most 14 days ahead) |
| You lost Claude's token | **Settings › Claude & API › Rotate**, then give the new one to Claude through the secure form |
| Claude stopped syncing after you changed your password, or a flag says its token ends soon | Changing an owner's password turns Claude's token off, and every token permission ends after 90 days. **Settings › Claude & API › Rotate** (or make a new token), then give it to Claude through the secure form |
| You lost the phone with your 6-digit code | Sign in with one of your **recovery codes** (in the code box), then **Settings › My account › Move to a new phone**. No codes left, or never written down: ask Claude to run `<PHP 8.3> /home/u780084456/domains/team.kirkcaldydental.co.uk/app/reset-2fa.php <your email> --yes` as a one-off cron job (it removes your code and signs you out everywhere; your password stays), then sign in with your password and set the code up again. For someone else: a reception login, **Switch to one-tap link** removes their code; another owner, the same script (or the API's `reset-2fa`) |
| "The 2-step code is on, so enter the 6-digit code…" when you typed your password | Once your code is on, "Check it's you" takes the code (or a recovery code), never the password alone |
| "Lead Desk has paused for a moment" | That login opened a lot of records in a few minutes (more than 600 in 10). Wait the minutes it says. If you didn't expect it, a flag says whose session: **Team & logins › Devices › Sign out** |
| A flag about a new API token, a new login, a sign-in from a new device or connection, or Claude's token from a new connection | If it was you or Claude, press **Done**. If not: revoke the token (**Settings › Claude & API**), turn the login off, or sign the device out (**Team & logins**), then change your password |
| A phone or laptop with the Lead Desk on it is lost | For a one-tap-link person: **Settings › Team & logins › Devices** on their row › **Sign out** next to that device (or **Sign out all devices**). It stops working at once, and any sign-in link they haven't opened yet stops too, so make a fresh one for a device that still needs it. For a password login: **Sign out everywhere** on their row. Your own: **Settings › My account › Sign out other devices**, then change your password. (Or **Turn off** to end everything for that person.) |
| A flag says someone signed in that you didn't expect | Sign that device out (**Team & logins › Devices › Sign out**) and make the person a new sign-in link |
| "Link not working" / "Signed out on this device" | The link was used, ran out (24 h) or was replaced, a device sign-out cancelled it, or the device went 30 days unused or reached its 90 days. **Make sign-in link** on their row and WhatsApp the new one |
| Someone on a one-tap link should have a password instead (a shared computer) | Not in the app yet: ask Claude (it switches them to password sign-in, then you send them a set-password link) |

### Backing up and restoring (before every update, and the way back)

**Back up** (Claude, before an update; keep it until the update's checks are done):
1. **The database:** hPanel › Websites › `team.kirkcaldydental.co.uk` › Databases › phpMyAdmin › the Lead Desk database › **Export** › Quick, SQL › Export. (Or a one-off cron job: `mysqldump --defaults-extra-file=/home/u780084456/kd-backup/my.cnf --single-transaction --routines --triggers u780084456_… > /home/u780084456/kd-backup/lead-desk-YYYYMMDD-HHMM.sql`, where `my.cnf` (mode 600, outside `public_html`) holds the database user and password; then delete the job and `my.cnf`. The audit log's two triggers must be in the dump.) Note the time.
2. **The files, at the same moment:** File Manager › `domains/team.kirkcaldydental.co.uk` › select `app`, `public_html` and `storage` › **Compress** (zip) into `/home/u780084456/kd-backup/`, then download both files. **Not `config`**: `config/secret.php` holds the keys and is already backed up offline (C4); keys never sit next to a database backup.
3. Note what `/api/health` says (`version` and `build`).

**Restore** (the way back from a failed update, or a damaged database): **the database and the `storage` folder go back together, from the same backup.** The storage folder remembers the database it was made with: `storage/fields-bound-….json` (written by 0016: from then on the old, unbound format is refused) and `storage/audit-anchor-….json` (the audit log's end, kept outside the database). Left from a newer database, they make the restored one look tampered with: phones and emails "(unreadable)" with owner flags, and Settings › Audit log › Verify failing for good ("the anchored row changed" / "the log is shorter than when it was last anchored") with an `audit_broken` flag every day.
1. Turn the two cron jobs off (hPanel › Advanced › Cron Jobs) so nothing writes while you restore.
2. phpMyAdmin › the Lead Desk database › select every table › **Drop**, then **Import** the `.sql` file from the backup.
3. Files: delete `app`, `public_html` and `storage` and extract the backup zip in their place (so the files match the database: the old code with the old database). Never touch `config`.
4. Turn the cron jobs back on; check `/api/health` shows the backed-up `version` and `build`, the People list, one person page, and **Settings › Audit log › Verify** says OK.
5. Tell Claude: its sheet anchor of the audit log points past the restored end, so it starts again from the restored head.

**Only the database restored, newer files kept** (for example the update's code stays and only the data goes back): after step 2, run `<PHP 8.3> …/app/cron.php restored --yes` once as a one-off cron job. It lets the storage folder follow the restored database: the re-seal marker goes if the restored database is from before 0016 (then run `migrate.php` straight away; it re-seals the values and writes the marker again), and the audit anchor moves to the restored end, but only if the restored log checks out on its own (otherwise it changes nothing, says so, and exits 1: tell Claude). Then do steps 4 and 5. Only someone with the server can run it, never someone with just the database.

## Erasing someone, and giving someone their data (17 Nov)

**Someone asks for their data** (a subject access request: answer within one month): open their page › **Export or erase** › type `EXPORT` › say why (for example "She asked by email on 17 Nov"). Your code is asked for. The browser saves a file (`lead-desk-….json`) with everything Lead Desk holds on them and their family, decrypted: the sign-up and any older sign-up of theirs merged into it, everyone on it, the history, messages, notes on flags, details waiting to be confirmed, what Dentally said, and earlier values the log still holds (an old phone or email). **If the request is from one family member, delete the other adults' entries from the file before sending** (it covers the whole sign-up). Send it to them securely (not WhatsApp), then delete your copy. The export is logged.

**Someone asks to be removed** (answer within one month): open their page › **Export or erase** › type their name as shown. Your code is asked for. Everything personal about them **and their family on that sign-up** is removed at once, including older sign-ups merged into it, the history's words, waiting messages, and the encrypted values in the audit log (the log still checks out). Numbers stay right. It can't be undone. Lead Desk then lists what you still do **by hand** (Claude's part is not built yet):
1. **Clear the cells** of their row in the sign-up sheet (Google Sheets), or ask Claude to. **Don't delete the row**: the rows below would move up a number. Until it is cleared Claude's sync answers "erased" for that row and never brings them back.
2. Facebook or Instagram sign-ups: delete the lead in Meta Business Suite › **Leads Center**.
3. Already in Dentally: Dentally's own record-keeping rules apply (patient records are kept); add a note there if they asked.
4. Delete any WhatsApp chat or email with them on the clinic phone and mailbox, if they asked for everything to go.
5. Backups: a database backup taken before the erase still holds them until it ages out (Hostinger keeps them for a limited time). Never restore an old backup without asking Claude to erase them again.

One family member only (the rest stay): open the sign-up's page › **Export or erase** › type **that family member's first name** (their full name if two share it). Your code is asked for. Only they are removed; the main person and the rest of the family stay. (The person who signed up can't be erased on their own: that is the whole sign-up.)

The 6-month **"Not going ahead … erase or keep?"** flag: **Keep**, or **Open to erase**, which opens their page; erase there as above (it is logged as a retention erase).

## Updating later

When `tools/package.py` makes a new `kd-team-upload.zip`:
1. Claude uploads it (A4) and unpacks it over the top (A5). It never contains `secret.php`, so the keys and data stay as they are (the Meta secrets live in the database, encrypted and tied to this site's address).
2. Claude runs the database update once, as a one-off cron job: `POST …/cron-jobs` `{"time":"* * * * *","command":"<PHP 8.3> /home/u780084456/domains/team.kirkcaldydental.co.uk/app/migrate.php"}`, reads its output ("up to date" or "Done"), then deletes the job. Migrations are safe to run twice. If the output says **"Not finished yet: … is waiting"**, nothing is wrong: do what it says (below), then run `migrate.php` again. (Hamza makes a short-lived Hostinger key for the update and cancels it afterwards, as in A8.)
   - **The December update: patient names encrypted (migrations 0017 and 0018; CONTRACT M40).** The live site has real sign-ups (about 340), so this one has stages, and **it can't be undone by putting the old files back** once step 3 has run: the old code fails outright on the new database (person pages answer "Something went wrong", phones read blank). The way back is the step-1 backup, the database **and** the files (storage folder included) together, as in "Backing up and restoring". Lead Desk works normally at every step.
     1. **Back up first** (the database and the `app`, `public_html` and `storage` folders, as in "If something goes wrong › Backing up and restoring"). Keep it until step 6 is checked.
     2. Upload and unpack as above. For that minute the new code reads and writes names in the old plain columns.
     3. Run `migrate.php`. From a site on 0015 it applies **0016** (the red-team re-seal, below) and **0017** (adds the encrypted name columns, written in the same bound format) and then says **"Not finished yet: 0018_drop_plain_names is waiting … N saved names are still in plain text"** with exit code 3. That is expected. From now on every name saved is encrypted; the older ones are still read from the plain columns. **Make sure no old copy of Lead Desk is still running from here on** (the whole zip unpacked, nothing put back, PHP restarted if Hostinger's opcache is in doubt): a name changed by old code after this point is not lost, but the backfill stops and asks (step 4).
     4. Run `<PHP 8.3> …/app/cron.php backfill` once (a one-off cron job like migrate.php). It encrypts the names 500 at a time, checks each one decrypts back to exactly the same name before the plain copy is cleared (a batch with any difference is rolled back untouched), clears the plain copies of erased people without encrypting them, and prints "Encrypted … names … Still in plain text: 0. Now run php app/migrate.php again." If it says some names **differ from the encrypted one** (an older Lead Desk changed them after step 3), each of those sign-ups has an owner flag and the screens show the newer name: check them, then run `<PHP 8.3> …/app/cron.php backfill --adopt-plain-names` to keep the names the screens show (or edit a name in Lead Desk), and then step 5. Otherwise, if it prints a number above 0, run it again; if it fails ("backfill failed: …"), nothing is half-done: stop and tell Claude. It never prints or logs a name.
     5. Run `migrate.php` again: **0018** deletes the old plain name columns (exit 0), and the migrations behind it run too (**0020–0024**, the redesign: family relationship and phone, the family scripts, the staff-only "also a patient at" line; 0024 only tidies a column a test build had). Until then the redesign's family fields answer "Lead Desk is updating" and everything else works. It refuses (exit 3, "N sign-ups have no encrypted name") if any live sign-up has no encrypted name: then **do not go on**; tell Claude.
     6. Check: `/api/health` shows `"version":"1.1.0"` and the `build` that `tools/package.py` printed for this zip (anything else: an old or half-unpacked copy is answering; unpack the zip again); the People list shows names; searching a first name and the first 2–3 letters of the surname ("Sarah Mur") finds a known person; Sort A–Z; open one person page; Settings › Audit log opens. In phpMyAdmin, `SELECT COUNT(*) FROM lead WHERE erased_at IS NULL AND name_enc IS NULL` gives 0, and `SHOW COLUMNS FROM lead LIKE 'name'` gives nothing.
     On a fresh install there is nothing to wait for (0018 drops the plain columns straight away).
   - **The 17 Nov update (security hardening, migration 0012):** the audit log stops keeping reasons, IP addresses and browsers in plain columns, and Dentally's and Claude's error text is stored encrypted. Run `migrate.php` straight after unpacking; until then the old layout is used for that minute. On a site with real data, older audit rows keep their old layout (they still verify); the go-live site is a fresh install (see "A fresh install for go-live").
   - **The 17 Nov update, stage 2 (migrations 0013 and 0014):** the short notes staff type (next step, call-back, Stop, Not going ahead, the other contact's name, a flag's note) are stored only encrypted, the phone-fragment search index is deleted, and search text is sent in the page's body instead of the address. Run `migrate.php` straight after unpacking: 0013 adds the encrypted columns and deletes the index. On a site that already has notes, 0014 then says it is **waiting** ("N saved notes are still in plain text", exit code 3). Run `<PHP 8.3> …/app/cron.php backfill` once (a one-off cron job like migrate.php; it encrypts them, prints "Still in plain text: 0" and is safe to run twice), then `migrate.php` again: 0014 deletes the old plain columns. On a fresh install (go-live) there is nothing to wait for. Lead Desk works normally at every step. After the deploy, the old web-server access logs (which held search text) age out; Hamza can ask Hostinger support to clear them sooner.
   - **The 17 Nov update, stage 3 (migration 0015):** recovery codes, owner alerts, token ends, erasure and the read limits. Run `migrate.php` straight after unpacking; for that minute, the new alerts are only logged and recovery codes can't be made yet. Nothing to back-fill: an older token whose permissions had no end now ends 90 days after it was made (a flag warns 14 days before). After the update, **owners re-auth with their code, never the password alone**, and Claude's token loses `erase:run` (not used yet).
   - **The 16 Nov update (no-password links, migration 0011):** run `migrate.php` straight after unpacking. Until it has run, making or using a one-tap link says "Lead Desk is updating. Try again in a minute."; password sign-in and everything else are unaffected.
   - **The 6 Dec update (red-team fixes, migration 0016):** run `migrate.php` straight after unpacking. 0016 re-seals the personal encrypted values so each is bound to its own record (it writes a small marker file in the storage folder; the folder must stay writable, as it already is for the logs). Until it has run, Lead Desk reads both formats. The same update keeps an outside copy of the audit log's end in the storage folder (`audit-anchor-….json`): keep it with the files when moving the site, and restore it **from the same backup as the database** (see "Backing up and restoring"; after a database-only restore run `cron.php restored --yes`); if it goes missing, the next daily check makes a new one and tells Hamza.
3. Check `/api/health` shows the new `build` (printed by `tools/package.py`, also in `app/BUILD` inside the zip). Staff may need to reload the page once. (By hand instead: hPanel File Manager, upload and extract next to `public_html`, then the same one-off cron job.)

## Database user and slow clients (6 Dec, red-team R9–R12)

- **Database user.** Hostinger gives the database user every right on its own database, including DROP, ALTER and TRIGGER. Lead Desk does not rely on that user being unable to change the audit table: the audit chain is keyed (a database-only attacker can't forge rows), its end is anchored outside the database (the storage-folder file, and the anchor Claude writes to the sheet), the stored anchor is signed, and the daily check flags the owner if the two append-only triggers disappear. Where a host lets you, run the site with a user that has only SELECT, INSERT, UPDATE and DELETE, and use a second, full user only for `migrate.php`.
- **Slow clients.** LiteSpeed (production) closes connections that send their request too slowly (its connection and keep-alive timeouts and per-IP connection limits in hPanel's defaults). On a plain Apache server, load `mod_reqtimeout` and set `RequestReadTimeout header=20-40,MinRate=500 body=20,MinRate=500`, `Timeout 30`, `KeepAliveTimeout 5` and a bounded `MaxRequestWorkers`, as `api/tests/apache_check.php` and `tools/verify_upload_zip.py` do.
- **Busy, not broken.** Every audited write takes one row lock (the chain is strictly ordered). Lead Desk waits at most `db.lock_wait_seconds` (default 8) for it and then answers `503 busy` with `Retry-After: 5`, so one stuck write slows the others for seconds, not minutes, and never shows as a 500.
