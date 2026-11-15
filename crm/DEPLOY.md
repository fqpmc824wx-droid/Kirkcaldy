# Putting the Lead Desk live (Sunday 15 November)

This guide is for you, Hamza. It takes about an hour of clicking, plus waiting for the internet to catch up.
You end with the Lead Desk at **https://team.kirkcaldydental.co.uk**, Amy's invite link ready, and the 18:00 go/no-go done.

Follow the steps in order. Tick each one as you go. The menu names in hPanel can differ a little from the words here.

## What you need

- The file **kd-team-upload.zip** (from `crm/dist/`). Keep its name as it is.
- Your hPanel login (Hostinger).
- Your Google Admin login (admin.google.com).
- Your phone, with an authenticator app (Google Authenticator or Microsoft Authenticator).
- Your password manager.
- Amy's email address (she signs in with it; nothing is sent to it).

## A rough timetable

| When | What |
|---|---|
| Sunday morning | Steps 1–6. The DNS record (step 2) can take an hour or more to work, so do it early |
| Once the address works | Steps 7–13 |
| 17:00 | Claude imports the waiting list (step 14) |
| 18:00 | The go/no-go check (step 15) |

---

## Part 1: The website in hPanel

### Step 1. Add the site

1. Log in to hPanel.
2. Go to **Websites** and press **Add website**.
3. Choose an **empty website** (it may say "Empty PHP/HTML website" or "Skip, create an empty website"). Don't pick WordPress or the website builder.
4. Choose **Use an existing domain**. Type `team.kirkcaldydental.co.uk`.
5. Finish. hPanel makes a folder called `domains/team.kirkcaldydental.co.uk/public_html`.

**Don't use Domains › Subdomains for this.** That puts the folder inside your main website's folder. The Lead Desk keeps its code and keys *next to* `public_html`, where nobody on the internet can reach them.

### Step 2. Add the ONE DNS record in Google Admin

First, find the site's IP address in hPanel:

1. **Websites** › **team.kirkcaldydental.co.uk** › **Dashboard**.
2. Look for **IP address** (in the website or plan details). It looks like `185.123.45.67`.
3. hPanel may show a box about "pointing your domain". If it offers **nameservers**, ignore that. You only want the IP address.

Then add the record:

1. Go to **admin.google.com** and sign in.
2. Open **Menu ☰** › **Account** › **Domains** › **Manage domains**.
3. Next to **kirkcaldydental.co.uk**, open the DNS settings. (It may send you to Squarespace Domains. That's fine: go to **DNS** › **Custom records**.)
4. Press **Add record** and fill in:
   - **Host name:** `team`
   - **Type:** `A`
   - **TTL:** leave the default (1 hour is fine)
   - **Data / IP address:** the IP from hPanel
5. Save.

**Do not touch anything else.**
- Don't change or delete the **MX** records. They carry your Google email.
- Don't change the **TXT** record that starts `v=spf1`, or any `google._domainkey` or `_dmarc` record.
- Don't change the **nameservers**, even if hPanel suggests it. That would break your email.
- Hostinger may mention an AAAA record or a `www` record. You don't need them.

It can take from 10 minutes to a few hours to work. Carry on with steps 3 to 6 meanwhile.

### Step 3. Choose PHP 8.3

1. **Websites** › **team.kirkcaldydental.co.uk** › **Advanced** › **PHP Configuration**.
2. Pick **PHP 8.3** (8.2 also works). Save.
3. Open the **PHP extensions** tab. Make sure these are ticked: `pdo_mysql`, `sodium`, `mbstring`. Save if you changed anything.

If hPanel offers a **CDN** for this site, leave it off.

### Step 4. Make the database

1. **Websites** › **team.kirkcaldydental.co.uk** › **Databases** › **Management**.
2. Create a new MySQL database:
   - **Database name:** `leaddesk`
   - **Username:** `leaddesk`
   - **Password:** let your password manager make a long one.
3. hPanel adds a prefix, so the real names look like `u123456789_leaddesk`. Write down the **full** database name, the **full** username and the password in your password manager.
4. The database host is `localhost`.

Use a new, empty database. Never reuse another site's database.

### Step 5. Upload and extract the zip

1. **Websites** › **team.kirkcaldydental.co.uk** › **Files** › **File Manager**.
2. You probably start inside `public_html`. Go **up one folder**, to `domains/team.kirkcaldydental.co.uk`. You should see `public_html` there.
3. If `public_html` has a file called `default.php` (Hostinger's placeholder page), delete it.
4. Upload **kd-team-upload.zip** into `domains/team.kirkcaldydental.co.uk` (next to `public_html`, **not** inside it).
5. Right-click the zip › **Extract**. Extract into the current folder. If it asks to overwrite, say yes.
6. You should now see four folders side by side: **app**, **config**, **public_html**, **storage**.
   - If you see one folder called `kd-team-upload` instead, open it, select the four folders and move them up one level.
7. Delete the zip.
8. Right-click **config** › **Permissions**: set it to **700** (only the owner can read, write and open it). Do the same for **storage**. They may already be 700.

The zip holds no passwords or keys, and no patient data. Some files start with a dot (like `.htaccess`). File Manager may hide them. They are there, and they matter.

### Step 6. Check the folders (the "document root")

The document root is the one folder the internet can see. For this site it must be:

`domains/team.kirkcaldydental.co.uk/public_html`

Hostinger set this in step 1, so there is nothing to change. Just check:
- `public_html` contains `index.html`, and folders `api`, `assets`, `install`.
- `app`, `config` and `storage` sit **next to** `public_html`, never inside it.

If hPanel shows a "document root" or "custom folder" box for this site, leave it as `public_html`.

### Step 7. Turn on SSL (the padlock)

Do this once the DNS record works (typing `team.kirkcaldydental.co.uk` in a browser reaches Hostinger, even with a warning).

1. **Websites** › **team.kirkcaldydental.co.uk** › **Security** › **SSL**.
2. Install the free SSL for `team.kirkcaldydental.co.uk`. It can take up to 15 minutes, sometimes longer.
3. You don't need hPanel's "Force HTTPS" switch. The Lead Desk does that itself.

Check: open **https://team.kirkcaldydental.co.uk**. You should see the sign-in page with a padlock and no warning.

---

## Part 2: Setting up the Lead Desk

### Step 8. Run the installer

1. Open **https://team.kirkcaldydental.co.uk/install/**.
2. At the top, every line should have a ✓. If one has a ✕, fix it first (see "If something goes wrong" below).
3. Fill in:
   - **Database:** host `localhost`, port `3306`, then the **full** database name, the **full** username and the password from step 4.
   - **Address:** `https://team.kirkcaldydental.co.uk`
   - **The owner login:** your first name, the email you'll sign in with, and a password of at least 12 characters (from your password manager).
4. Press **Install**.

It writes the keys file (`config/secret.php`), builds the database and makes your login. It also adds the Practice Patient, a pretend person for training.

### Step 9. Set up your 2-step code (owner 2FA)

The installer goes straight on to this. It is required for the owner.

1. Open your authenticator app. Add an account. Scan the square code on the screen.
2. Type the 6-digit code from the app. Press **Continue**.
3. **Back-up:** under the square code there is a text key. Write it on paper and keep it in the clinic safe. If you lose your phone, that key is the only way to get your code back.

The last page says **Installed. The installer is now locked.** It also shows two things you need:

- **Claude's API token** (starts `kd_`). **It is shown only once.**
  - Save it in your password manager now.
  - Give it to Claude as the secret named `LEAD_DESK_TOKEN`. Don't paste it into a chat, an email, WhatsApp or the Google Sheet.
  - If it ever leaks, make a new one in **Settings › Claude & API**.
- **Two cron lines.** Copy them for step 11. They show your real server path.

Opening `/install/` again now says "Already installed". That's right.

### Step 10. Back up the keys file

Without this file, every encrypted phone number, email, date of birth and address is unreadable forever.

1. File Manager › `config` › `secret.php` › **Download**.
2. Put it in your password manager (as a file or secure note).
3. Delete the copy from your computer's Downloads folder.

Never put it in Google Drive next to other backups, and never email it.

### Step 11. Add the two cron jobs

These run the reminders, lock clean-up, Finish these, the Claude check-in alarm and the nightly audit check.

1. **Websites** › **team.kirkcaldydental.co.uk** › **Advanced** › **Cron Jobs**.
2. Make the first job:
   - Type: **Custom**.
   - Command: the first line from the installer's last page, without the stars. It looks like
     `php /home/u123456789/domains/team.kirkcaldydental.co.uk/app/cron.php minute`
   - When: **every minute** (all five boxes `*`).
   - Save.
3. Make the second job:
   - Type: **Custom**.
   - Command: the same, but ending in `daily`:
     `php /home/u123456789/domains/team.kirkcaldydental.co.uk/app/cron.php daily`
   - When: minute `30`, hour `7`, the other three `*`.
   - Save.

Check after 3 minutes:
- Press **View output** next to the first job. It should be empty.
- In File Manager, open `storage/logs`. There should be a file like `app-2026-11-15.log` with lines that say `cron_minute`.
- If the output says "PHP 8.2 or newer is required" or "command not found", ask Hostinger's chat: "What is the full path to PHP 8.3 for cron jobs?" Put that path in place of `php` at the start of both commands.

### Step 12. Sign in for the first time

1. Open **https://team.kirkcaldydental.co.uk**.
2. Type your email and password. Then the 6-digit code from your app.
3. Read the house-rules card. Press **I've read these**.

You land on **Overview**.

### Step 13. Invite Amy and enter the rota

Do this **before Claude imports** (step 14). The rota decides who rings the imported call-backs.

1. **Settings** › **Team & logins** › **Add a team member**.
2. First name `Amy`, her email, Role **Reception**. Press **Make invite link**.
3. It may ask for your password or code again. That's normal.
4. The link appears. Press **Copy**. Send it to Amy yourself on WhatsApp.
   - It works once. It runs out after 24 hours. She opens it Monday at 08:50, so make it on Sunday.
   - If it runs out, come back here and press **Make invite link** again.
   - The tool never emails or texts the link.
5. **Settings** › **Shifts** › Amy › **Change**. Enter her days and hours. Save. Add your own if you take calls.

Also make a **test reception login** for the go/no-go (step 15):
- **Add a team member**, first name `Test`, email `reception-test@kirkcaldydental.co.uk` (it doesn't need to be a real mailbox), Role **Reception**.
- Copy its link. Open it in a **private window** on the laptop. Set a password. Read the house rules.
- Keep that private window open.

### Step 14. Claude imports the waiting list (about 17:00)

Ask Claude to move the waiting list across. Claude:
1. exports the current tracker (people, notes and call history),
2. runs `tools/import_from_prototype.py` as a **dry run** first (nothing is saved),
3. then runs it for real, and
4. tells you the counts: created, skipped, warnings, and any "NOT SENT" lines.

Nobody gets a message from this. Everyone in the tracker already had their first text and email from the sign-up form ("she already got the opener"). The import records that, so the Lead Desk never sends them a first text or email again. It cannot send texts at all.

Claude's import permission stops working on Monday at 12:00. A second run is safe: people already imported are skipped.

---

## Part 3: The 18:00 go/no-go

Do this on the live site, on the laptop, with the test login's private window open.
**All seven must pass.** Never test Stop or calls on a real person: use the Practice Patient.

- [ ] **1. HTTPS works.**
  Type `http://team.kirkcaldydental.co.uk` (no "s"). It must switch to `https://` and show the padlock, with no warning.

- [ ] **2. Two logins work, with roles.**
  - Your window: you signed in with password and code, and you see **Overview**, **Team** and **Settings › Team & logins**.
  - The test login's window: it opens on **Today**. There is no Overview or Team in the menu. **Audit log** says "Owner only". Settings only shows its own account.

- [ ] **3. The lock works.**
  - Your window: **Today** › **Start practice**. Leave the Practice Patient open.
  - The test login's window: **Today** › **Start practice**. It must say **"Hamza is on this call. Wait, or ask Hamza first."**

- [ ] **4. Stop works.**
  In your window, on the Practice Patient:
  1. Press **Call**. It rings nobody ("Practice: this would ring 07700 900000").
  2. Press **They said stop**. Choose **Stop everything** and **Phone**. Press **Next**.
  3. Press **Yes, stop all calls, WhatsApps and emails**.
  4. You see **"Practice done"** and **"Stop is on · no more contact"**. Call and WhatsApp are gone.
  5. Now press **Reset the Practice Patient**, straight away. It only appears on this screen, and Amy needs the Practice Patient on Monday at 08:55.

- [ ] **5. The calling window is enforced.**
  1. **Settings** › **Calling hours**.
  2. Set **Calls close** to 2 minutes from now (for example `18:12` at 18:10). Set **Last call-back that can be booked** to the same time. Press **Save**.
  3. Wait 3 minutes. Open **Ring next**. It must say **"Calls open at 08:00."**
  4. Put it back: **Calls close** `21:00`, **Last call-back** `20:45`. Press **Save**.
  (Before you narrow it, Ring next says "No follow-ups on Sundays". That's right too.)

- [ ] **6. The audit log is written.**
  **Audit log** (left menu, under SYSTEM). You should see rows for the install, your sign-ins, the invite links, the lock, the Stop and the reset, the calling-hours changes and Claude's import. Press **Verify the chain**: it must say **"Chain checked: … entries, nothing changed."**

- [ ] **7. Claude has imported the ~85 sign-ups (about 110 people) with their history.**
  - **People**: the line under the list says about **85 sign-ups · 110 people including family**.
  - Claude's import summary has no errors and no "NOT SENT" lines (or you know why).
  - Open 3 people you know. Their stage, next step and history match the old tracker. The text line says **"Text: used …"** and "Claude will" shows no first text or email.
  - Overview shows that Claude has checked in.

**All seven pass: GO.**
- Turn the test login off: **Settings › Team & logins** › Test › **Turn off**.
- Make sure Amy has her invite link.
- Monday: the old tracker goes read-only at 08:00, and Claude switches to the Lead Desk at the same moment.

**Any one fails: NO-GO.**
- Monday runs on the old tracker, with the two script lines fixed (DESIGN.md §12.3).
- Tell Claude to stay on the old tracker.
- We fix it and switch on Tuesday night.

---

## If something goes wrong

| What you see | What to do |
|---|---|
| The address doesn't open after a few hours | Check the record in Google Admin: Host `team`, Type `A`, the IP from hPanel. Nothing else needs changing |
| A padlock warning | SSL isn't ready yet. Wait 15 minutes, or press Install again in **Security › SSL** |
| Installer: ✕ next to PHP or an extension | Step 3: PHP 8.3, with `pdo_mysql`, `sodium` and `mbstring` ticked |
| Installer: ✕ "The config folder is writable" | File Manager › `config` › Permissions › 700 |
| "Couldn't connect to the database" | Use the **full** names with the `u…_` prefix, and host `localhost` |
| "This database already has a Lead Desk in it" | Make a new, empty database (step 4) and use that |
| "The form expired" | Reload the page and fill it in again |
| The code is refused | Check your phone's clock is set automatically. Use the newest code |
| A page says "Something went wrong" | Note the reference it shows. The details are in `storage/logs` (they never contain patient details) |
| You lost Claude's token | **Settings › Claude & API**: make a new one and give it to Claude |

## Updating later

When you get a new **kd-team-upload.zip**:
1. Upload it to `domains/team.kirkcaldydental.co.uk` and extract it over the top, saying yes to overwrite. It never contains `secret.php`, so your keys and data are safe.
2. Run the database update once: add a cron job (Type Custom, every minute) with the command
   `php /home/u123456789/domains/team.kirkcaldydental.co.uk/app/migrate.php`
   Wait 2 minutes. **View output** should say "up to date" or "Done". Then delete that cron job.
3. Sign in and check it works. Staff may need to reload the page once.
