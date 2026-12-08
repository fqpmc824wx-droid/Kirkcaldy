# Lead Desk × Meta: the direct link (build spec)

**Status:** draft for build, 14 Nov 2026, revised after the security, rules and feasibility review (see the **Review log** at the end). **15 Nov: Phase 0, Phase A and §11 "Share lead quality with Meta" are built and tested** (see **§12 Build status** for what was built differently or left out); Phases B and C (chats) are not. Their routes, shapes, enums and problem codes are in `CONTRACT.md` **§17 Meta link**, which wins where the two differ. Where this file and `CONTRACT.md`/`DESIGN.md` disagree, those two win.

**Graph API version:** `v27.0` everywhere (released 4 Nov 2026; end date not yet published). It is pinned in config, never left unversioned. A Meta app created now cannot call anything older. Base URL: `https://graph.facebook.com/v27.0/`.

**Meta assets:** Facebook Page "Kirkcaldy Dental & Implant Center" (the Page id is read from the token at set-up, never typed), Instant Form `3049644222050365`, ad account `act_1207154818311419`, the clinic's WhatsApp Business number, and the Instagram professional account linked to the Page (check that it is linked; see §10). Lead Desk stores and shows **only these assets**; anything else the token can see is dropped (§3.3, 17.24).

**Safety in one paragraph.** Nothing replies by itself: not Lead Desk, and not Meta's own automations either (greeting, away and instant replies and Business AI are switched off in §9.1). Every outgoing message is a staff click, re-checked on the server against the house rules, the Stop flags (on every sign-up that shares the number), Not going ahead, already registered, the 08:00–21:00 window, Meta's 24-hour window and the one-message-a-day limit (L8), which now also holds for Claude's emails and the `wa.me` route. Two switches must both be on before anything leaves the server: `meta.send_live` in `config/secret.php`, which only hPanel can change, and the owner's **Send from the app** switch. Off production the send guard refuses every send whatever the switches say, and until Hamza signs off the owner acceptance (§9.6) production sends only to his own number. Tests use a fake Graph server and can't reach Meta. Lead-form sign-ups are only read in: the sign-up sheet's script still sends the opener, so no sign-up gets a second first email or text.

---

## Contents
0. [Summary](#0-summary)
1. [Overview and phased plan](#1-overview-and-phased-plan)
2. [Data model](#2-data-model)
3. [Endpoints](#3-endpoints)
4. [Cron jobs](#4-cron-jobs-hostinger)
5. [Send rules](#5-send-rules-enforced-on-every-outgoing-message)
6. [Screens](#6-screens)
7. [Security and privacy](#7-security-and-privacy)
8. [Test plan](#8-test-plan-fakes-only)
9. [Owner set-up steps](#9-owner-set-up-steps-plain-english)
10. [Risks, unknowns and decisions for Hamza](#10-risks-unknowns-and-decisions-for-hamza)
11. [Share lead quality with Meta (Conversions API)](#11-share-lead-quality-with-meta-conversions-api)
12. [Build status (15 Nov)](#12-build-status-15-nov)
- [Appendix A: Graph calls the server makes](#appendix-a-every-graph-call-the-server-makes)
- [Appendix B: webhook payloads and how each is handled](#appendix-b-webhook-payloads-and-how-each-is-handled)
- [Appendix C: lead-form field mapping](#appendix-c-lead-form-field-mapping)
- [Appendix D: Meta error codes and what the app does](#appendix-d-meta-error-codes-and-what-the-app-does)
- [Appendix E: files to add or change](#appendix-e-files-to-add-or-change-and-contractdesign-edits)
- [Review log](#review-log)

---

## 0. Summary

| Phase | What Hamza gets | Depends on Meta | Build effort |
|---|---|---|---|
| **0 Foundations** | Nothing visible. The Graph client, secrets store, webhook endpoint, event queue, the Meta jobs inside the existing `minute` cron and Settings › Meta connection | Nothing | ~2 days |
| **A Instant sign-ups** | A Facebook or Instagram form sign-up is in Lead Desk **usually within 2 minutes**, not 15. There's a 5-minute safety poll. Nobody is duplicated and no second opener goes | Published (Live) app, system-user token, Page subscribed. App Review only if Meta refuses the lead read (§10, R6) | ~3 days |
| **B WhatsApp in the app** | WhatsApp chats in Messages › Chats. Replies sent from the app, or from the phone app as now (they show up as "Sent from the clinic phone") | **Coexistence**, which needs Tech Provider status (Business Verification + App Review) **or** a WhatsApp partner (BSP). Weeks, not days. A `connect.kirkcaldydental.co.uk` subdomain for the one-off connect page | ~7 days |
| **C Messenger + Instagram** | Facebook Messenger and Instagram DMs in the same Chats tab | App Review (Advanced Access for `pages_messaging`, `instagram_manage_messages`) + Business Verification | ~3.5 days |
| **Lead quality (§11)** | Meta learns which form sign-ups went on to complete their details, so the ads find more people like them ("conversion leads") | A Conversions API token from Events Manager for dataset 1640383664300956. Nothing else | Built with Phase A |

**Decisions Hamza must make** (details in §10.2). Before Phase A: whether the sheet's "call now" texts to staff stop when instant sign-ups go on (H18); the token expiry (H19); the replacement wording for the two sheet scripts (H22). Before Phase B: which WhatsApp route (H1); whether to amend "one message per person per day" for live chats (H4) and whether the owner may ever override it (H20); what "already registered" means (H5); whether app-sent WhatsApps are wanted at all (H6), and whether any paid WhatsApps are allowed beyond the free 1,000 a month (H21); and whether to import any chat history (H8, recommended: no).

---

## 1. Overview and phased plan

### 1.1 Today and after

| | Today | After Phase A | After Phase B/C |
|---|---|---|---|
| Lead-form sign-up | Meta → Google Sheet (`leads/meta-leads.gs` polls every minute **or** `leaflet/fb-sheet-sync.gs` every 5 min) → the sheet script texts and emails her → Claude copies her into Dentally and Lead Desk about every 15 min | Meta → **webhook → Lead Desk, usually within 2 min**. The sheet path keeps running and still sends the opener (with the wording fixes in §9.2). Claude's upsert now matches her (`unchanged`/`updated`) | Same |
| WhatsApp | Answered on the clinic phone. `wa.me` links from Lead Desk, then "Sent?" | Same | Chats appear in Lead Desk. Staff reply from the app (approved quick replies or own words, checked) **or** from the phone, as now. Phone replies show in the app |
| Messenger / Instagram DMs | Answered in Meta Business Suite or the phone apps | Same | In Lead Desk too. Replies from Business Suite show in the app |

### 1.2 Shape

```
                 Meta (graph.facebook.com v27.0)
   webhooks │  ▲ Graph calls (cURL, one client file, host allow-list)
            ▼  │
┌──────────────────── team.kirkcaldydental.co.uk (Hostinger) ─────────────────────┐
│ POST /api/meta/webhook[/wa] ─► size + signature ─► known asset? fresh? ─►       │
│        meta_event (ids hashed, payload encrypted)  200 "EVENT_RECEIVED" < 1 s    │
│ cron.php minute ─► core Jobs::minute() ─► then Meta\Jobs::minute() (own lock):   │
│        drain meta_event ──► Leadgen ──► Signups::upsert                          │
│                       └──► Chats (threads, messages, STOP)                       │
│        LeadPoll every 5 min (GET /{form}/leads) ──► same dedupe                  │
│        Health hourly (tokens, subscriptions, number status) ──► lights, flags    │
│ Staff (session) ──► /api/chats/... ──► ChatSend (gate §5) ──► SendGuard ──► Graph │
└──────────────────────────────────────────────────────────────────────────────────┘
   connect.kirkcaldydental.co.uk: static Embedded Signup page, no Lead Desk cookie (§3.3)
   Claude (cloud, ~15 min): unchanged. Upserts sheet rows by meta_lead_id; never gets Meta tokens.
```

### 1.3 Principles (they amend DESIGN §8.1)

1. **The server now talks to Meta itself.** DESIGN §8.1 says "the tool decides, Claude delivers". That still holds for email, texts and Dentally. Meta is the exception, for two reasons. A webhook only carries ids, so the server must call Graph to read the lead. And a chat reply that waits up to 15 minutes for Claude's run can miss Meta's 24-hour window and reads badly to the patient. To keep the exception contained:
   - only `app/src/Meta/Transport/CurlTransport.php` may open a connection;
   - only `KD\Meta\Graph` may build Graph URLs (it never follows a URL Meta hands back, such as `paging.next`);
   - only `KD\Meta\ChatSend` may call a send endpoint (`send()` and the staff-button `markRead()`), and only from a staff request.

   Tests enforce all three (§8.3).
2. **Claude never holds Meta tokens.** It keeps its sheet → Dentally → Lead Desk job as the backstop for sign-ups.
3. **Nothing replies by itself.** No cron job, webhook handler or rule calls a send endpoint. This covers read receipts and typing indicators: off by default, and if Hamza turns receipts on (H9) they go only from a staff button. It also covers **Meta's own automations**: the WhatsApp Business app's greeting and away messages, Business Suite instant replies, away messages and FAQs, and Business AI are switched off (§9.1), and a health check spots them if they come back (§5.5). The one-message-a-day limit (L8) is enforced everywhere Lead Desk sends or prepares a send: chats, `wa.me`, email links and Claude's outbox (§5.3).
4. **Ingest is idempotent and replay-safe.** Meta retries for up to 36 hours (Pages) or 7 days (WhatsApp) and batches events, so every event has a UNIQUE dedupe key, and every message has a UNIQUE `(channel, external_id_hmac)`. Items older than 8 days are ignored (§3.1.2). A duplicate inbound is a complete no-op. Webhooks may only **lower** an asset's status; only a Graph check raises it again.
5. **Only known assets.** A correctly signed event for a Page, Instagram account, WABA, phone number or form that Lead Desk doesn't know is ignored without its payload (§3.1.2 step 6). Strangers' chats and other businesses' leads never appear.
6. **No personal data in clear outside the encrypted columns.** Webhook bodies are stored encrypted, then dropped. WhatsApp message ids carry the sender's phone number, so they, PSIDs, IGSIDs and BSUIDs are stored only as HMACs (plus an encrypted copy where the app needs it) and never go into dedupe keys, logs, flags, error codes or audit in clear (§2, §7). History and contact syncs are never requested (H8).
7. **Production secrets stay on production.** Staging and dev use a separate Meta test app, test Page, test form and Meta's test number, with synthetic data only. Meta secrets are encrypted bound to the instance's `app_url`, so a copied database can't use them (§7.2).
8. **House vocabulary (DESIGN §12.1).** The screen is called **Messages › Chats**, never "Inbox" or "Conversations". Code names (`chat_thread`, `ChatController`) are internal.

### 1.4 Phase 0: foundations (no Meta account needed)

| # | Task | Notes |
|---|---|---|
| 0.1 | `KD\Meta\Graph` + `Transport` interface + `CurlTransport` + `FakeTransport` + `SendGuard` | §7.4. `allow_url_fopen=Off`, so cURL is the only route. `MetaStatus.server` reports `curl` (§3.3); add `curl` to DEPLOY step 3 and the installer's requirement check |
| 0.2 | Narrow the lint guard in `tests/test_00_lint.php` | Allow `curl_init` only in `CurlTransport.php`, and `graph.facebook` only in `Meta/Graph.php`. Add the ChatSend call-site checks, the seeded-wording lint over every migration, and "no `"type":"template"` in `app/src/Meta/`" (§8.3). Note it in CONTRACT §14 as a house-rule change |
| 0.3 | `meta_secret`, `meta_asset`, `meta_event`, `meta_lead_intake`, `meta_job` tables (`0006_meta.php`), every one ending in `$T` | §2. **Re-check the migrations folder first:** another agent is working there; take the next free number |
| 0.4 | `GET`/`POST /api/meta/webhook` (and `/wa` only if WhatsApp needs its own app) | §3.1. Body caps per endpoint (§3.1.4) |
| 0.5 | The Meta jobs run **inside the existing `cron.php minute`**, after the core jobs, under their own non-blocking lock | §4. **No new hPanel cron line**: Hostinger's Single plan allows two cron jobs and both are in use |
| 0.6 | Owner screen Settings › Meta connection: secrets (write-only), switches, lights, server checks | §6.3 |
| 0.7 | Move `normaliseSignup`, `matchExisting`, `upsertOne` and `fillBlanks` from `SyncController` (private) into a new `Domain/Signups` (public). Add `Signups::withLock` and the 1062 retry (§1.7), and use a new `Stops::HOWS` constant for the Stop carry-over instead of the literal list | No behaviour change. `test_80_sync` must still pass unchanged |
| 0.8 | `Config::DEFAULTS` gains the `meta` block (§2.3); `Log::scrub` runs on every `Log::write` context string as well as exception messages, with the token patterns in §7.2 | Existing installs' `secret.php` has no `meta` block, so the defaults must be safe |
| 0.9 | A post-response hook: `Kernel::afterSend()` in `public_html/api/index.php` runs queued closures after `litespeed_finish_request()` / `fastcgi_finish_request()` | Used only by inline processing (§3.1.2 step 8) |

**Exit:** the webhook verifies with a fixture and the fake Graph server. Settings shows every light as "Not set up". All existing tests pass (118 on 15 Nov), plus the new ones. **Done 15 Nov** (§12).

### 1.5 Phase A: instant sign-ups

**Meta side:** a published app with "Require app secret" on, a system-user token pasted in Settings, the Page subscribed to `leadgen`, and the app given lead access in Leads Access Manager (§9.2).

| # | Task |
|---|---|
| A1 | `KD\Meta\Leadgen`: for each queued `meta_lead_intake` row whose Page is the known Page and whose form is **Live or Test**: `GET /v27.0/{leadgen_id}?fields=…` (Appendix A) with the **Page** token → map `field_data` (Appendix C) → `Signups::upsert()` with `consent.source = meta_form`. Opener fields are left out while `meta_opener_by_sheet` (§1.7). **Never GET a lead from any other form.** While `meta_leads_live` is false, intake rows are `held` (ids only) and fetched once it is switched on, if under 90 days old |
| A2 | `KD\Meta\LeadPoll` (5 min): `GET /v27.0/{form_id}/leads` with `filtering` on `time_created` over every form whose mode is **live**. Next pages are rebuilt inside `Graph` from `paging.cursors.after`, never by following `paging.next`. Dedupe on lead id (§4) |
| A3 | Form discovery (hourly): `GET /v27.0/{page_id}/leadgen_forms?fields=id,name,status,created_time`, for the known Page only. A new ACTIVE form is listed in Settings as **"New form: Live, Test or Ignore?"**. Nothing is fetched from a form until Hamza picks Live (its earlier webhook ids wait as `ignored_form` and are re-queued if he does) |
| A4 | Form questions: `GET /v27.0/{form_id}?fields=id,name,questions{key,label,type,options{key,value}}` → `meta_asset.form_map_json` (question keys only, no personal data) |
| A5 | Test leads: anything from a **Test** form, or organic with no `ad_id` and an `example.com` email → `ignored_test`, **no person created**. Settings shows "Last test sign-up 14:02 · fields found: name, phone, email, postcode" |
| A6 | The dashboard's sample payload (fake id such as `444444444444`) → `GET` fails with 100/33 → `sample`. No person, no flag |
| A7 | Opener reconciliation and "not in the sheet" check (§1.7), including the phone/email fallback match until `meta-leads.gs` writes the Lead ID |
| A8 | Health checks for leads (§4.3) and Settings lights |
| A9 | Rule row **R21** "Facebook/Instagram form sign-up → in the tracker, usually within 2 minutes" (Instant, on) |
| A10 | If Hamza keeps the sheet's "call now" alerts to staff (H18): webhook- and poll-created people get `next_step_at = upserted_at + 20 min` and the note "The sheet has alerted a team member", until Claude's upsert brings Assigned to/Status |

**Exit, on staging with the fake server:** a webhook lead is in Lead Desk by the end of the next cron run (or within 5 s with `meta_inline_process`), with the right source, consent and ad. Claude's later upsert of the same sheet row answers `unchanged` or `updated` and fills `sheet_row`. The reverse order gives one person. No `send_email` or `send_text` is queued by the webhook path.
**Exit, live:** a test lead on the **TEST form** shows in Settings as received and is not created. The next real sign-up is in Lead Desk within 5 minutes, and Claude's run then says `unchanged`/`updated` for her.

### 1.6 Phases B and C: chats

**Phase B (WhatsApp, coexistence)**

| # | Task |
|---|---|
| B1 | Tables `chat_identity`, `chat_thread`, `chat_message` (+ ALTERs), permissions, settings, rules L8–L10, draft templates CH3–CH5 (§2) |
| B2 | `KD\Meta\Chats`: WhatsApp `messages`, `statuses`, `smb_message_echoes`, `account_update`. Identities keyed by BSUID **and** phone (§1.8), including `user_changed_number` and `user_changed_user_id`. STOP handling across every sign-up on the number (§5.4) |
| B3 | `KD\Meta\ChatSend` and the send gate (§5), `POST /v27.0/{phone_number_id}/messages`. L8 enforcement in `Outbox::recheck`, `MessageController::whatsapp/email` and Add someone from a chat (§5.3) |
| B4 | The Chats screen, the person-page section, the shell badge, the Got details hand-off (§6) |
| B5 | Tech Provider route: the static Embedded Signup page on **`connect.kirkcaldydental.co.uk`** and `POST /api/meta/whatsapp/onboard` with full server-side checks (§3.3). Partner route: a `WaTransport` (outbound) **and** a `WaInbound` (inbound, with the partner's own signature check on `POST /api/meta/webhook/partner`) replace Graph for WhatsApp; nothing is built for a partner until H1(b) and the checks in §10 R1 are done |
| B6 | *(Optional, H13)* view a WhatsApp photo on demand, re-encoded, cached up to 24 h (§3.2, 17.14) |
| B7 | Echo auto-confirm: a phone-app echo to the same number within 30 min whose `text_hmac` equals an open `staff_message.text_hmac` answers its "Sent?" with **sent**. Anything else leaves "Sent?" for staff |
| B8 | Meta automation check: "Automatic replies seen" flag (§5.5) |

**Phase C (Messenger + Instagram)**

| # | Task |
|---|---|
| C1 | Page messaging fields + the `instagram` object (Appendix B). `POST /v27.0/{page_id}/messages` for both |
| C2 | Echoes from Meta Business Suite and the phone apps show as "Sent from Meta Business Suite". Standby or Business AI threads are read-only in the app |
| C3 | Instagram unsend (`is_deleted`) wipes the message body at once (Meta's rule, and App Review checks it) |
| C4 | Staff link a thread to a person by hand: Messenger and Instagram give no phone number. Unlinked threads need the `unlinked_check` tick (§5.1) |

**Exit (B and C):**
1. **On the fake server:** every refusal in §5 is proven by a test. Echoes, edits, revokes and `account_update` are proven with fixtures only.
2. **Owner acceptance, Meta's test number (§9.6 part B):** Hamza's own phone is the only verified recipient and the only allowlist entry. Inbound messages, one app send, statuses, 131047 and the gate.
3. **Owner acceptance after the real coexistence onboarding**, with **Send from the app** still off: Hamza messages the clinic number from his own personal phone, then replies on the clinic phone; the reply shows as `phone_app`.
4. **Phase C:** Hamza, as the app's only admin, messages the Page and Instagram from his own accounts (§9.6 part C). No staff are made Testers.
5. Only then does Hamza sign off and choose whether to turn **Send from the app** on (H6).

### 1.7 Dedupe with the sheet / Claude path (no duplicate person, no duplicate opener)

The sheet path stays switched on in Phase A. It is the only thing that sends the opener text and email to a form sign-up. These rules make the two paths safe together:

1. **One key.** Both paths should carry Meta's lead id: the webhook as `leadgen_id`, the sheet as its "Lead ID" column, which Claude sends as `meta_lead_id` (CONTRACT 12.2.4). `lead.meta_lead_id` is UNIQUE (`uq_lead_meta`), and `matchExisting` tries it first. **Today only `fb-sheet-sync.gs` writes "Lead ID".** `meta-leads.gs` `handleLead()` doesn't, so §9.2 adds `"Lead ID": l.id` and `"Form ID": l._form` to its values. **Claude must send `meta_lead_id` for every Facebook/Instagram row that has one** (H3). Without it, Claude's row falls back to a phone/email match, which fills blanks and still makes no new person.
2. **One door.** Every sign-up from the webhook, the poll, Claude's upsert or intake goes through `Signups::withLock(fn)`:
   - `SELECT GET_LOCK(CONCAT(DATABASE(), ':kd_signup'), 10)` **before** `Db::tx` (lock names are server-wide on Hostinger's shared MariaDB, hence the database prefix), and `RELEASE_LOCK` in `finally` after commit. Never inside the transaction callback: a 1213/1205 retry would take the re-entrant lock twice and one release would leave it held.
   - If it returns 0 or NULL: on the webhook/poll path the intake row stays `queued` with a 1-minute backoff; on Claude's upsert path the API answers `503 busy` with `Retry-After: 5`.
3. **The race fallback.** If an insert still hits MySQL **1062** on `uq_lead_meta`, `Signups` catches it, re-reads the row and runs `fillBlanks`. `Db::tx` today only retries 1213 and 1205.
4. **No opener from the app.** While `meta_opener_by_sheet = true` (the default), the webhook upsert **leaves out** `first_email_sent_at` and `text_sent_at`. That means "the form's script sent its opener at `signed_up_at`" (CONTRACT 12.2.4). R1 then takes the one-text slot as `cancelled / opener_sent_by_sheet` and queues **no C1**. Claude's later upsert can't trigger R1 again, because an update only fills blanks. So she gets exactly the opener the sheet sends, once.
5. **Opener reconciliation.** `meta_lead_intake.opener_assumed = 1` marks a person the webhook created on that assumption. The first time Claude's upsert matches her, `Signups` sets `sheet_matched_at`, then:
   - **Claude sends `first_email_sent_at: null`** (the sheet says its email did not go): clear the assumed `first_email_sent_at` and run the C1 decision once, with the same conditions as CONTRACT 12.2.4 (has an email, no same-contact opener, not stopped, not a duplicate, and L8: deferred to the next 08:00 if she was messaged today). **Never a text.**
   - **Claude sends a time:** overwrite the assumed time with the real one.

   "Matches her" means by `meta_lead_id`, or, **until the `meta-leads.gs` Lead ID change is live**, by phone or email when Claude's row has source facebook/instagram and its `signed_up_at` is within ±10 minutes of the webhook-created person's. This is the only case where an update touches opener fields. Record it as a new M-series decision in CONTRACT §15.3.
6. **"Not in the sheet" check (cron).** Some webhook-created sign-ups may never reach the sheet. The check looks for ones where `sheet_matched_at IS NULL`, upserted more than 45 minutes ago, with at least one Claude run started since `upserted_at + 15 min`. If any are found, raise **one** `meta_down` flag (dedupe `sheet_lag`): "3 Facebook sign-ups since 09:12 are in Lead Desk but not in the sign-up sheet, so the sheet's welcome text and email may not have gone. Check the sheet script." It is a flag only; the app sends nothing.
7. **If Hamza later retires the sheet poller** (H2), the opener must move somewhere on purpose: Claude's outbox C1, plus a text decision (DESIGN 14 Nov ~10:05 decision). Until then, `meta_opener_by_sheet` stays true. The Settings screen says so in plain words: "Welcome text and email: sent by the sign-up sheet (not by Lead Desk)."
8. **The CONTRACT 12.2.4 results change meaning.** For webhook-created people, Claude will mostly see `unchanged` or `updated`. Add a line to Claude's run notes so it doesn't report these as errors. A new result, `erased`, means "this sign-up was erased: don't recreate it" (rule 9).
9. **Erased stays erased.** When a person with Meta data is erased (§7.6), her `meta_lead_intake` row is kept with `status = erased` for at least 90 days (Meta keeps leads downloadable for about 90 days). The webhook, the poll and Claude's upsert by `meta_lead_id` then answer `erased` and never recreate her.
10. **One "call now", not two.** In calling hours `meta-leads.gs` `alertTeam()` texts a staff member "NEW LEAD … call now" and writes "Assigned to". With Phase A the same person is also in Ring next within minutes. H18: switch `alertTeam()` off for new leads when Instant sign-ups go on (recommended; the lead's own text and email stay), or keep it and Lead Desk holds the person back 20 minutes (A10).

### 1.8 Linking chats to people

| Channel | What Meta gives | Link rule |
|---|---|---|
| WhatsApp | `contacts[].user_id` (BSUID, e.g. `GB.1349…`; omitted when BSUIDs aren't enabled for the business), usually `wa_id` (the phone without `+`; omitted for username users), `profile.name` | Both keys are stored: `bsuid_hmac` and `wa_phone_hmac`. `wa_phone_hmac` is built exactly as `lead.phone_hmac` is: `Phone::toE164('+'.$wa_id)` → `ContactIndex::phoneColumns()` (`blindIndex('phone', E.164)`). Resolve by BSUID first, then by phone on the same asset, and backfill whichever key is missing in the same transaction. If the phone matches exactly one live lead (`phone_hmac` or `alt_contact_phone_hmac`; `is_practice = 0`, not merged, not erased): **auto-link** (`link_method = auto_phone`, audited as system). Several matches: show suggestions and staff pick. None: **Not linked** |
| Messenger | PSID only, plus a name if Business Asset User Profile Access is approved | Staff link or Add someone. Name suggestions (word starts of `name_norm`) are hints only |
| Instagram | IGSID, plus a username/name once the person has messaged | Same as Messenger |

- **Number and id changes.** A `system` message `user_changed_number` gives the old id: the new identity copies `lead_id`, and the old one gets `replaced_by_id`. `user_changed_user_id` (sent when no phone can be shared) gives `previous_user_id`: the identity's `bsuid_hmac` is replaced in place. Both are processed before other messages for the same identity (§4.1).
- **Name suggestions also check the people we must not message.** Suggestions are run against stopped, Not going ahead and already-registered leads too. Any word-start name match there raises `confirm_needed` on send, showing the matched record ("Possible match: Morag B, Stop is on. Check this isn't her.").
- **Linked by hand** (`link_method = staff`): the first send of a template using `{first}` raises a confirm, "Linked by hand: check this is {name} before using their name", because a name sent to the wrong person tells a stranger who is on our list.
- A linked thread shows "Linked by mobile number · Not them? [Unlink]" (or "Linked by hand by Amy").

---

## 2. Data model

All conventions as in DESIGN §6 and CONTRACT §13:
- InnoDB, `utf8mb4_unicode_ci`: **every new `CREATE TABLE` ends with the migrations' `$T`** (`ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`), so a different server default can't cause "Illegal mix of collations" on joins such as `meta_lead_intake.leadgen_id = lead.meta_lead_id`. test_05 asserts every table's collation. The SQL below leaves `$T` out for reading.
- `BIGINT UNSIGNED` id + `public_id CHAR(26)` ULID.
- `DATETIME(3)` UTC set from `Clock` (never `NOW()`).
- `*_enc` = `Crypto::encrypt` (secretbox, `0x01‖nonce‖ct`); `*_hmac BINARY(32)` = `Crypto::blindIndex`. Meta secrets use their own AEAD format (§7.2).
- `version`, `created_at`, `updated_at`, `updated_by` (`Actor::tag()`).
- `` `lead` `` and `` `user` `` are always back-quoted.
- JSON columns use the same column type as `setting.value_json`.
- **Meta's message and user ids are personal data** (a wamid is base64 of the sender's phone number). They are stored only as `*_hmac` (for lookup) and `*_enc` (where the app must send them back to Meta), never in clear.
- Inserts that may repeat use `INSERT … ON DUPLICATE KEY UPDATE id = id`, never `INSERT IGNORE` (which silently truncates over-long values or blanks an unknown ENUM in strict mode).

**Migrations:** `0006_meta.php` (Phases 0 + A) and `0007_chats.php` (B + C), or the next free numbers when built.

### 2.1 Phase 0 / A tables

```sql
-- Write-only secrets. Values never leave the server; the API returns hint + check only.
CREATE TABLE meta_secret (
  secret_key   VARCHAR(40)  NOT NULL PRIMARY KEY,
      -- app_secret | app_secret_wa | verify_token | system_user_token | page_token | wa_business_token
      -- | wa_bsp_key | partner_webhook_secret   (partner route only)
  value_enc    VARBINARY(4096) NOT NULL,          -- 0x02 AEAD, bound to secret_key + instance (§7.2)
  instance_hash BINARY(32)  NOT NULL,             -- sha256(Config app_url) at write time; must match to use
  hint         VARCHAR(12)  NOT NULL,             -- "…a9F2" (last 4)
  source       ENUM('pasted','generated','derived','exchanged','refreshed') NOT NULL,
  check_status ENUM('unknown','ok','warn','invalid') NOT NULL DEFAULT 'unknown',
  check_detail VARCHAR(190) NULL,                 -- "Ends 13 Jan · 8 permissions" (no secret parts)
  scopes       VARCHAR(512) NULL,                 -- from debug_token
  expires_at   DATETIME(3)  NULL,                 -- NULL = never
  checked_at   DATETIME(3)  NULL,
  set_at       DATETIME(3)  NOT NULL,
  set_by       VARCHAR(32)  NOT NULL,
  version      INT UNSIGNED NOT NULL DEFAULT 1
);

-- The Meta things Lead Desk knows about, and their status lights. Ids only; no personal data.
CREATE TABLE meta_asset (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id       CHAR(26) NOT NULL,
  app_key         VARCHAR(16) NOT NULL DEFAULT 'main',   -- 'main' | 'wa' (only if WhatsApp needs a second Meta app)
  kind            ENUM('app','business','system_user','page','lead_form','ad_account','instagram','waba','wa_phone') NOT NULL,
  external_id     VARCHAR(64) NOT NULL,
  name            VARCHAR(190) NULL,
  mode            ENUM('live','test','ignored') NOT NULL DEFAULT 'ignored', -- lead forms; Meta's test WABA/number 'test'; others 'live'
  parent_id       BIGINT UNSIGNED NULL,                  -- form → page, wa_phone → waba, instagram → page
  status          ENUM('unknown','ok','warn','down','off') NOT NULL DEFAULT 'unknown',
      -- webhooks may only LOWER this; only a Graph check (§4.3) raises it
  status_detail   VARCHAR(190) NULL,                     -- plain words for the light
  subscribed_fields VARCHAR(512) NULL,
  form_map_json   JSON NULL,                             -- lead_form: question key → UpsertLead field
  poll_high_water DATETIME(3) NULL,                      -- lead_form: newest created_time seen
  last_event_at   DATETIME(3) NULL,
  last_ok_at      DATETIME(3) NULL,
  last_poll_at    DATETIME(3) NULL,
  last_inbound_at DATETIME(3) NULL,                      -- wa_phone / page / instagram
  last_echo_at    DATETIME(3) NULL,                      -- last phone-app / Business Suite reply seen
  extra_json      JSON NULL,
      -- app: config_id, wa_on_main, expected_wa_number (typed by the owner before connecting)
      -- wa_phone: display_phone_number, is_on_biz_app, platform_type, quality_rating
  version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL, updated_by VARCHAR(32) NULL,
  UNIQUE KEY uq_meta_asset (kind, external_id),
  UNIQUE KEY uq_meta_asset_pub (public_id)
);

-- The webhook (and poll) inbox: write fast, process in cron.
CREATE TABLE meta_event (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  received_at   DATETIME(3) NOT NULL,
  app_key       VARCHAR(16) NOT NULL,                  -- validated: 'main' | 'wa' | 'partner'
  object        ENUM('page','instagram','whatsapp_business_account','partner','poll','other') NOT NULL,
  field         VARCHAR(40) NOT NULL,                  -- leadgen | messages | statuses | smb_message_echoes | …
  dedupe_key    VARCHAR(190) NOT NULL,                 -- §3.1.3: readable prefix + HMAC hex, never a raw id
  entry_id      VARCHAR(64) NULL,                      -- page / IG account / WABA id (business ids, not personal)
  event_at      DATETIME(3) NULL,                      -- when Meta says it happened
  payload_enc   MEDIUMBLOB NULL,                       -- one item, encrypted; NULL once processed, or if ignored
  payload_bytes INT UNSIGNED NOT NULL DEFAULT 0,
  status        ENUM('new','processing','done','ignored','failed','dead') NOT NULL DEFAULT 'new',
  attempts      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_try_at   DATETIME(3) NOT NULL,
  lease_until   DATETIME(3) NULL,
  processed_at  DATETIME(3) NULL,
  error_code    VARCHAR(64) NULL,                      -- "graph:190", "unknown_asset", "stale", "map:no_name"; internal ids only
  UNIQUE KEY uq_meta_event (dedupe_key),
  KEY ix_meta_event_todo (status, next_try_at)
);

-- One row per Meta lead id, whichever path saw it first. Ids only: field_data is never stored here.
CREATE TABLE meta_lead_intake (
  leadgen_id       VARCHAR(32) NOT NULL PRIMARY KEY,   -- 15–17 digits: always a string (JSON_BIGINT_AS_STRING)
  form_id          VARCHAR(32) NOT NULL,
  page_id          VARCHAR(32) NULL,
  ad_id            VARCHAR(32) NULL,
  adgroup_id       VARCHAR(32) NULL,
  created_time     DATETIME(3) NULL,
  via              SET('webhook','poll') NOT NULL,
  status           ENUM('queued','held','upserted','ignored_test','ignored_form','sample','gone','failed','erased') NOT NULL DEFAULT 'queued',
      -- held: meta_leads_live is off (fetched once it is on, if < 90 days old)
      -- ignored_form: the form isn't Live/Test yet (re-queued if Hamza sets it Live)
      -- erased: the person was erased; kept ≥ 90 days so nothing recreates her
  attempts         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_try_at      DATETIME(3) NOT NULL,
  first_seen_at    DATETIME(3) NOT NULL,
  upserted_at      DATETIME(3) NULL,
  lead_id          BIGINT UNSIGNED NULL,
  result           ENUM('created','updated','unchanged','duplicate_suspected') NULL,
  opener_assumed   TINYINT(1) NOT NULL DEFAULT 0,      -- §1.7.5
  sheet_matched_at DATETIME(3) NULL,                   -- Claude's sheet upsert matched it (§1.7.5–6)
  mapped_fields    VARCHAR(255) NULL,                  -- names only: "name,phone,email,postcode,form_people"
  last_error       VARCHAR(64) NULL,
  KEY ix_intake_todo (status, next_try_at),
  KEY ix_intake_lead (lead_id),
  KEY ix_intake_sheet (sheet_matched_at, upserted_at)
);

-- Job timers and last-seen values, written by cron with plain Db::update (never Settings::put, which audits every write).
CREATE TABLE meta_job (
  job_key     VARCHAR(32) NOT NULL PRIMARY KEY,        -- poll | health | send_live_seen | token_refresh | …
  next_at     DATETIME(3) NULL,
  last_at     DATETIME(3) NULL,
  last_result VARCHAR(64) NULL                          -- counts or a hash, never personal data or secrets
);
```

### 2.2 Phase B / C tables

```sql
-- A person's identity on one channel, linked to a sign-up when known.
-- Also kept as a suppression tombstone after erasure (§7.6): hashes, stopped_at and erased_at only.
CREATE TABLE chat_identity (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id          CHAR(26) NOT NULL,
  channel            ENUM('whatsapp','messenger','instagram') NOT NULL,
  asset_id           BIGINT UNSIGNED NOT NULL,          -- meta_asset: wa_phone | page | instagram
  external_user_enc  VARBINARY(512) NULL,               -- BSUID "GB.1349…" | PSID | IGSID (NULL: WhatsApp phone only)
  external_user_hmac BINARY(32) NULL,                   -- blindIndex('chat_user', channel . ':' . value)
  wa_phone_enc       VARBINARY(255) NULL,               -- "+447700900123" when Meta sends wa_id
  wa_phone_hmac      BINARY(32) NULL,                   -- via ContactIndex (Phone::toE164 → blindIndex('phone')) = lead.phone_hmac
  profile_name_enc   VARBINARY(512) NULL,
  username_enc       VARBINARY(255) NULL,
  lead_id            BIGINT UNSIGNED NULL,
  person_id          BIGINT UNSIGNED NULL,
  link_method        ENUM('none','auto_phone','staff','add_someone') NOT NULL DEFAULT 'none',
  linked_by          VARCHAR(32) NULL,
  linked_at          DATETIME(3) NULL,
  stopped_at         DATETIME(3) NULL,                  -- said STOP in this chat; blocks sends even unlinked; read by Rules::sameContact
  stop_check_at      DATETIME(3) NULL,                  -- "might be a stop" (§5.4): sends refused until staff decide
  replaced_by_id     BIGINT UNSIGNED NULL,              -- BSUID changed (user_changed_number)
  erased_at          DATETIME(3) NULL,                  -- tombstone: names and ids nulled, hashes kept for suppression
  first_seen_at      DATETIME(3) NOT NULL,
  last_seen_at       DATETIME(3) NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL, updated_by VARCHAR(32) NULL,
  UNIQUE KEY uq_chat_identity_user (channel, asset_id, external_user_hmac),
  UNIQUE KEY uq_chat_identity_phone (asset_id, wa_phone_hmac),
  UNIQUE KEY uq_chat_identity_pub (public_id),
  KEY ix_chat_identity_phone (wa_phone_hmac),
  KEY ix_chat_identity_lead (lead_id),
  CONSTRAINT fk_chat_identity_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id)
);

-- One thread per identity (a WhatsApp 1:1 chat, a Messenger thread, an IG DM thread).
CREATE TABLE chat_thread (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id         CHAR(26) NOT NULL,
  identity_id       BIGINT UNSIGNED NOT NULL,
  channel           ENUM('whatsapp','messenger','instagram') NOT NULL,
  lead_id           BIGINT UNSIGNED NULL,               -- copy of chat_identity.lead_id, for lists
  state             ENUM('waiting','answered','handled') NOT NULL DEFAULT 'handled',
      -- waiting: the patient wrote last and nobody has answered (app or phone) or marked it handled.
      -- A stopped or Not-going-ahead person's thread never enters waiting (§5.4).
  waiting_since     DATETIME(3) NULL,
  last_message_at   DATETIME(3) NULL,
  last_inbound_at   DATETIME(3) NULL,                   -- Meta's timestamp of the inbound that opens the window (§5.2)
  last_outbound_at  DATETIME(3) NULL,
  window_closes_at  DATETIME(3) NULL,                   -- GREATEST(current, inbound timestamp + 24 h)
  unread_count      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  inbox_owned       TINYINT(1) NOT NULL DEFAULT 0,      -- Messenger/IG standby: Meta's inbox or Business AI holds the thread
  handled_by        VARCHAR(32) NULL,
  handled_at        DATETIME(3) NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL, updated_by VARCHAR(32) NULL,
  UNIQUE KEY uq_chat_thread_identity (identity_id),
  UNIQUE KEY uq_chat_thread_pub (public_id),
  KEY ix_chat_thread_list (state, last_message_at),
  KEY ix_chat_thread_lead (lead_id)
);

-- Every message in or out, whichever device or app sent it. Also the record of every app send.
CREATE TABLE chat_message (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_id            CHAR(26) NOT NULL,                -- also sent to Meta as biz_opaque_callback_data / metadata
  thread_id            BIGINT UNSIGNED NOT NULL,
  lead_id              BIGINT UNSIGNED NULL,
  channel              ENUM('whatsapp','messenger','instagram') NOT NULL,
  direction            ENUM('in','out') NOT NULL,
  source               ENUM('patient','app','phone_app','meta_inbox','other_app','history') NOT NULL,
  external_id_hmac     BINARY(32) NULL,                  -- blindIndex('meta_msg', wamid | mid)
  external_id_enc      VARBINARY(512) NULL,              -- needed for read receipts, reply context, revoke; nulled on erase
  at                   DATETIME(3) NOT NULL,             -- Meta's timestamp for inbound/echoes
  type                 ENUM('text','image','audio','video','document','sticker','location','contacts',
                            'reaction','button','interactive','unsupported','system','other') NOT NULL,
  body_enc             BLOB NULL,                        -- text or caption; NULL once deleted/unsent/removed after Got details
  body_chars           SMALLINT UNSIGNED NULL,
  text_hmac            BINARY(32) NULL,                  -- blindIndex('wa_text', normalised text): echo matching (B7, phone route)
  media_json           VARCHAR(512) NULL,                -- {"kind","mime","bytes","media_id_enc","media_expires_at","referral"}; never URLs
  reply_to_external_id_hmac BINARY(32) NULL,
  template_key         VARCHAR(32) NULL,                 -- Lead Desk template used (CH4, W6…), not a Meta template
  answer_key           VARCHAR(32) NULL,                 -- Q_… for CH5/W6
  own_words            TINYINT(1) NOT NULL DEFAULT 0,
  confirm_codes        VARCHAR(190) NULL,                -- the warnings staff ticked, e.g. "unlinked_check,cooloff"
  sent_by_user_id      BIGINT UNSIGNED NULL,             -- the staff member who pressed Send (the approval)
  override_by_user_id  BIGINT UNSIGNED NULL,             -- owner override (only if H20 allows it), audited
  status               ENUM('received','sending','accepted','sent','delivered','read','failed','unknown') NOT NULL,
  status_at            DATETIME(3) NULL,
  error_code           VARCHAR(32) NULL,                 -- "131047", "10/2018278"
  pricing_category     VARCHAR(24) NULL,                 -- WhatsApp status pricing.category
  pricing_type         VARCHAR(32) NULL,                 -- free_customer_service | regular
  pricing_billable     TINYINT(1) NULL,                  -- WhatsApp status pricing.billable
  client_key           CHAR(26) NULL,                    -- the browser's one-press ULID (double-click guard)
  edited_at            DATETIME(3) NULL,
  deleted_at           DATETIME(3) NULL,
  created_at           DATETIME(3) NOT NULL,
  UNIQUE KEY uq_chat_message_pub (public_id),
  UNIQUE KEY uq_chat_message_ext (channel, external_id_hmac),
  UNIQUE KEY uq_chat_message_client (client_key),
  KEY ix_chat_message_thread (thread_id, at),
  KEY ix_chat_message_out_day (lead_id, direction, at),
  CONSTRAINT fk_chat_message_thread FOREIGN KEY (thread_id) REFERENCES chat_thread (id)
);
```

**`media_json.referral`** (click-to-WhatsApp/Messenger ads) holds only `source_type`, `source_id` (the ad id) and `headline` (≤ 80 characters). `ctwa_clid`, every URL (`source_url`, image, video, thumbnail) and the ad body are dropped from the item **before** it is encrypted into `meta_event`. A referral URL is never rendered.

### 2.3 ALTERs and seed rows

| Change | Phase | Why |
|---|---|---|
| `flag.kind` += `meta_down`, `chat_check_phone`, `chat_stop_check` | A / B | A broken token, subscription, webhook or WhatsApp link; a send whose result is unknown, or a message the API can't show; an unlinked Messenger/IG STOP or a stop breach (§5.4) |
| `activity.kind` += `messenger`, `instagram` | C | Timeline rows for app sends and echoes (WhatsApp uses `whatsapp`; inbound uses `reply` with `meta.channel`). Chat rows put the message's **HMAC hex** in `activity.external_ref`, never the wamid/mid |
| `lead.consent_source` += `chat_message` | B | Add someone from a chat (with `consent_text_version = 'chat-v1'`) |
| `lead.stop_how` += `messenger`, `instagram`; a `Stops::HOWS` constant listing the full ENUM | B | STOP received in a chat (WhatsApp uses `whatsapp`). `Signups` uses `Stops::HOWS` for the Stop carry-over, so new values aren't turned into `claude` |
| `lead.last_contact_channel` += `messenger`, `instagram` | C | `Leads::contactSet($lead, 'messenger'\|'instagram')` would fail in strict SQL mode |
| `person.details_source` += `messenger`, `instagram` | C | Got details saved from a Messenger/IG chat |
| `staff_message.text_hmac BINARY(32) NULL` | B | `blindIndex('wa_text', normalise(rendered))`, written when the `wa.me` link is made, so an echo can be matched (B7) |
| `template.channel` += `chat` | B | Quick replies for every chat channel |
| `role_permission` | A/B | `meta.manage` (owner). `chats.read`, `chats.reply`, `chats.link` (owner + reception). `chats.override` (owner; used only if H20 allows an override) |
| `rule` | A/B | **R21** (Instant, on): form sign-up → in the tracker, usually within 2 minutes. **L8** (locked): at most one message per person per day, in every channel Lead Desk touches (§5.3); no override unless Hamza chooses one under H20, recorded in DESIGN §7.1 as an amendment. **L9** (locked): chat replies only inside Meta's reply window, 08:00–21:00, and only when a person presses Send. **L10** (locked): nothing replies by itself, including Meta's own automations |
| `Views::activityLabel` | B | `reply` + `meta.channel` → "WhatsApp reply" / "Messenger reply" / "Instagram reply". `whatsapp` + `meta.source = phone_app` → "WhatsApp sent from the clinic phone" |

**Settings rows** (the `setting` table). They are safe to show to the owner and contain no secrets. They change only through `PATCH /api/meta/settings` with re-auth (which goes through `Settings::put`, so each change is audited once as `setting_change`), and are not added to `Settings::EDITABLE`. Job timers are **not** settings: they live in `meta_job`.

| Key | Default | Meaning |
|---|---|---|
| `meta_leads_live` | `false` | Create people from webhook and poll sign-ups. While off, only the lead ids are kept (`held`); nothing is fetched |
| `meta_opener_by_sheet` | `true` | The sign-up sheet sends the welcome text and email; Lead Desk never does (§1.7) |
| `meta_poll_minutes` | `5` | Safety poll interval (5–15) |
| `meta_wa_live` / `meta_fb_live` / `meta_ig_live` | `false` | Show that channel's chats in the app |
| `meta_send_enabled` | `false` | **Send from the app** (second key; §5.1) |
| `meta_send_channels` | `[]` | Which channels may send, e.g. `["whatsapp"]` |
| `meta_send_allowlist` | `[]` | Owner acceptance only (§9.6): at most **one** recipient (Hamza's own number, PSID or IGSID). Re-auth, audited, cleared automatically 24 h after it is set |
| `meta_acceptance_signed` | `{}` | Per channel, e.g. `{"whatsapp": "2026-12-02T10:14Z"}`: when Hamza signed off §9.6 for that channel. Until a channel is signed off, SendGuard sends on it only to the allowlist entry, and only when the owner presses Send |
| `chat_reply_exemption` | `false` | H4: amends L8 so replies to someone who wrote to us today don't count, up to 3. Off = strict L8 |
| `chat_own_words` | `"owner"` | H7: `everyone` · `owner` · `nobody` |
| `chat_read_receipts` | `false` | H9: allow the staff button "Mark read on WhatsApp". Never automatic |
| `wa_history_import` | `false` | H8: matters only during the 24 h after onboarding |
| `chat_unlinked_retention_days` | `90` | §7.6 |
| `wa_free_service_per_month` | `1000` | Meta's free tier of **delivered** service messages per business number per month |
| `wa_paid_budget_pence` | `0` | H21: what may be spent on app-sent WhatsApps beyond the free tier this month. 0 = app sends stop when the free tier is used up |
| `wa_service_cost_pence_x100` | `159` | £0.0159 per service message after the free tier: "from Meta's UK rate card, check in Billing Hub" (unverified; the owner can edit it) |
| `meta_inline_process` | `false` | Process an event straight after answering Meta (§3.1.2 step 8) |
| `meta_connect_open_until` | `null` | Set by 17.29: when the onboarding nonce expires (30 minutes) |

**Removed from the first draft:** `chat_daily_limit` (L8 is the constant `ContactBudget::LIMIT = 1`; `PATCH` rejects the key with `400`), and `meta_poll_next_at` / `meta_health_next_at` (now `meta_job` rows).

**`Config::DEFAULTS` gains** (list `Core/Config.php` in Appendix E), so existing installs are safe without editing `secret.php`:
```php
'meta' => [
    'graph_version' => 'v27.0',
    'send_live'     => false,   // hard kill switch for every send call; only hPanel can flip it
    'transport'     => 'curl',  // forced to 'fake' when env is 'test'; defaults to 'fake' when env is 'dev'
    'graph_base'    => null,    // dev/test only, e.g. 'http://127.0.0.1:8090' (the fake Graph server)
],
```
There is **no `test_recipients` list**: off production the send guard refuses every send (§7.4). Staging must run with `env = 'dev'` (Config knows only `production | dev | test`; a staging copy left at the default `production` is refused by the `app_url` check in §7.4).

### 2.4 Draft quick-reply templates (status `draft` until Hamza approves them)

In Chats the composer offers **only** CH3, CH4, CH5, W6 and the approved answers (Q_*), each under the rules in §5.1 #11. W1, W2, W4 and W5 stay on the person page's WhatsApp flow: they say things ("I just tried to ring", "as we just said on the phone", "that's everything we need") that are only true in that context. The new `chat` templates below are seeded as **draft**. They must pass `HouseRules::check` before Approve works (DESIGN §4.10.3), and test_70 runs the checker over every seeded `chat` template.

| Key | Name | Body (draft) | Offered when |
|---|---|---|---|
| CH3 | Join the list (not signed up) | "Thanks for getting in touch with Kirkcaldy Dental & Implant Clinic, a new NHS dental practice, opening soon. Would you like to join our waiting list? Just reply with your full name, date of birth and the first line of your address. Adults, children and families can all join." | Only on threads with **no linked person** (with the `unlinked_check` tick) |
| CH4 | Details, please | "Thanks {first}. To finish your place I just need your date of birth and the first line of your address{family_line}. Just reply here whenever suits{link_line}." | Only when linked **and** `Household::complete` is false. `{link_line}` offers the secure self-serve link, so details can go straight into Lead Desk's encrypted form instead of the chat |
| CH5 | Answer only | "{approved_answer}" (needs `answer_key`, e.g. Q_NHS "Yes, we're a new NHS dental practice opening soon.") | Linked or not. Q_OTHER ("I'll check and get back to you") is hidden while `chat_reply_exemption` is off, because under strict L8 the promised answer couldn't go until tomorrow. Q_PRIVATE needs the `asked_about_private` tick |

**Withdrawn after review:** **CH1** ("I'll get back to you shortly": under strict L8 it uses up the person's one message, so the promised answer would be refused until tomorrow) and **CH2** (copied the sheet's "doesn't register you" line, which the owner banned on 14 Nov, and added a new "before we open" timing promise). For "does this register me?" use CH5 + Q_REGISTER: "It puts you on our waiting list. When we open, we'll be in touch to book you in." The keys CH1 and CH2 are not reused. No `HouseRules::APPROVED_PHRASES` allowance is added.

---

## 3. Endpoints

All routes go in `api/app/routes.php` and CONTRACT §17. No new route pattern may contain `sms` or `text`: `test_70` allows only the two staff text routes (`/api/leads/{id}/texts`, `/api/texts/{id}/cancel`, 15 Nov).

### 3.1 Public webhook

| Method and path | Options | Purpose | Body cap | Allowed `object` |
|---|---|---|---|---|
| `GET /api/meta/webhook` | `['auth' => 'public']` | Verification handshake | – | – |
| `POST /api/meta/webhook` | `['auth' => 'public', 'origin' => false]` | Events for the main app (`app_key = main`, secret `app_secret`) | 1 MiB; 4 MiB only if WhatsApp shares the main app (`meta_asset(kind=app).extra_json.wa_on_main`) | `page`, `instagram`, plus `whatsapp_business_account` only if `wa_on_main` |
| `GET`/`POST /api/meta/webhook/wa` | same | **Only** if WhatsApp needs a second Meta app (`app_key = wa`, secret `app_secret_wa`) | 4 MiB | `whatsapp_business_account` only |
| `POST /api/meta/webhook/partner` | same | **Only** on the partner route (H1b): `WaInbound` with the partner's own signature (§10 R1) | 4 MiB | the partner's envelope |

These are literal paths, not a `{app_key}` parameter: any other path under `/api/meta/webhook/` is `404`. An `object` not allowed for that endpoint is stored as `ignored` (`error_code = 'object'`), never written into the ENUM. `/api/*` already rewrites to `api/index.php`, so `.htaccess` needs no change for these. Meta sends no `Origin` header, so `origin` must be `false`. The signature is the control, and the route has no CSRF because it has no session.

#### 3.1.1 GET verification
```php
$q = $req->query;                       // PHP turns "hub.mode" into "hub_mode"
$mode = $q['hub_mode'] ?? ''; $tok = (string)($q['hub_verify_token'] ?? ''); $ch = (string)($q['hub_challenge'] ?? '');
$want = MetaSecrets::get('verify_token');            // null if not set → 403
if ($mode === 'subscribe' && $want !== null && hash_equals($want, $tok) && preg_match('/^[0-9A-Za-z_-]{1,128}$/', $ch)) {
    return new Response(200, $ch, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
}
throw HttpError::forbidden();          // 403; log a counter only (the query string is never logged)
```
Also: set `meta_asset(kind=app).last_ok_at`. The verify token is 32 random bytes as hex, made in Settings (§3.3).

#### 3.1.2 POST receive (must answer in under 1 s; WhatsApp wants a median of 250 ms or less)
1. **Before reading the body:** require `Content-Type: application/json` and an `X-Hub-Signature-256` header matching `^sha256=[0-9a-f]{64}$` (otherwise `403`, no body read). Read at most the endpoint's cap + 1 bytes (§3.1.4); if `strlen(body) >` cap, or `Content-Length` says so, answer `413`. A body sent without `Content-Length` is therefore a 413 when too big, not a false signature failure.
2. Secret: `MetaSecrets::get($appKey === 'wa' ? 'app_secret_wa' : 'app_secret')`. If missing → `503`, so Meta retries later.
3. Signature, checked **first**, before any rate limit:
   ```php
   $sig = strtolower((string)$req->header('x-hub-signature-256'));
   $ok  = hash_equals(hash_hmac('sha256', $raw, $secret), substr($sig, 7));
   ```
   Hash the **raw bytes exactly as received**: Meta signs the escaped-unicode body. Never re-encode. The legacy `X-Hub-Signature` (sha1) header is ignored. **A valid signature is never blocked**, whatever the failure counter says.
   - If it fails: `403 signature_failed` (no body echoed) and `RateLimiter::hit('metasig:'.$ip, 30, 600)`. Over the limit, failures stop writing rate-limit rows for the rest of the window and raise **one** `meta_down` flag (dedupe `sig_fail`): "Lead Desk is receiving badly signed webhook calls. Check the app secret." The flag counts; it never blocks.
4. `json_decode($raw, true, 64, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR)`. On failure → `400` (logged as a count).
5. Split into **items**, one per `entry[].changes[]` element (`leadgen`, all WhatsApp fields) and one per `entry[].messaging[]` / `entry[].standby[]` element (Messenger, Instagram). A WhatsApp `messages` change with several `messages[]` or `statuses[]` is split further, one item each, keeping `metadata` and the matching `contacts[]` element. Strip `referral` down to `source_type`, `source_id`, `headline` (§2.2).
6. **Check each item, then store, in one `Db::tx`:**
   - **Known asset.** `entry[].id` must be a `meta_asset` of the right kind (page / instagram / waba) for this endpoint, with status not `off`. For `account_update`, resolve the WABA from `value.waba_info.waba_id` when present (for `PARTNER_REMOVED` the entry id is the partner's business id), else `entry[].id`. For WhatsApp `messages`/`statuses`/echoes also require `value.metadata.phone_number_id` = the known `wa_phone.external_id`. For `leadgen`, require `value.page_id` = the known Page. **Anything else:** `status = ignored`, `payload_enc = NULL`, `error_code = 'unknown_asset'`, and a counter on the app light. No Graph call is ever made for it.
   - **Fresh.** Ignore (`status = ignored`, no payload, `error_code = 'stale'`) any item whose Meta timestamp (WhatsApp `timestamp` in s, Messenger/IG `timestamp` in ms, else `entry.time`, leadgen `created_time`) is **more than 8 days old** (Meta retries for at most 7) **or more than 10 minutes in the future**. This bounds replays of a captured signed body; `meta_event` rows are kept at least 9 days (§4.4), so a replay inside the window hits the dedupe key.
   - **Store:** multi-row `INSERT … ON DUPLICATE KEY UPDATE id = id INTO meta_event`, in chunks of 100, with `dedupe_key` (§3.1.3), `status = new`, `next_try_at = now` and `payload_enc = Crypto::encrypt(Json::encode(item))`.
   - **`leadgen`:** the `meta_event` row is a **receipt only** (`status = done`, `payload_enc = NULL`), because `meta_lead_intake` is the work queue: `INSERT … ON DUPLICATE KEY UPDATE via = CONCAT_WS(',', via, 'webhook')` with status `queued` if the form is Live or Test, `ignored_form` if it is unknown or Ignored, `held` if `meta_leads_live` is off, and left alone if it is `erased`.
   - `UPDATE meta_asset SET last_event_at` for the asset.
   - **Dropped by policy** (stored without payload, `status = ignored`): WhatsApp `history` while `wa_history_import = false`; `smb_app_state_sync` (contacts) always (H8); any field we don't use. These fields aren't subscribed (§9.3), so this is only a backstop.
7. Answer `200`, `Content-Type: text/plain`, body `EVENT_RECEIVED`. If the transaction fails → `500`, so Meta retries. **Never answer 200 before the rows are stored.**
8. Only if `meta_inline_process` is true and `function_exists('litespeed_finish_request')` (or `fastcgi_finish_request`): queue `MetaInbox::drain(max: 5 items, 3 s)` on `Kernel::afterSend()`, which runs after the response is finished (`public_html/api/index.php`). Otherwise the next `minute` cron picks the events up. Leave this off until it has been tested on Hostinger (unverified there).

#### 3.1.3 Dedupe keys

The stored key is `prefix . ':' . bin2hex(Crypto::blindIndex('meta_dedupe', natural_key))`: only the prefix (`wa:msg`, `fb:read` …) is readable. Message and user ids are personal data (a wamid is base64 of the sender's mobile), so they never appear in clear. Any key that would still exceed 190 characters becomes `'h:' . sha256(key)`.

| Item | Prefix | Natural key (hashed) |
|---|---|---|
| Page `leadgen` | `lg` | `{leadgen_id}` (a business record id; the intake row keeps it in clear, as today's `lead.meta_lead_id` does) |
| WhatsApp `messages[]` | `wa:msg` | `{wamid}` |
| WhatsApp `statuses[]` | `wa:st` | `{wamid}:{status}` |
| WhatsApp `message_echoes[]` (`smb_message_echoes`) | `wa:echo` | `{id}` |
| WhatsApp `account_update` | `wa:acct` | `{waba_id}:{event}:{timestamp}` |
| WhatsApp `history`, others | `wa:{field}` | `sha256(canonical value)` |
| Messenger message / echo | `fb:msg` / `fb:echo` | `{mid}` |
| Messenger `read` / `delivery` | `fb:read` / `fb:dlv` | `{psid}:{watermark}` |
| Messenger postback / reaction / referral / handover | `fb:{kind}` | `{mid}` or `{psid}:{timestamp}` |
| Messenger `standby[]` | `fb:sb` | `{mid}` or `sha256(item)` |
| Instagram message / echo / unsend | `ig:msg` / `ig:echo` / `ig:del` | `{mid}` |
| Instagram `messaging_seen` | `ig:seen` | `{mid}` |
| Poll-found lead | `lg` | `{id}` (the same key, so the webhook and the poll collapse into one) |
| Anything else | `raw` | `sha256(object|field|canonical item)` |

#### 3.1.4 Body size on Hostinger
WhatsApp payloads can be up to **3 MB**. Today `Request::MAX_BODY` is 1 MiB and `.user.ini` sets `post_max_size = 2M`. Change three things together:
- `Request::fromGlobals()` reads up to **4 MiB** only on the WhatsApp endpoint (`/api/meta/webhook/wa`, or the main one if `wa_on_main`), and 1 MiB everywhere else, including the Page/IG webhook. A new constant `MAX_BODY_WEBHOOK`. Staff and Claude routes keep 1 MiB.
- `.user.ini`: `post_max_size = 8M`. Set it in **hPanel › PHP Configuration › PHP options** too, because hPanel can override `.user.ini`. Check LiteSpeed's request body limit.
- MySQL `max_allowed_packet` must be at least 8 MB. `payload_enc` is `MEDIUMBLOB`.

`MetaStatus.server` (§3.3) reports, from the server itself: `curl` loaded, `post_max_size`, `@@max_allowed_packet`, `litespeed_finish_request` available and `memory_limit`, each as a light under "App and webhook". No hand checks in phpMyAdmin.

Also check:
- Hostinger's WAF/ModSecurity doesn't block JSON POSTs to `/api/meta/webhook`;
- LiteSpeed Cache doesn't cache it (`Cache-Control: no-store` is already sent on every API response).

Test both with `curl` and a signed fixture after deploy (§9.2 step 12).

### 3.2 Chats API (session; the Inbox screen, shown as Messages › Chats)

| # | Method and path | Permission | Request | Response |
|---|---|---|---|---|
| 17.1 | `GET /api/chats?channel=all\|whatsapp\|messenger\|instagram&show=waiting\|not_linked\|all\|handled&page=` | `chats.read` (`background`) | – | `{threads:[ChatThreadRow], total, counts:{waiting, not_linked}}`. Sorted: waiting (oldest first), then newest. Writes one audit `chat_list_view` per user and 10 minutes (previews hold message text) |
| 17.2 | `GET /api/chats/{id}` | `chats.read` | – | `{thread: ChatThreadRow, person: LeadRow\|null, suggestions:[{lead_id, name, why:"Same mobile"}], messages:[ChatMessage ≤ 50, oldest first], more_before: bool, reply: ReplyState}`. One audit `chat_view` per user, thread and 10 minutes (chats may hold health details) |
| 17.3 | `GET /api/chats/{id}/messages?before={message_id}` | `chats.read` | – | `{messages:[ChatMessage ≤ 50], more_before}`. Counts towards the same `chat_view` throttle as 17.2 |
| 17.4 | `POST /api/chats/{id}/read` | `chats.read` | `{}` | `204`. Sets `unread_count = 0` **in the app only**. It never sends anything to Meta |
| 17.4b | `POST /api/chats/{id}/mark-read` | `chats.reply` | `{version}` | `{thread}`. Only if `chat_read_receipts` is on (H9): the staff button "Mark read on WhatsApp", through `ChatSend::markRead` (SendGuard, gates #1 and #4) |
| 17.5 | `POST /api/chats/{id}/link` | `chats.link` | `{lead_id, person_id?, version, confirm?}` | `{thread}`. Audited `chat_link` (method, lead public id). If the chosen person, or anyone on the same number, is stopped, lost or already registered, it needs `confirm: ["name_match"]` after showing the record. If the identity said STOP, linking applies Stop to that person (§5.4) |
| 17.6 | `POST /api/chats/{id}/unlink` | `chats.link` | `{version, reason_code: "wrong_person"\|"shared_phone"\|"other", note?}` | `{thread}`. Audited `chat_unlink`: `reason` is the fixed code, `note` goes through `audit_value` (encrypted) |
| 17.7 | `POST /api/leads` (existing, CONTRACT §9) + `from_chat: chat_id`, `asked_to_join: true` | `leads.write` **and** `chats.link`; refused on token-auth routes | Add someone, pre-filled from the chat | Requires the staff tick "They asked to join the waiting list" (`asked_to_join`). Creates the person with `consent_source = chat_message`, `consent_text_version = 'chat-v1'`, and links the identity in the same transaction (`link_method = add_someone`). Calls `Rules::firstContact($lead, $persons, ['opener_by_chat' => true])`: **no C1 is queued**, and the text slot is taken as `cancelled / opener_by_chat`, because the chat reply was her first contact. The front end then opens Got details |
| 17.8 | `POST /api/chats/{id}/replies/preview` | `chats.reply` | `{template_key?, answer_key?, own_words?}` | `{text, problems:[{code, message}], allowed, reasons:[{code, text}], warnings:[{code, text}], chars, max_chars}`. Sends nothing. Blocked names are checked on the server and never echoed (DESIGN §12.6) |
| 17.9 | `POST /api/chats/{id}/replies` | `chats.reply` | `{template_key?\|answer_key?\|own_words?, version, client_key, confirm:[warning codes], cancel_claude_email?: bool}` | `200 {message: ChatMessage, thread}`. The full gate runs (§5). Refusals are `422` with the codes in §3.4. `client_key` must be a 26-character ULID. A replay is looked up by `(client_key, sent_by_user_id, thread_id)` and returns the first result, sending nothing again; a key that exists for another user or thread → `409 idempotency_conflict`, nothing returned or sent. The ticked `confirm` codes are stored on the message and in the `chat_send` audit |
| 17.10 | `POST /api/chats/{id}/replies/override` | `chats.override`, `reauth` | as 17.9 + `override:{codes:["daily_limit"], reason}` | **Exists only if Hamza chooses an override under H20** (default: no route). Audited `chat_send_override` with the reason as an encrypted `note`. `already_on_list` can never be overridden |
| 17.11 | `POST /api/chats/{id}/handled` | `chats.reply` | `{version, note?}` | `{thread}`. "Done, nothing needed". Audited, note encrypted |
| 17.12 | `POST /api/chats/{id}/reopen` | `chats.reply` | `{version}` | `{thread}` |
| 17.13 | `GET /api/leads/{id}/chats` | `chats.read` | – | `{threads:[ChatThreadRow]}` for the person page |
| 17.14 | *(optional B6)* `GET /api/chats/media/{message_id}` | `chats.read` | – | Served only when the declared mime is `image/jpeg`, `image/png` or `image/webp` **and** the magic bytes agree (`getimagesizefromstring`). Re-encoded through GD (strips EXIF such as GPS and any polyglot content); only the re-encoded copy is cached, encrypted, up to 24 h. Headers: that type, `Content-Security-Policy: default-src 'none'; sandbox`, `X-Content-Type-Options: nosniff`, `Content-Disposition: inline; filename="photo.jpg"`, `Cache-Control: no-store`. Never SVG, documents, audio or video: those keep the placeholder. Audited `chat_media_view` |
| 17.15 | `POST /api/chats/{id}/stop-check` | `chats.reply` | `{version, decision: "stop"\|"not_stop"}` | `{thread}`. Clears a "might be a Stop" hold (§5.4): `stop` → `Stops::set`; `not_stop` → audited `chat_stop_cleared` |
| 17.16 | `POST /api/chats/{id}/phone-route` | `chats.reply` | `{template_key?\|answer_key?, version, client_key, confirm}` | WhatsApp only, and only when `ReplyState.phone_url` is offered. Linked thread: hands over to the existing `POST /api/leads/{id}/whatsapp` flow (approved template, text filled in, then "Sent?"). Unlinked thread: returns `{url: "https://wa.me/447…?text=…"}` with the 17.8-previewed, house-rules-checked text and records an `out / phone_app / unknown` `chat_message` with its `text_hmac`; the echo, when it comes, completes that row (§6.1) |

**Changes to existing endpoints:**
- `GET /api/shell` adds `counts.chats_waiting`.
- `GET /api/leads/{id}` adds `chats:{waiting:int, channels:[…]}` **only when the user has `chats.read`**.
- `GET /api/overview` "Needs you" includes `meta_down` and `chat_stop_check`.
- `POST /api/leads/{id}/whatsapp` and `POST /api/leads/{id}/email` (MessageController) refuse with `422 daily_limit` when the person (same-contact included) has had a message today (§5.3).

**Polling:**
- the Chats list every 30 s, with an open thread every 10 s, only while visible and with `X-KD-Background: 1` (CONTRACT §4);
- ETag/304 as everywhere;
- chat data never goes in localStorage, IndexedDB or the service-worker cache.

**Shapes**
```ts
type Channel = 'whatsapp' | 'messenger' | 'instagram';
interface ChatThreadRow {
  id: string; channel: Channel; version: number;
  person: { lead_id: string; name: string; stop: boolean } | null;
  display_name: string;            // linked: the person's name; else "WhatsApp: Morag B" (profile name) or "Instagram: @user"
  phone?: string;                  // WhatsApp only, display form; masked when Stop is on
  state: 'waiting' | 'answered' | 'handled';
  waiting_since: string | null;    // ISO; the UI shows contact-hours age
  last: { at: string; direction: 'in' | 'out'; source: Source; preview: string | null }; // preview ≤ 80 chars
  unread: number;
  window: { open: boolean; closes_at: string | null };
  inbox_owned: boolean;            // Messenger/IG: Meta's inbox has the thread
  stop: 'none' | 'on' | 'check';   // 'check' = "Might be a Stop"
  link: 'none' | 'auto_phone' | 'staff' | 'add_someone';
}
type Source = 'patient' | 'app' | 'phone_app' | 'meta_inbox' | 'other_app' | 'history';
interface ChatMessage {
  id: string; at: string; direction: 'in' | 'out'; source: Source;
  by?: UserRef;                    // app sends only
  type: string; text: string | null;  // null = media only, or unsent/deleted/removed
  media?: { kind: string; mime: string; caption?: string; viewable: boolean };
  status: 'received' | 'sending' | 'accepted' | 'sent' | 'delivered' | 'read' | 'failed' | 'unknown';
  error?: { code: string; text: string };   // plain words (Appendix D)
  template_key?: string; edited: boolean; deleted: boolean;
}
interface ReplyState {
  allowed: boolean;
  reasons: { code: string; text: string }[];     // why Send is off, in §12.1 words
  warnings: { code: string; text: string }[];    // need ticking in `confirm`
  window: { open: boolean; closes_at: string | null };
  daily: { used: number; limit: 1; exempt: boolean };
  can_override: boolean;                          // only if H20 allows an override; owner only; daily_limit only
  own_words: boolean;                             // chat_own_words lets this user type
  max_chars: number;                              // 600 (Instagram also ≤ 1000 bytes)
  quick_replies: { key: string; name: string; rendered: string | null; needs_answer: boolean }[];
  phone_url?: string;                             // WhatsApp only, and ONLY when gate checks 3, 4, 5, 6, 7 and 10 pass
}
```

### 3.3 Settings › Meta connection API (owner, `meta.manage`)

| # | Method and path | Extra | Request | Response |
|---|---|---|---|---|
| 17.20 | `GET /api/meta/status` | `background` | – | `MetaStatus` (below). **No secret value, ever** |
| 17.21 | `PUT /api/meta/secrets/{key}` | `reauth` | `{value, version?}` | `{key, set:true, hint, set_at, check}`. `key ∈ app_secret, app_secret_wa, system_user_token, wa_business_token` (partner route: `wa_bsp_key`, `partner_webhook_secret`). The value is checked at once (`debug_token` with the app token in the `Authorization` header, §4.3) and stored with the meta-secret AEAD (§7.2). **The value is never returned or logged**, and audit gets the hint only |
| 17.22 | `DELETE /api/meta/secrets/{key}` | `reauth` | – | `204` |
| 17.23 | `POST /api/meta/verify-token` | `reauth` | `{}` | `{verify_token}`, **shown once**, to paste into Meta's Webhooks panel. It replaces the old one |
| 17.24 | `POST /api/meta/discover` | – | `{}` | `{business, system_user, page:{id,name}\|null, forms:[{id,name,status,mode}], ad_account:{id}\|null, instagram:{id, username}\|null, hidden:{pages:n, ad_accounts:n, instagram:n}}`. Only the Kirkcaldy assets are returned and stored: the Page named "Kirkcaldy Dental & Implant Center", its forms, `act_1207154818311419`, and the Instagram account linked to that Page. Everything else the token can see is dropped and never written to `meta_asset`, logs or audit; only a count is shown ("2 other Pages hidden: assign only the Kirkcaldy Page to the system user") |
| 17.25 | `PUT /api/meta/assets` | `reauth` | `{app_id, page_id, forms:[{id, mode:"live"\|"test"\|"ignored"}], instagram_id?, version}` | `{status: MetaStatus}`. Only ids that 17.24 returned. Derives and stores the Page token (`GET /{page-id}?fields=access_token`). Setting a form Live re-queues its `ignored_form` intake rows under 90 days old |
| 17.26 | `POST /api/meta/subscribe` | `reauth` | `{}` | `{subscribed_fields:[…]}`. `POST /v27.0/{page-id}/subscribed_apps` with the **full** field list for the live phases (Appendix A) |
| 17.27 | `POST /api/meta/check` | rate 1/min | `{}` | `{status: MetaStatus}`. Runs the health check now |
| 17.28 | `PATCH /api/meta/settings` | `reauth` | `{key: value…, version}` | `{settings}`. Only the §2.3 keys; `chat_daily_limit` → `400`. Each change goes through `Settings::put` (audited once). Turning `meta_send_enabled` on also needs `meta.send_live = true` in `secret.php`; otherwise `422 sending_off`, "Sending is switched off on the server (secret.php)" |
| 17.29 | `POST /api/meta/connect/open` | `reauth` | `{expected_wa_number}` | `{open_until, onboard_nonce, connect_url}`. Tech Provider route only. Stores the typed clinic number in `meta_asset(kind=app).extra_json.expected_wa_number`. Makes a single-use 256-bit `onboard_nonce`, stored **hashed** with the session id, expiring at `meta_connect_open_until` (30 minutes) |
| 17.30 | `POST /api/meta/whatsapp/onboard` | session + CSRF (no `reauth`: the nonce carries it) | `{onboard_nonce, code, waba_id, phone_number_id}` from the SPA, relayed from the connect page | `{wa:{phone_display, is_on_biz_app, platform_type}}`. Requires and **consumes** the nonce (same session, not expired). Then, within Meta's 30 s: (1) exchange `code` (`POST /oauth/access_token`, form body, a sensitive call, §7.4); (2) `GET /debug_token?input_token={business_token}` (app token in the header): `granular_scopes` for `whatsapp_business_management` and `whatsapp_business_messaging` must list `waba_id` in `target_ids`; (3) `GET /{waba_id}?fields=id,owner_business_info` must return the clinic's business id (from discovery); (4) `GET /{waba_id}/phone_numbers?fields=id,display_phone_number` must contain `phone_number_id`, and its number must equal `expected_wa_number`. **On any mismatch:** revoke the token (`GET /oauth/revoke`, sensitive), store nothing, answer `422` and audit `wa_onboard_refused` (reason code only). Then it calls `POST /{waba_id}/subscribed_apps`, **does not** register the number, and checks `is_on_biz_app = true` and `platform_type = CLOUD_API`. Audited `wa_onboard`. No `smb_app_data` call unless H8 = share |
| 17.31 | `PUT /api/meta/send-allowlist` | `reauth` | `{recipient: E.164\|thread_id\|null}` | `{allowlist, clears_at}`. Owner acceptance only (§9.6): at most one entry, cleared automatically after 24 h. Audited `meta_send_allowlist_set` (hint only) |
| 17.32 | `POST /api/meta/acceptance` | `reauth` | `{channel}` | `{signed_at}`. Hamza's sign-off of §9.6 for one channel. Clears the allowlist. Audited |
| 17.33 | `PUT` / `DELETE /api/meta/whatsapp/test-number` | `reauth` | `{waba_id, phone_number_id}` | `{status: MetaStatus}`. For the App Review recording only (§9.6 part B step 3): Meta's test number from the production app's API Setup, stored as `meta_asset(kind=waba / wa_phone, mode=test)`, with its token pasted through 17.21 as `wa_business_token`. Removed with `DELETE` once the review is done; never used after the real number is connected |

```ts
interface MetaStatus {
  graph_version: 'v27.0'; send_live_on_server: boolean; acceptance: Record<Channel, string | null>;
  server: { curl: boolean; post_max_size: string; max_allowed_packet: number; finish_request: boolean; memory_limit: string };
  areas: { key: 'app'|'webhook'|'leads'|'whatsapp'|'messenger'|'instagram'|'tokens'|'server';
           light: 'ok'|'warn'|'down'|'off'; label: string; detail: string; fix?: string }[];
  secrets: { key: string; label: string; set: boolean; hint?: string; set_at?: string; set_by?: UserRef;
             check: { status: 'unknown'|'ok'|'warn'|'invalid'; detail?: string; expires_at?: string|null } }[];
  forms: { id: string; name: string; status: string; mode: 'live'|'test'|'ignored'; last_lead_at: string|null }[];
  leads: { last_webhook_at: string|null; last_poll_at: string|null; caught_by_poll_24h: number; last_test?: { at: string; fields: string[] } };
  wa?: { phone_display: string; is_on_biz_app: boolean; last_inbound_at: string|null; last_phone_reply_at: string|null;
         app_sends_month: number;
         delivered_service_month: number;   // from status webhooks: pricing.type free_customer_service + regular, this UTC month
         free_left: number;                 // wa_free_service_per_month − delivered_service_month
         est_cost_pence: number;            // billable=true statuses × wa_service_cost_pence_x100 / 100
         paid_budget_pence: number };
  settings: Record<string, unknown>; version: number;
}
```

**The Embedded Signup page** (Tech Provider route only) lives on its own host, **`https://connect.kirkcaldydental.co.uk/`**, a Hostinger subdomain with its own document root. Lead Desk's `__Host-kd` cookie is host-only, so the page never runs inside a Lead Desk session: Facebook's SDK on it can't call `/api/me` (which returns the CSRF token) or any owner route. It is **static**: `index.html` plus an external `connect.js`, no PHP, so team.kirkcaldydental.co.uk keeps exactly three PHP front controllers.

- **Its `.htaccess`** (in the subdomain's folder; no `<If>` blocks, which aren't reliable on Hostinger's LiteSpeed): `Header set Content-Security-Policy "default-src 'self'; script-src 'self' https://connect.facebook.net; frame-src https://www.facebook.com https://web.facebook.com; connect-src 'self' https://graph.facebook.com https://www.facebook.com; img-src 'self' data: https://*.facebook.com; frame-ancestors 'none'; base-uri 'none'; object-src 'none'"`, `Header set Cross-Origin-Opener-Policy "unsafe-none"` (the page must keep `window.opener` to the SPA and a handle on Facebook's popup), `Referrer-Policy: no-referrer`, HTTPS only, every `.php` denied.
- **The SPA side:** the Settings › Meta connection document must keep its handle on the popup it opens, so `index.html` on team.kirkcaldydental.co.uk changes `Cross-Origin-Opener-Policy` from `same-origin` to `same-origin-allow-popups` (root `.htaccess` and `SecurityHeaders`). Nothing else in the root `.htaccess` changes. **[Check on staging:** the popup sees `window.opener`; if not, stop and revisit before onboarding.**]**
- **The flow:**
  1. Settings › WhatsApp: the owner types the clinic number, presses **[Open the connect page]** (re-auth) → 17.29 → the SPA opens `connect_url` in a popup, passing `app_id`, `config_id` (not secrets) in the URL fragment.
  2. The page calls `FB.init({appId, version: 'v27.0', autoLogAppEvents: false, xfbml: false})`, then `FB.login(cb, {config_id, response_type: 'code', override_default_response_type: true, extras: {version: 'v5'}})`. (v5 has Business-app onboarding on by default. If Meta serves v4: `extras: {featureType: 'whatsapp_business_app_onboarding'}`, with no `sessionInfoVersion` and no `setup`. v2 and v3 were deprecated on 15 Oct 2026.)
  3. Its `message` listener accepts only `event.origin === 'https://www.facebook.com'` or `'https://web.facebook.com'`, `JSON.parse`s the data inside try/catch, and requires `type === 'WA_EMBEDDED_SIGNUP'`. On `event: 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'` it takes `waba_id` and `phone_number_id`; on `CANCEL` it shows "Cancelled at step {current_step}"; on `ERROR` it shows `error_message`.
  4. With the `code` from `FB.login`'s callback, it relays `{code, waba_id, phone_number_id}` with `window.opener.postMessage(data, 'https://team.kirkcaldydental.co.uk')` and closes.
  5. The SPA's listener accepts only `event.origin === 'https://connect.kirkcaldydental.co.uk'`, then posts to 17.30 at once with the nonce.
- **Meta side** (§9.3): Facebook Login for Business › Settings: "Login with the JavaScript SDK" Yes; "Allowed domains for the JavaScript SDK" `https://connect.kirkcaldydental.co.uk` **only**; Enforce HTTPS on; strict redirect-URI mode on; Valid OAuth redirect URI `https://connect.kirkcaldydental.co.uk/`.

`config_id` is not a secret; it is kept as `meta_asset(kind=app).extra_json.config_id`.

### 3.4 Problem codes to add (Problems.php **and** CONTRACT §3)

| Status | `code` | `detail` (shown as is) |
|---|---|---|
| 403 | `signature_failed` | "Signature check failed." (webhook only) |
| 409 | `idempotency_conflict` | "That send key was already used for something else. Nothing was sent." |
| 422 | `sending_off` | "Sending from the app is off." Paid tier used up: "This month's free WhatsApps are used up." |
| 422 | `window_closed` | "Meta's 24-hour reply window has closed. Nothing was sent." |
| 422 | `daily_limit` | "Already messaged today. One message a day." Claude's email pending: "Claude is emailing her today. One message a day." |
| 422 | `not_going_ahead` | "Not going ahead: no messages." |
| 422 | `already_on_list` | "Already on the list: no messages." (the definition is H5) |
| 422 | `house_rules` | "Fix the wording first." (+ `problems`, never echoing a blocked term) |
| 422 | `confirm_needed` | "Check the warning first." (+ `warnings`) |
| 422 | `needs_person` | "Link this chat to someone first." (templates with `{first}`) |
| 422 | `meta_refused` | Meta's refusal in plain words (Appendix D) |
| 503 | `meta_unavailable` | "Can't reach Meta right now. Nothing was sent. Try again later." |

Existing codes reused: `stop_on` (also "Check whether they said stop first" for a stop check), `outside_window`, `not_allowed_now` (Meta's inbox has the thread; Practice Patient → `practice_text`), `version_conflict`, `reauth_required`, `too_large`, `forbidden`.

**Warning codes** (for `confirm`): `cooloff`, `phone_reply_recent` ("Hamza replied from the phone 4 minutes ago"), `unlinked_check` ("I've checked they aren't on Stop, Not going ahead or already on the list"), `unlinked_budget` ("Not linked: we can't see whether they had a message today. Link them first if they're on the list."), `staff_link_name` ("Linked by hand: check this is {name} before using their name."), `name_match` (a stopped, lost or registered record with a similar name), `asked_about_private` ("Only if they asked about private treatment"), `checking_phone` ("Checking the clinic phone… try again in a minute." — this one can't be ticked, only waited out).

### 3.5 What a send does (`ChatSend::send`)
1. In a transaction:
   - lock the thread (`FOR UPDATE`) and check its `version`;
   - resolve the text through `Templates::renderForChat($tpl, ?$lead, $ctx)`. With `$lead === null` it allows only `{me}` and `{approved_answer}`; any other `{…}` field → `needs_person`. `{me}` = the sender's first name. Own words if `chat_own_words` allows;
   - run the gate (§5);
   - insert `chat_message(direction = out, source = app, status = sending, client_key, sent_by_user_id, confirm_codes, text_hmac)`;
   - if `cancel_claude_email` was sent and allowed (§5.1 #10), cancel that outbox item in the same transaction;
   - commit.
2. `ignore_user_abort(true)`, then, **outside** the transaction, call Graph through `SendGuard`:
   - WhatsApp: `POST /v27.0/{phone_number_id}/messages`, body `{"messaging_product":"whatsapp","recipient_type":"individual","to":"+447700900123","type":"text","text":{"body":"…","preview_url":false},"biz_opaque_callback_data":"<chat_message.public_id>"}`. With no phone number, send `"recipient":"GB.…"` (BSUID) instead of `to`.
   - Messenger: `POST /v27.0/{page_id}/messages`, body `{"recipient":{"id":"<PSID>"},"messaging_type":"RESPONSE","message":{"text":"…","metadata":"kd:<public_id>"}}`.
   - Instagram: the same endpoint, with the IGSID as recipient and text of 1000 bytes or less (no `metadata`).
   - Headers: `Authorization: Bearer <token>`, `Content-Type: application/json`. Query: `appsecret_proof=hash_hmac('sha256', token, app_secret)` (scrubbed from any log).
   - Timeouts: connect 5 s, total 10 s.
3. Results:
   - **Success:** `status = accepted` (WhatsApp; status webhooks move it to sent, delivered, read) or `sent` (Messenger/IG), with `external_id_hmac` and `external_id_enc` stored. Thread `last_outbound_at` and state `answered`. Then `Leads::update($lead, Leads::contactSet($lead, $channel), 'chat_send')` (the cool-off; `contactSet` only returns the columns), `Activity::add(kind whatsapp|messenger|instagram, template_key, external_ref = HMAC hex, meta {chat_message_id, source: app})`, and `Audit::record('chat_send', …)` with ids, channel, template key, `own_words`, `confirm_codes` and length (**never the body**).
   - **Meta refuses** (a 4xx with a Graph error): `status = failed`, `error_code`, `422 meta_refused` in plain words, built only from `error.code`, `error_subcode` and `fbtrace_id`. Window errors map to `window_closed`.
   - **Timeout or no answer:** `status = unknown`, a `chat_check_phone` flag ("Check the clinic phone: did this message go?"). **Never resent automatically.** A later status webhook or echo carrying our `biz_opaque_callback_data` / `metadata` resolves it. The message still counts for L8.
   - **The request never left** (DNS or connect failure): `status = failed`, `503 meta_unavailable`. Staff may press Send again.

---

## 4. Cron jobs (Hostinger)

Hostinger has cron and no long-running processes. **No new hPanel cron line is added.** Hostinger's Single plan allows at most two cron jobs (Premium and above: unlimited), and Lead Desk already uses both (`minute`, `daily`); DEPLOY.md's one-off migration cron also needs a free slot. Instead:

- `cron.php minute` runs the core `Jobs::minute()` **first**, under its existing lock, and logs it, exactly as today, so R11/R5 are never delayed.
- Then it tries a **non-blocking** `flock` on `storage/cron-meta.lock`. If it gets it, it runs `Meta\Jobs::minute()` with its own budget: stop at **50 s counted from the start of the process**. If the lock is held (a slow Meta run), it skips. `cron.php daily` instead **waits up to 3 minutes** for that lock (the minute part stops within its budget plus HTTP timeouts), so the daily purges are never skipped for the day without a word; if it still can't get it, it logs `cron_meta_daily_skipped` (built 15 Nov, review fix).
- **Each step of `Meta\Jobs::minute()` runs on its own** (erasure sweep, sign-ups, poll, health, sheet check, lead-quality scan, lead-quality send): one that throws is logged (class and place only), raises one `meta_down` flag (`job_error`, cleared after a clean minute) and the steps after it still run. Inside the sign-ups step, **each intake row is on its own too**: an unexpected error fails that row with `error:<Class>` and the usual backoff (and `leads_failing` after 8 tries), so one odd sign-up can't hold back the rest (built 15 Nov, review fix).
- `cron.php meta` stays as an optional separate entry point for Premium+ plans. Note the plan limit in DEPLOY.md and here.
- The run logs counts only. `KD_TEST_NOW` works as for the other jobs. Job timers live in `meta_job` (§2.1).

### 4.1 Every minute (`Meta\Jobs::minute`)
1. **Drain `meta_event`**:
   - lease up to 200 rows, `status IN ('new','failed') AND next_try_at <= now`, `ORDER BY FIELD(field,'messages','smb_message_echoes','statuses'), event_at, id`; within an identity, `system` messages `user_changed_number` / `user_changed_user_id` go before its other messages;
   - process each through `Meta\Events::dispatch(object, field)` (Appendix B), in its own transaction;
   - success → `done`, `payload_enc = NULL`;
   - failure → `failed`, backoff of 1, 5, 15, 60, 240 min, then every 6 h. After 8 tries → `dead` plus a `meta_down` flag (dedupe `events_dead`).
   - Leadgen receipts are already `done` (§3.1.2 step 6): the leads themselves are fetched in step 2.
2. **Lead fetches**: `meta_lead_intake` rows `queued`/`failed` that are due, for a Live or Test form of the known Page → `GET /{leadgen_id}` → `Signups::withLock(upsert)`. Backoff as above. `100/33` twice → `gone`. When `meta_leads_live` is switched on, `held` rows under 90 days old become `queued`.
3. **Safety poll** when `meta_job.poll.next_at` is due (every `meta_poll_minutes`, default 5), for each form whose mode is `live`:
   - `GET /v27.0/{form_id}/leads?limit=100&fields=…&filtering=[{"field":"time_created","operator":"GREATER_THAN","value":<unix(high_water) − 900>}]` (URL-encode the JSON);
   - next pages: `Graph` rebuilds the same request with `after={paging.cursors.after}`, at most 5 pages. **Never request `paging.next`**: it is a URL Meta builds and can carry the token;
   - for each lead: upsert `meta_lead_intake` with `via` including `poll` (unless it is `erased`). If the row is new, it is processed **with the lead already fetched**, with no second GET.
   - Raise `poll_high_water`.
   - Throttling: read `X-Business-Use-Case-Usage`. If any `call_count`, `total_time` or `total_cputime` is 75% or more, skip until `estimated_time_to_regain_access`. On **80005**, back off the same way.
   - After an outage, the first run looks back from `high_water − 900` whatever the gap. Meta keeps leads downloadable for about 90 days. The poll's own items are not subject to the webhook's 8-day freshness bound.
4. **Unknown sends**: `chat_message` rows `sending` for more than 2 min → `unknown` plus `chat_check_phone`.
5. **Media** (only with B6): forget media ids older than 6 days (Meta's last 7).

### 4.2 Every 5 minutes inside `Meta\Jobs::minute`
- WhatsApp window sweep: move threads whose `window_closes_at` has passed to show "closed" (cheap, no Graph call). The sweep never extends a window.

### 4.3 Hourly health (`meta_job.health`)

Every call here carries the app token as `Authorization: Bearer {app_id}|{app_secret}` where an app token is needed, never in the query (§7.2).

| Check | Call | Light / flag |
|---|---|---|
| System user token | `GET /v27.0/debug_token?input_token={token}` (app token in the header) | `is_valid`, expiry as chosen in H19, scopes ⊇ the phase's list (§7.3). Otherwise `tokens: down` + `meta_down` (dedupe `token`) |
| Page token | the same, plus `type = PAGE` | If invalid: re-derive with `GET /v27.0/{page_id}?fields=access_token`, then flag if that fails |
| "Require app secret" is on | one cheap call **without** `appsecret_proof` (the fake server simulates the refusal) | It must be refused. If it succeeds → `tokens: warn` "Turn on Require app secret in the Meta app (Settings › Advanced)" |
| Server IP allow-list (optional) | – | If Meta answers the IP-restriction error, `tokens: down` "Meta is refusing this server's address. Check the app's Server IP allowlist" |
| Page subscription | `GET /v27.0/{page_id}/subscribed_apps` | Our app missing, or fields short → **re-POST the full list** (safe: it messages no one), audit `meta_resubscribe` as system. Flag if the re-POST fails. Messenger unsubscribes an app after 1 h of webhook failures |
| App subscriptions | `GET /v27.0/{app_id}/subscriptions` (app token in the header) | `page`, `instagram` and `whatsapp_business_account` `active: true`, with the fields in Appendix A (WhatsApp: `messages`, `smb_message_echoes`, `account_update`) |
| Webhook silence | local | The poll found leads the webhook never sent in the last 24 h → `leads: warn` "The 5-minute check caught 2 sign-ups the instant link missed" |
| Lead access | `GET /v27.0/{page_id}?fields=has_lead_access.user_id({system_user_id}).app_id({app_id})` (daily, or after a 100/33 or 103) | `can_access_lead false` → `leads: down` with `failure_resolution` text |
| WhatsApp number | `GET /v27.0/{phone_number_id}?fields=is_on_biz_app,platform_type,status,quality_rating,whatsapp_business_manager_messaging_limit` | `is_on_biz_app false` or not `CLOUD_API` → `whatsapp: down`, sends blocked. **This check is the only thing that turns the WhatsApp light back to `ok` and unblocks sends.** An `account_update` saying PARTNER_ADDED or ACCOUNT_RECONNECTED doesn't: it only runs this check at once |
| WhatsApp subscription | `GET /v27.0/{waba_id}/subscribed_apps` (business token) | Re-POST if missing |
| Instagram link | `GET /v27.0/{page_id}?fields=instagram_business_account` | Missing → `instagram: down` |
| `send_live` watch | local: `meta.send_live` and the allowlist hash vs `meta_job.send_live_seen` | On any change: audit `meta_send_live_changed` (system) and a Needs-you flag "Sending on the server was switched on/off at 14:05" |
| Automatic replies seen | local (§5.5) | `meta_down` flag (dedupe `auto_replies`) |

### 4.4 Daily (added to `Jobs::daily`, 07:30)
- **Purges** (each audited as `chat_purge` / `meta_purge` with counts only):
  - `meta_event`: `done`/`ignored` rows older than 30 days are deleted (never sooner than 9 days, so a replay inside Meta's 7-day retry window still hits its dedupe key); `failed`/`dead` payloads older than 7 days are nulled.
  - `meta_lead_intake`: rows older than 120 days (so `erased` rows stay well past Meta's ~90 days). If an erased person's tombstone still holds the id, the minute sweep writes the `erased` row again (ids only).
  - `meta_capi_event` (§11): **sent rows are kept as long as the person is** (they hold only Meta's id and the stage, and they are what keeps each stage to once: Meta drops repeats for about 48 hours only); erasure deletes them. Cancelled and dead rows go after 30 days, except `too_old` ones (kept so a later scan doesn't queue them again).
  - Media cache files older than 24 h (B6).
- **Chat retention** (§7.6): unlinked threads quiet for `chat_unlinked_retention_days` → messages deleted, identity reduced to a suppression tombstone if it has `stopped_at`, else deleted.
- **Token expiry and refresh (H19):** with 60-day tokens, at about 50 days the job refreshes the system-user token (`GET /oauth/access_token?grant_type=fb_exchange_token…`, a sensitive call), stores the new one, re-derives the Page token, then revokes the old one with `GET /oauth/revoke`; audited `meta_token_refresh` (hints only). If refresh fails, or any `expires_at` is within 14 days → `meta_down` (dedupe `token_expiry`). With "Never" tokens: a yearly rotation reminder.
- **Graph version:** once Meta publishes v27.0's end date, warn 60 days before it. Also remind the owner, until it is done, that `leads/meta-leads.gs` still calls **v21.0: after 21 Jan 2027 Meta silently runs the script on a newer version (v22.0). Update it to v27.0 before then so nothing changes without us knowing.**
- **WhatsApp phone-app reminder:** at 10 days with no phone-app echo (`last_echo_at`), an owner flag: "If you haven't opened WhatsApp Business on the clinic phone lately, open it today: Meta disconnects it after about 14 days." Cleared by any echo. At 25 days, a reminder to open each linked WhatsApp Web/Mac device (Meta unlinks companions after about 30 days, `COMPANION_INACTIVITY`). Weekly: "Check Settings › Linked devices on the clinic phone: only the devices you expect."
- **Keep the app active:** the poll's Graph calls do this. Meta invalidates every token after 90 days with no calls, logins or webhooks.

---

## 5. Send rules (enforced on every outgoing message)

`ChatSend::gate($thread, $text, $user)` runs on preview (to fill `reasons`) and again inside the send transaction. Like `Outbox::recheck`, the server decides, whoever asks. Each refusal stops the send with the code shown. "Same number" below means: every live lead (`erased_at IS NULL AND merged_into_id IS NULL AND is_practice = 0`) with `phone_hmac = :h OR alt_contact_phone_hmac = :h`, where `:h` is the identity's `wa_phone_hmac`, plus `Rules::sameContact()` of the linked lead.

### 5.1 The gate, in order

| # | Check | Refusal | Owner override? |
|---|---|---|---|
| 1 | `meta.send_live === true` (secret.php) **and** `meta_send_enabled` **and** channel in `meta_send_channels` **and** the channel's asset light is `ok` or `warn` (never `down`, `off` or `unknown`; e.g. offboarded). WhatsApp also: this UTC month's delivered service messages (from status webhooks) are below `wa_free_service_per_month`, or `wa_paid_budget_pence > 0` and `est_cost_pence` is below it (H21) | `sending_off` | No |
| 2 | **SendGuard** (§7.4): env is production and `app_url`'s host is `team.kirkcaldydental.co.uk`; off production only `FakeTransport` exists. Until the channel is signed off (`meta_acceptance_signed`), only the owner may send on it, and only to the `meta_send_allowlist` entry | `sending_off` | No |
| 3 | The Practice Patient | `not_allowed_now` + `practice_text` | No |
| 4 | **Do-not-contact.** Refuse on WhatsApp if **any** of these is true, linked or not: (a) `chat_identity.stopped_at`; (b) any same-number lead has `stop_all` or `stop_whatsapp`; (c) for the linked lead, `Leads::anyStop($lead)`, or `Rules::sameContact($lead)['stopped_all']`, or `'whatsapp'` in `sameContact($lead)['stops']`; (d) any other `chat_identity` linked to the same lead has `stopped_at`; (e) `stop_check_at` is set ("Check whether they said stop first", §5.4). Messenger/IG: (a), (c), (d), (e) | `stop_on` | No (Hamza unstops first, CONTRACT 9.x, re-auth) |
| 5 | **Not interested:** the linked lead's stage is `lost` (any reason), or any same-number lead is `lost` for a reason other than `duplicate` | `not_going_ahead` | No |
| 6 | **Already registered** (H5; proposed: stage `complete` or `booked`, or tag *Registered*), on the linked lead or any same-number lead | `already_on_list` | **No** |
| 7 | 08:00–21:00 Europe/London on the server clock (`CallingWindow::isOpen`, L2) | `outside_window` | No |
| 8 | **Meta's window:** `now < window_closes_at − 2 min` (§5.2) | `window_closed` | No (Meta enforces it anyway) |
| 9 | **Meta's inbox holds the thread** (Messenger/IG standby, `inbox_owned`) | `not_allowed_now`, "Being answered in Meta Business Suite" | No |
| 10 | **One message per person per day** (§5.3). First, `MetaInbox::drain(max 20, 2 s)` limited to `field IN ('smb_message_echoes','messages')` for this phone number or Page; if any such event is still `new`/`processing` and under 2 min old → `confirm_needed` `checking_phone`. Then: if `ContactBudget::usedToday() >= 1` → `daily_limit`. If this person (same-contact included) has a `send_email`/`send_text` outbox item that is `claimed`, or `queued` with `not_before` today → `daily_limit` ("Claude is emailing her today"), unless the request carries `cancel_claude_email: true`, which cancels that item in the send transaction | `daily_limit` / `confirm_needed` | Only if H20 allows it |
| 11 | **Template rules.** Approved only (`status = approved`), and only the chat set (§2.4): CH3 only with **no linked person**; CH4 only when linked and `Household::complete` is false; CH5 and W6 need an approved `answer_key`; Q_OTHER only while `chat_reply_exemption` is on; Q_PRIVATE needs `asked_about_private`. `{first}` needs a linked person (`needs_person`). **Unlinked Messenger/IG threads:** only CH3 and CH5, and only with the `unlinked_check` tick plus `unlinked_budget`. **Linked by hand:** the first `{first}` send needs `staff_link_name`. A name suggestion matching a stopped, lost or registered record needs `name_match` | `needs_person` / `not_allowed_now` / `confirm_needed` / `400` | No |
| 12 | Own words only if `chat_own_words` allows this user | `forbidden` | – |
| 13 | **House rules.** Templates: `HouseRules::check` on the **literal** body (and for CH5/W6 on the chosen Q_* body literally), then on the rendered body ignoring `dates` where it comes from merge values (the test_70 rule: `{callback_when}` "on Tuesday at 17:30" and names such as April or June are exempt). Own words: the full check on the final text with use key `own_words`, **plus `HouseRules::CHAT_EXTRA`** (below), and `private` is flagged unless `confirm` includes `asked_about_private`. Covers dates and months, opening-date phrases, banned NHS and registration wording, NHS wording other than "new NHS dental practice, opening soon", "text us", prices, **blocked names (server-side, never echoed)**, and length: **600 characters on every chat channel**, and also **1000 bytes or less on Instagram** | `house_rules` | No |
| 14 | Warnings needing a tick (`confirm`): the 3-hour cool-off (`Leads::cooloffUntil`; not raised when the patient wrote after our last contact, as D9 says); `phone_reply_recent`; and the ticks named in #10–#13 | `confirm_needed` | – |

**`HouseRules::CHAT_EXTRA`** (own words only; each adds code `banned`, `dates` or `blocked_name`; every pattern has a test_93 case):
```
/\btak(e|es|ing)\b[^.!?]{0,20}\bon\b[^.!?]{0,20}\bpatients?\b|\btake (you|them|your family) on\b/i      banned
/\bregist(er|ers|ered|ering|ration)\b/i                                                               banned
/\b(limited|few|last|remaining)\s+(places|spaces|spots|slots)\b|\b(places|spaces|spots|slots)\s+(are\s+)?(limited|filling|going)\b|\bdon'?t miss out\b/i   banned
/\bfirst[\s-]+(come|served)\b/i                                                                       banned
/\b(next|this|in a|in two|in a few|in \d+)\s+(weeks?|months?|years?|fortnight)\b|\bnew year\b|\b(spring|summer|autumn|winter|christmas|easter|hogmanay)\b|\bany day now\b/i   dates
/\b(our|the)\s+other\s+(practices?|clinics?|surger(y|ies))\b|\bsister\s+(practice|clinic)\b|\bpart of (a|the|our) group\b|\bour (practices|clinics|branches)\b/i   blocked_name
```

**Never auto-reply.** No code path outside `ChatController::replies*`, `phoneRoute` and `markRead` calls `ChatSend`, and the caller must be a `user` actor. No rule, cron job or webhook handler sends, marks read or shows typing. Lint checks this (§8.3).

### 5.2 Meta's reply window
- **WhatsApp (coexistence):** `window_closes_at = GREATEST(window_closes_at, message.timestamp + 24 h)`, using **Meta's timestamp**, never the time we received it.
  - Only inbound `messages` count. Echoes, history and our own sends don't.
  - An inbound whose `(channel, external_id_hmac)` already exists is a complete no-op: no state, unread, activity, window or STOP change.
  - The window only opens with a message sent **after onboarding**.
  - Phone-app replies are outside Meta's window rules and stay free. The phone route is offered only when the gate's own checks pass (§3.2 `phone_url`).
  - No WhatsApp *template* messages in v1 (they are paid and need Meta approval; H6).
- **Messenger / Instagram:** 24 h from the last inbound message, postback, reaction or referral.
  - The "up to 7 days after a click-to-Messenger ad" window and the `HUMAN_AGENT` tag (7 days) are **not used** in v1 (H14).
  - Never `messaging_type: UPDATE`, never other tags.
- A **lead-form sign-up opens no window** on any channel. The app can't start a chat with a form sign-up; she must message first.

### 5.3 One message per person per day (L8)
`ContactBudget::LIMIT = 1` (a constant, not a setting). `ContactBudget::usedToday($lead)` counts outgoing **messages** on today's London date. "Person" means:
- the lead;
- every live lead with the same `phone_hmac`, `alt_contact_phone_hmac` or `email_hmac` (as `Rules::sameContact`);
- every chat identity linked to them.

**Unlinked threads:** a WhatsApp identity with `wa_phone_hmac` counts across every live lead with that number (main or alt) plus the identity's own messages. An unlinked Messenger/IG thread counts its own messages and needs the `unlinked_budget` tick: "Not linked: we can't see whether they had a message today. Link them first if they're on the list."

What counts:
- `chat_message` out with `status NOT IN ('failed')` and source `app`, `phone_app`, `meta_inbox` or `other_app` (so a reply Hamza sent from the phone counts, and so would any automatic reply Meta sent);
- `activity` rows of kind `whatsapp`, `email`, `text`, `messenger`, `instagram` that record a send by staff or Claude (confirmed `wa.me` sends, Claude's emails);
- the opener: `first_email_sent_at` or `text_sent_at` falling on today.

Calls don't count.

**Enforced everywhere Lead Desk sends or prepares a send**, not only in ChatSend:
1. **`Outbox::recheck`** (CONTRACT 12.2.7): for `send_email` and `send_text`, including C1, if `ContactBudget::usedToday($lead) >= 1`, defer `not_before` to the next 08:00 Europe/London. Never cancel. Add "one message a day (L8) → deferred" to 12.2.7's re-check list.
2. **`MessageController::whatsapp` / `email`** (the `wa.me` and `mailto` flows): refuse with `422 daily_limit`, with the same override rule as chats (none unless H20).
3. **Add someone from a chat** (17.7): `opener_by_chat = true`, so no C1 is queued and the text slot is cancelled: the chat reply was her first contact.
4. **ChatSend** gate #10, including the "Claude is emailing her today" refusal.

**"Someone who wrote to us today"** (only matters if H4 amends L8): an inbound `chat_message` with `source = patient`, `type IN ('text','image','audio','video','document','button','interactive')`, on today's London date and after our last outbound to that person. Reactions, referrals, postbacks and receipts never count.

- **With `chat_reply_exemption` on (H4 amends L8)**, an app reply to someone who wrote to us today doesn't count, up to 3 replies a day. Anything we start still counts. The exemption never covers Claude's outbox or the opener.
- **Owner override:** none by default. Only if Hamza chooses one under H20, recorded in DESIGN §7.1 as an amendment to L8: route 17.10, `chats.override` and re-auth; a reason of 5 to 190 characters (encrypted `note`); stored on `chat_message.override_by_user_id`, audited `chat_send_override`; shown on the timeline as "Second message today (Hamza: '…')"; it overrides **only** `daily_limit`.

### 5.4 Inbound safety
- **Duplicates and replays:** an inbound whose `(channel, external_id_hmac)` already exists changes nothing (§5.2).
- **Exact STOP:** an inbound matching `^\s*(stop|stop all|unsubscribe|stop messaging me)\s*[.!]*\s*$` (case-insensitive) sets `chat_identity.stopped_at`, sends nothing back, and:
  - **WhatsApp with a phone:** `Stops::set($l, ['all'], 'whatsapp', 'Said STOP in WhatsApp')` on **every** live lead whose `phone_hmac` or `alt_contact_phone_hmac` matches (one Stop per person, L1), audited as system, with a timeline row on each. With no matching lead, `stopped_at` alone holds, and `Rules::sameContact` also reads stopped `chat_identity` rows by `wa_phone_hmac`, so a later sign-up with that mobile is **born stopped**. Audited `chat_stop_set` (identity public id, channel) as system.
  - **Linked Messenger/IG:** `Stops::set` on the linked lead (`stop_how` messenger/instagram).
  - **Unlinked Messenger/IG:** a `chat_stop_check` flag, "Someone said STOP in Messenger/Instagram and isn't linked to anyone: link them", and the Stop is applied when the thread is linked (17.5).
- **Might be a Stop:** a second, case-insensitive pattern matched anywhere in the message: `\b(stop|unsubscribe|opt ?out|remove me|take me off|delete my (details|number|data)|(no longer |not )interested|leave me alone|don'?t (contact|message|text|call) me( again)?|no more (messages|texts))\b`. A match (that isn't an exact STOP) sets `chat_identity.stop_check_at` and shows an amber **"Might be a Stop: check"** on the thread. The gate refuses sends with `stop_on` ("Check whether they said stop first") until staff press **[They said stop]** (`Stops::set`) or **[Not a stop]** (audited `chat_stop_cleared`), via 17.15. "not interested" also offers [Not going ahead].
- **Stopped or Not-going-ahead people:** their threads never enter `waiting` or the badge. An inbound from them is stored, the thread shows "Stop is on: no reply" (or "Not going ahead: no reply") and is marked handled by system. A `phone_app` or `meta_inbox` echo to a stopped or lost person raises a flag (`chat_stop_check`, dedupe `stop_breach`): "A message went to someone with Stop on, from the clinic phone at 14:05."
- **Everything else** that is inbound moves the thread to `waiting` and adds an `activity` `reply` row (actor `patient`, `external_ref` = the message's HMAC hex, so `uq_activity_ext` dedupes it). The body is **not** copied into `activity.text_enc`; it lives once, in `chat_message`.
- **No next step is changed automatically.** The Chats tab is the queue, and Today shows "Chats waiting: 3".
- **Referral data** from click-to-WhatsApp/Messenger ads is reduced to `source_type`, `source_id` and `headline` (§2.2) and shown as "From the ad 'Join our waiting list'".

### 5.5 Meta's own automatic replies
The WhatsApp Business app's greeting and away messages, Meta Business Suite's instant replies, away messages and FAQs, comment auto-replies, and Business AI on the Page, Instagram and WhatsApp all send wording nobody checked, and their echoes count toward L8 (an away message at 21:05 uses up the next morning's real reply). Business AI replies are also billed. So:
- §9.1 switches them all off, and §9.3 checks again just before coexistence goes live. Any automation Hamza wants to keep must use an approved template body that passes `HouseRules::check`.
- **Detector (hourly):** if the same echo `text_hmac` goes to 3 or more different people in a day, each within 10 s of their inbound, raise a `meta_down` flag (dedupe `auto_replies`): "Automatic replies seen. Check that greeting, away and instant replies and Business AI are switched off."

---

## 6. Screens

All copy follows DESIGN §12.1:
- sentence case, 24-hour times, "Mon 16 Nov";
- one gold button per screen;
- a button disabled by a rule says why;
- patient words in italic;
- status = glyph + word, never colour alone (§11.5);
- **"Chats" and "Messages", never "inbox" or "conversations"** on screen.

The bundle stays under 80 KB gzipped: lazy-load the Chats and Meta screens with a Vite dynamic import.

### 6.1 Messages › Chats (the Inbox screen)

**Tabs:** Replies to check · **Chats (3)** · WhatsApps to confirm · Bounced emails · Templates · What to say. Route `#/messages/chats` and `#/messages/chats/{thread_id}`.

**Desktop (≥ 1280px)**
```
CHATS   [Waiting 3] [Not linked 1] [All] [Handled]      WhatsApp · Messenger · Instagram (chips)
┌────────────────────────────────┐┌──────────────────────────────────────────────────────────────┐
│ ◉ Morag Baird        WhatsApp  ││ Morag Baird · WhatsApp · 07700 900123        [Open Morag]    │
│ "Is it NHS for kids too?"      ││ Linked by mobile number · Not them? Unlink                   │
│ waiting 25 min · 13:40         ││ Reply window: open until 13:40 tomorrow · Messages today: 0/1 │
├────────────────────────────────┤├──────────────────────────────────────────────────────────────┤
│ ○ WhatsApp: Ewan K  Not linked ││            13:38  "Hi, I signed up last week."   (italic)     │
│ "Do I need to leave my…"       ││            13:40  "Is it NHS for kids too?"      (italic)     │
│ waiting 1h 05m                 ││  13:44  Sent from the clinic phone ✓✓ Read                    │
├────────────────────────────────┤│         "Yes, we're a new NHS dental practice opening soon."  │
│ ● Fiona L         Messenger    ││──────────────────────────────────────────────────────────────│
│ answered from Business Suite   ││ Quick replies: [Is it NHS?] [When do you open?] [Does this   │
│                                ││ register me?] [Can my family join?] [Details, please]        │
└────────────────────────────────┘│ ┌ Own words (checked against the house rules) ─── 0/600 ┐     │
                                  │ └───────────────────────────────────────────────────────┘     │
                                  │ Preview bubble …                                              │
                                  │ [ Send from the app ] (gold)  [ Open on the phone ]  [ Done ]  │
                                  │ [ Got details ]  [ Add someone ] (not linked)                  │
                                  └──────────────────────────────────────────────────────────────┘
```

**Phone (390px):** the list is full screen; tapping a row opens the thread full screen, with the composer as a bottom sheet. Back returns to the list.

**Rows**
- Glyph: ◉ waiting · ● answered · ✓ handled · ▲ "Might be a Stop".
- The name, or "WhatsApp: {profile name}" / "Instagram: @username" when not linked.
- One line of the last message (≤ 80 characters, italic for the patient).
- "waiting 25 min", counted in contact hours, as Replies to check (DESIGN §4.10.1).
- Channel word.
- "Not linked" in a slate outline.

**Thread**
- Patient bubbles left, italic.
- Ours right, each with its source: "Sent from the app · Amy", "Sent from the clinic phone", "Sent from Meta Business Suite".
- Status words: Sending… · Sent ✓ · Delivered ✓✓ · Read ✓✓ (in ink) · Failed ■ "{reason}" · "Not sure it went ▲, check the phone".
- Media shows as "Photo (see it on the clinic phone)", unless B6 is on.
- Unsent or deleted: "Message deleted by the sender".
- Edited: "edited".
- An inbound of `type: unsupported`, or with any `errors[]`: "A message arrived that the app can't show. Check the clinic phone." (the code is stored).
- **Stop is on** (any Stop from §5.1 #4): the composer is replaced by "Stop is on: no reply." No phone button.
- **Might be a Stop:** an amber strip, "This message might mean stop. Check before replying." [They said stop] [Not a stop] (and [Not going ahead] when it says "not interested").

**Window banner**
- "Reply window: open until 13:40 tomorrow"; it turns burnt orange in the last 2 h.
- When closed: "Meta's 24-hour reply window has closed. Nothing was sent." [Open on the phone] shows only when the phone route is allowed (below).

**Composer**
- **Quick replies** are approved templates only, as chips with the rendered preview: CH3 (unlinked only), CH4 (linked, details not complete), and the approved answers through CH5 (or W6 for a linked person). "Does this register me?" is CH5 + Q_REGISTER. "Something else" (Q_OTHER) is hidden while the reply exemption is off. W1, W2, W4 and W5 are not offered here.
- **Own words** (if allowed):
  - the live house-rules underline: a 2px red wavy line with the reason under the field (DESIGN §4.10.3);
  - a server check on preview, so blocked names and the chat-only patterns are caught, and the reply only says "This mentions a name we don't use";
  - a counter "0/600".
- **Send from the app** is the one gold button. It is disabled with the first reason (for example "Already messaged today. One message a day.", "Stop is on", "Messages open at 08:00", "Sending from the app is off", "This month's free WhatsApps are used up").
  - Warnings open a confirm sheet, for example "Contacted 1h ago. Still send?" [Send anyway] [Cancel]. On an unlinked Messenger/IG thread the sheet asks for the tick "I've checked they aren't on Stop, Not going ahead or already on the list". On "Claude is emailing her today" it offers [Cancel Claude's email and send this instead].
  - If (and only if) H20 allows an override, the owner sees "Send a second message today…" (reason, then re-auth).
  - The browser makes one `client_key` (ULID) per press-and-confirm.
- **Open on the phone** (WhatsApp only, free) shows **only when gate checks 3, 4, 5, 6, 7 and 10 pass** (Practice Patient; Stop, same number included; Not going ahead; already registered; 08:00–21:00; one a day). Otherwise it is hidden and the first reason shows instead.
  - **Linked:** goes through the existing person-page WhatsApp flow (`POST /api/leads/{id}/whatsapp`): an approved template with the text filled in, then the "Sent?" answer. The echo auto-confirms it (B7).
  - **Unlinked:** `wa.me/{number}?text=…` with the previewed, checked text (17.16). The pending row shows "Opened on the phone · not confirmed yet" until the echo arrives.
- **Mark read on WhatsApp** (only if H9 is on): a plain button; nothing is marked read by opening a thread.
- **Done, nothing needed** → handled.

**Taking details straight into Got details**
- [Got details] opens the existing Got details sheet (DESIGN §4.5) for the linked person.
- On desktop the thread stays visible to its left. On the phone, a "From the chat" strip above the form shows the patient's last 5 messages read-only, so details can be copied across. **No automatic parsing.**
- The save uses the existing details flow, with source `whatsapp` / `messenger` / `instagram`, so R3/R8/R20 run as today.
- After the save: "Remove these details from the chat copy?" [Remove] nulls `body_enc` on the messages staff tick (audited `chat_body_removed`; the thread shows "Details moved to the person's record").
- [Add someone] (not linked) opens Add someone pre-filled with the profile name and WhatsApp number, with the required tick **"They asked to join the waiting list"**. Saving creates the person, links the chat (17.7) and opens Got details.

**Linking:** [Link to someone] opens the People search sheet, with suggestions on top ("Same mobile: Morag Baird", "Similar name: …"). A suggestion that is stopped, Not going ahead or already registered shows that in words and needs a tick before linking (17.5).

### 6.2 Person page and shell
- **Person page:** a **Chats** section under the timeline ("WhatsApp · waiting 25 min · [Open chat]"), shown only to users with `chats.read`. On the phone it is `?tab=chats`. Timeline rows: "WhatsApp reply", "WhatsApp sent from the app · Amy", "WhatsApp sent from the clinic phone".
- **Shell:** the Messages nav badge = `replies_to_check + chats_waiting`. Today gets a "Chats waiting" count. Overview "Needs you" lists `meta_down` and `chat_stop_check`.

### 6.3 Settings › Meta connection (owner)
Route `#/settings/meta`, a tab after "Claude & API". Lights use the §11.5 glyphs:
- ● green "Working"
- ▲ burnt orange "Needs a look"
- ■ red "Not working"
- ○ slate "Not set up" / "Off"

```
META CONNECTION                                             Graph API v27.0
● Server              cURL ✓ · post_max_size 8M ✓ · max_allowed_packet 16M ✓ · finish_request ✓
● App and webhook     Last event 14:02 · 0 failed signature checks today · 0 unknown-asset events
● Instant sign-ups    Page subscribed · last sign-up 13:55 · last 5-minute check 14:00
                      The 5-minute check caught 0 sign-ups the instant link missed (24 h)
                      Forms: Waiting list form (3049644222050365) [Live ▾] · TEST form [Test ▾]
                      Last test sign-up 11:20 · fields found: name, phone, email, postcode
                      Welcome text and email: sent by the sign-up sheet (not by Lead Desk)
○ WhatsApp            Not connected · [How to connect]
○ Messenger           Off
○ Instagram           Off
● Keys                App secret ✓ set 14 Nov by Hamza · System user token ✓ ends 13 Jan (renews itself) · 8 permissions ✓
                      Require app secret: on ✓   [Replace] [Remove]   Verify token: [Make a new one]
SWITCHES              Instant sign-ups [On]   Chats: WhatsApp [Off] Messenger [Off] Instagram [Off]
                      Send from the app [Off]  (also off on the server: secret.php)
                      One message per person per day: 1 (fixed) · Replies to someone who wrote today count: Yes
OWNER TEST            Not signed off · Test recipient: none   [Set my number] (§9.6)
THIS MONTH (WhatsApp) Sent from the app 12 · delivered service messages 12 · 988 free left · about £0.00 so far
                      Paid WhatsApps after the free 1,000: £0 (app sends stop)  [Change]
```

- **Key fields:**
  - password-type input, then [Save] (re-auth) → "Saved · ends …a9F2";
  - **never** shows the value again, and there is no "show" button;
  - helper text: "Paste it here only. Never send it by email, WhatsApp or chat, not even to Claude."
- **[Make a new one]** shows the verify token once, with [Copy].
- **Fixes** show under any red or orange light, in plain words, for example: "The system user token has lost 'leads_retrieval'. Make a new token (Meta Business Settings › System users) and paste it above."
- **Reception** doesn't see this tab.

---

## 7. Security and privacy

### 7.1 Webhook
- Every POST: HMAC-SHA256 over the raw body with the app secret, compared with `hash_equals`. Bad, missing or malformed → `403`. A valid signature is never rate-limited.
- Content-Type and signature header are checked before the body is read; per-endpoint caps (1 MiB Page/IG, 4 MiB WhatsApp).
- **Known assets only** (§3.1.2 step 6): a signed event for an unknown Page, IG account, WABA, phone number or form is stored as `ignored` with no payload and makes no Graph call. This matters once the app is a Tech Provider app: Meta then sends `account_update` and messages for **any** WABA onboarded through the app's Embedded Signup configuration.
- **Replays:** X-Hub-Signature-256 has no timestamp or nonce. Items older than 8 days or more than 10 minutes in the future are ignored; dedupe rows are kept ≥ 9 days; a duplicate inbound is a no-op; webhooks can only lower an asset's status (§4.3).
- Verify token: random and compared in constant time.
- No session, CSRF or Origin; the signature is the control. No IP allow-lists for inbound (Meta's ranges change).
- mTLS: off. It isn't possible on shared hosting; Meta calls it optional.
- If the app secret is reset in Meta, signatures change at once. Paste the new one in Settings in the same minute. Until then, events fail with 403 and Meta retries them (36 h for Pages, 7 days for WhatsApp).
- Logs: counts and internal ids only (`meta_event.id`, `chat_message.public_id`). No body, no header values, and never a wamid, `wa_id`, PSID, IGSID or BSUID.

### 7.2 Secrets
- Kept in `meta_secret`. Never in `setting`, because `Settings::put` audits values and `GET /api/settings` returns them all to the browser.
- **Their own encryption, bound to the key name and the instance.** Version byte `0x02`: `sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($value, 'kd-meta-secret:' . $secret_key . ':' . sha256(app_url), $nonce, subkey('enc:meta_secret'))`. Decryption refuses a mismatched key name or instance. So a ciphertext copied from another column (for example a patient's WhatsApp, stored as `chat_message.body_enc`, pasted into `app_secret` through phpMyAdmin) is refused, and a copied database on another `app_url` can't use any Meta secret.
- **Write-only:** no endpoint returns a stored value. The verify token is shown once when made.
- Every secret write or delete needs re-auth and is audited `meta_secret_set` / `meta_secret_cleared` with the key and hint only.
- **Tokens never go in a URL we build:**
  - the app token goes as `Authorization: Bearer {app_id}|{app_secret}` for `debug_token` and `/{app_id}/subscriptions`; it is built at call time and never stored;
  - the calls that must carry secrets in the body or query (`oauth/access_token`, `oauth/revoke`, the `fb_exchange_token` refresh) are marked **sensitive** in `Graph`: their URL and body never go into an exception, `meta_event.error_code`, flag text or a log. Errors are built only from `error.code`, `error_subcode` and `fbtrace_id`. The code exchange is a `POST` with a form body;
  - `paging.next` is never requested (§4.1);
  - `CURLOPT_VERBOSE` stays off.
- **Scrubbing.** `Log::scrub` runs on every string in `Log::write` context and on exception messages, and removes: `(access_token|input_token|client_secret|code|revoke_token|fb_exchange_token|appsecret_proof|hub[._]verify_token)=[^&\s]+`, `Bearer\s+\S+`, `EAA[A-Za-z0-9]+`, `\b[0-9a-f]{32}\b` (app secrets), `\d+\|[0-9a-f]{32}` (app tokens).
- **"Require app secret" is on before any token exists** (§9.2 step 4). Lead Desk sends `appsecret_proof` on every call, and the sheet script uses its own Page token from an older app (leads/README.md), so nothing depends on it being off. The hourly health check confirms that a call without `appsecret_proof` is refused. Optionally set the app's Server IP allowlist to Hostinger's outbound IP; Lead Desk flags that error clearly (§4.3).
- **Token lifetime (H19).** Recommended: a 60-day system-user token (`set_token_expires_in_60_days`), which the daily job refreshes at about 50 days and then revokes the old one (§4.4) **[check on the test app first that refresh works for system-user tokens]**. If "Never" is kept: rotate it yearly and whenever staff or a contractor leaves.
- **Production secrets never leave production.** Staging and dev use a separate Meta test app, test Page, test form and Meta's test number; their databases hold only synthetic data (Ofcom drama numbers, example.com). The production app secret and tokens are never pasted anywhere else, and the instance binding above refuses them if they are copied.
- **If a key leaks (incident runbook):**
  1. Revoke the tokens: Business Settings › System users › Lead Desk › Revoke tokens (or `oauth/revoke`).
  2. Reset the app secret (App Dashboard › Settings › Basic › Reset) and paste the new one in Lead Desk at once.
  3. To stop webhooks while you sort it out: remove the app from the Page (Business Integrations).
  4. If `config/secret.php` or a database dump that goes with it leaked, also rotate `keys.enc` (DESIGN §10) and treat it as a personal-data breach (DPIA).
  5. Paste new tokens; check every light is green.

### 7.3 Least privilege

**Meta side:**
- an **Employee** system user (not Admin), named "Lead Desk";
- assigned only Kirkcaldy assets:
  - **Phase A:** the Page with the tasks **Leads** and **Ads** (lead retrieval needs both) and **Community activity** (Meta's MODERATE task, which `POST /{page}/subscribed_apps` asks for; **[check: if [Connect Page] works without it, remove it]**); the ad account `act_1207154818311419` with **View performance only, permanently** (if `ad_name` doesn't come through, Lead Desk stores `ad_id` only); and the app (Manage app). **Never** Insights, and no Messages task in Phase A;
  - **Phase C:** add the Page's **Messages** task and the Instagram account (Messages);
- **People:** Hamza is the only Admin on the production app and the business portfolio. Business Settings › Security Centre: two-factor required for everyone. Builders work on the separate test app and never get a role on the production app or business. No staff are made Testers; if any were, remove them once Advanced Access is granted;
- token scopes per phase:

| Phase | Scopes on the system-user token |
|---|---|
| A | `leads_retrieval`, `pages_show_list`, `pages_read_engagement`, `pages_manage_metadata`, `pages_manage_ads`, `ads_read`, `ads_management` (a stated dependency of `leads_retrieval`; the View-performance-only ad account task is what stops it changing ads or spend), `business_management` |
| B (Tech Provider) | Business Integration token from Embedded Signup: `whatsapp_business_messaging`, `whatsapp_business_management` (scoped to the clinic's WABA, checked through `granular_scopes`, §3.3). A direct system-user token instead needs the same two plus `business_management` |
| C | add `pages_messaging`, `instagram_basic`, `instagram_manage_messages` |

A new scope means a new token, pasted in Settings. The health check compares scopes.

**App side:**

| Permission | Owner | Reception |
|---|---|---|
| `chats.read` (list, thread, history, person-page chats) | ✓ | ✓ |
| `chats.reply` (preview, send, phone route, handled, reopen, stop check, mark read) | ✓ | ✓ |
| `chats.link` (link, unlink, Add someone from a chat) | ✓ | ✓ |
| `chats.override` (only if H20 allows an override) | ✓ | – |
| `meta.manage` | ✓ | – |

Reception never sees Settings › Meta connection, tokens or the override. `GET /api/leads/{id}` leaves out the `chats` summary for anyone without `chats.read`, and token-auth (Claude) routes can never create a person from a chat.

### 7.4 The Graph client (`KD\Meta\Graph`)
- **Hosts:**
  - `graph.facebook.com` (all calls);
  - `lookaside.fbsbx.com` (WhatsApp media download, B6 only): the WhatsApp token is attached only when the media URL's host is exactly `lookaside.fbsbx.com` over HTTPS;
  - partner route only: exactly the chosen partner's API host.
- **Rules:**
  - The only class that builds Graph URLs. The version comes from config. It never follows a URL from a response (`paging.next`); next pages are rebuilt from cursors.
  - HTTPS with `CURLOPT_SSL_VERIFYPEER` and `VERIFYHOST` on, `CURLOPT_FOLLOWLOCATION` off, `CURLOPT_PROTOCOLS = HTTPS`, `CURLOPT_VERBOSE` off.
  - It never logs a URL, only the path pattern (`GET /{form}/leads`). Sensitive calls (§7.2) keep their URL and body out of every error.
  - Timeouts: connect 5 s, total 10 s (30 s for the poll).
  - Responses capped at 5 MB.
  - Retries: GETs only, on 5xx or network errors, at most 2. **POST sends are never retried**: there is no idempotency key at Meta.
  - Env `test` forces `FakeTransport`; env `dev` defaults to it. `graph_base` is honoured only when env is `dev`/`test`. In production, a non-allow-listed host throws. Real Graph reads off production are possible only with that instance's own secrets (the separate test app), because of the instance binding.
- **Send guard (`SendGuard::allowed()`)**, checked on any path ending `/messages` and on every send:
  - **refuses every send when env ≠ production**, or when `app_url`'s host isn't `team.kirkcaldydental.co.uk`, whatever `send_live` says. There is no test-recipient list; off production `FakeTransport` is the only transport;
  - needs `meta.send_live`;
  - until the channel is signed off in `meta_acceptance_signed`, allows only the owner, sending to the one `meta_send_allowlist` entry (§9.6);
  - no build step, test or agent ever writes `send_live = true`.
- **Lint:** no `"type":"template"` anywhere in `api/app/src/Meta/` (no WhatsApp template sends in v1).

### 7.5 Audit entries (`Audit::record`, the v2 chain; bodies and tokens never go in)

`Audit::record` stores `opts['reason']` unencrypted, so `reason` only ever holds a **fixed code**; any staff free text goes as `note` in `after_json`, which goes through `audit_value` (encrypted).

| Action | Entity | Holds |
|---|---|---|
| `meta_secret_set` / `meta_secret_cleared` | `meta_secret` | key, hint, check status |
| `setting_change` (existing, from `Settings::put`) | `setting` | before → after (no secrets). No separate `meta_settings_change` row, to avoid doubles |
| `meta_assets_set`, `meta_subscribe`, `meta_resubscribe` | `meta_asset` | ids, field lists |
| `wa_onboard` / `wa_onboard_refused` | `meta_asset` | WABA id, phone number id, `is_on_biz_app` / the refusal code |
| `meta_token_refresh` | `meta_secret` | key, old and new hints |
| `meta_send_live_changed` (system) | `meta_job` | on/off, allowlist hash changed |
| `meta_send_allowlist_set`, `meta_acceptance_signed` | `setting` | hint only |
| `lead_create` (existing) | `lead` | as today; actor `system`, reason code `meta_webhook` or `meta_poll` |
| `chat_link` / `chat_unlink` | `chat_thread` | lead public id, method, `reason` = fixed code, `note` encrypted |
| `chat_list_view` | `chat_thread` list | throttled, 1 per user and 10 min |
| `chat_view` | `chat_thread` | throttled, 1 per user, thread and 10 min (17.2 and 17.3) |
| `chat_send` | `chat_message` | channel, template key, `own_words`, length, status, error code, `confirm_codes` |
| `chat_send_override` (only if H20) | `chat_message` | the overridden code, reason (encrypted `note`) |
| `chat_handled` / `chat_reopen` | `chat_thread` | note (encrypted) |
| `chat_stop_set` (system) / `chat_stop_cleared` | `chat_identity` | identity public id, channel |
| `chat_body_removed` | `chat_message` | message public ids |
| `stop_set` (existing) | `lead` | how = whatsapp / messenger / instagram |
| `chat_media_view` (B6) | `chat_message` | – |
| `chat_purge` / `meta_purge` (system, daily) | – | `{threads, messages, events}` counts |
| `erase` (existing, extended) | `lead` | the Meta steps confirmed (§7.6) |

Chats never go in the **change feed**: Claude doesn't need them. New sign-ups still do (`lead/create`), as today.

### 7.6 Personal data stored, and for how long

| Data | Where | Kept |
|---|---|---|
| Lead-form answers | Only in the `lead`/`person` record, as for every sign-up. The Graph response and `field_data` are not stored anywhere else. Nothing is fetched while `meta_leads_live` is off, or for a form that isn't Live/Test | As the person (D16) |
| Lead ids, form, ad ids | `meta_lead_intake` | 120 days; erased people's rows (`erased`) at least 90 days, so nothing recreates them |
| Lead-quality events (§11): Meta's lead id, the stage, its time | `meta_capi_event` | Sent: as the person (the once-only record); cancelled/dead: 30 days (`too_old`: as the person). **Erasure deletes all of them** |
| Raw webhook items (may hold message text) | `meta_event.payload_enc` (encrypted). Dedupe keys hold only HMACs | Until processed (normally under a minute); failed ones at most 7 days; the row (no payload) 30 days |
| Chat text and captions | `chat_message.body_enc` | Linked: as the person, and erased with them. Unlinked: deleted after 90 days quiet. **Unsent/revoked by the sender: wiped at once.** Edited: replaced. Details moved into Got details: removable at once (§6.1) |
| Message ids (wamid/mid) | `chat_message.external_id_hmac` + `external_id_enc`, `activity.external_ref` (HMAC) | As the message; `external_id_enc` nulled on erase |
| WhatsApp number, BSUID, PSID, IGSID, profile name, username | `chat_identity` (encrypted + HMAC) | As the thread; after erasure only the suppression tombstone (hashes, `stopped_at`, `erased_at`) |
| Photos, voice notes, files | **Not stored.** Placeholder only. Optional B6: images only, re-encoded, encrypted, deleted after 24 h | 0, or 24 h |
| Profile pictures | Never fetched | – |
| Chat history before onboarding | Not requested (H8 recommendation). If Hamza says yes: only chats with someone already on the list, matched by phone. The rest are dropped unread | – |
| WhatsApp contacts sync | Not requested, not subscribed | – |
| **Outside Lead Desk** | The clinic phone's WhatsApp Business app and every linked device (WhatsApp Web, Mac), Meta Business Suite threads, Meta's own lead store (~90 days), Meta's Cloud API copy (up to 30 days) | Outside Lead Desk's access control, audit and retention: recorded in the DPIA |

**The erase flow** (DESIGN §10.5, week 3), for a person with Meta data:
1. Deletes their `chat_message` rows.
2. Replaces each `chat_identity` with a suppression tombstone: `external_user_hmac`, `wa_phone_hmac`, `stopped_at`, `erased_at`; no names or ids in clear. A later chat from her is a new, unlinked thread that is still stopped if she said STOP.
3. Keeps `meta_lead_intake` with `status = erased` for at least 90 days, so the webhook, the poll and Claude's upsert by `meta_lead_id` answer `erased` and never recreate her.
4. Deletes matching `meta_event` rows.
5. Shows the owner a checklist of what it can't do itself, and audits `erase` with the steps confirmed: delete the chat on the clinic phone's WhatsApp (and it then leaves linked devices); delete the Meta Business Suite conversation; delete the lead in Meta's Leads Center. (`DELETE /{leadgen_id}` is unverified for real leads: try it on the TEST form first; if it works, Lead Desk does this step itself.)

**Paperwork (H16):**
- **DPIA and privacy notice** (`site/privacy.html`), per channel:
  - WhatsApp Cloud API: Meta is our **processor** (WhatsApp Business Data Processing Terms) and keeps messages up to 30 days;
  - Lead Ads: check Meta's Lead Ads terms for Meta's role;
  - Messenger and Instagram: Meta acts as a **controller** of those messages, not our processor (confirm against the current terms);
  - the US transfer basis (the UK Extension to the EU–US Data Privacy Framework);
  - the Article 9 condition for health details people put in chats;
  - that chats are linked to sign-ups by mobile number;
  - retention: unlinked 90 days; linked as the person, with the 6-month review and the 12-month limit;
  - the clinic phone and its linked devices as places where chat data is kept.
  Check it all fits the live notice ("up to 12 months after we open, or until you ask us to remove it").
- **Data-deletion section.** Add `#delete` instructions to the privacy page. Meta needs that URL to publish the app.
- **Staff guidance in What to say:** "Don't ask for medical details in a chat." "Use the details link rather than asking for date of birth and address in the chat when you can." "Re-link only WhatsApp Web or the Mac app; never WhatsApp for Windows: its replies don't reach Lead Desk, so the one-a-day check can't see them."

---

## 8. Test plan (fakes only)

Nothing in the build or the tests reaches Meta or a real person. `env = test` forces `FakeTransport`, SendGuard refuses every send off production, and the lint below fails the build if any other code could make a network call. The only real messages in the whole project go to Hamza's own phone and accounts, pressed by him, in the owner acceptance (§9.6).

### 8.1 Fixtures (`api/tests/fixtures/meta/*.json`)

Fixtures are built from Meta's documented example payloads and recorded test-tool deliveries, with every id fake, phone numbers in the Ofcom drama range **+447700900000–+447700900999**, and emails at **example.com** (RFC 2606). The tests sign them at run time with `hash_hmac('sha256', $raw, 'test_app_secret')`. Timestamps are set relative to the test clock.

| File | What it is |
|---|---|
| `leadgen_single.json`, `leadgen_batch3.json`, `leadgen_batch1000.json`, `leadgen_dashboard_sample.json` (id `444444444444`), `leadgen_unknown_page.json`, `leadgen_unknown_form.json` | Page `leadgen` changes |
| `lead_full.json`, `lead_ig_platform.json`, `lead_organic_test.json`, `lead_custom_keys.json`, `lead_no_ad_name.json` | `GET /{lead}` answers |
| `form_leads_page1.json`, `form_leads_page2.json` | `/{form}/leads` with `paging.cursors.after` (and a `paging.next` the client must ignore) |
| `wa_text_in.json`, `wa_text_in_bsuid_only.json`, `wa_text_in_phone_only.json`, `wa_image_in.json`, `wa_referral_in.json` (with `ctwa_clid` and URLs), `wa_status_sent/delivered/read/failed_131047.json`, `wa_status_billable.json`, `wa_status_failed_no_user_id.json`, `wa_echo_phone.json`, `wa_echo_username_no_to.json`, `wa_edit.json`, `wa_revoke.json`, `wa_unsupported.json`, `wa_system_changed_number.json`, `wa_system_changed_user_id.json`, `wa_account_update_partner_removed.json` (with `waba_info`), `wa_account_update_reconnected.json`, `wa_unknown_phone_number_id.json`, `wa_text_in_9_days_old.json`, `wa_history_chunk.json` | WhatsApp |
| `fb_message_in.json`, `fb_echo_inbox_app.json`, `fb_echo_ours.json`, `fb_read.json`, `fb_standby.json` | Messenger |
| `ig_message_in.json`, `ig_echo.json`, `ig_deleted.json`, `ig_seen.json` | Instagram |
| `partner_signed.json`, `partner_unsigned.json` | Partner route only (H1b) |
| `unicode_escapes.json` | `äö` in the body, signed as raw bytes |
| `opener_fbs_welcome.txt`, `opener_meta_leads.txt` | The two sheet scripts' email bodies **after** the §9.2 wording fix, for test_70 |

### 8.2 The fake Graph server (`api/tests/fake_graph/router.php`)

Run with `php -S 127.0.0.1:8090 api/tests/fake_graph/router.php`, set `meta.graph_base = http://127.0.0.1:8090`, env `test`. It:
- answers only `/v27.0/…` paths, and refuses any token not starting `TEST_`;
- **refuses any call without a correct `appsecret_proof`**, as "Require app secret" does;
- serves `/{leadgen}`, `/{form}/leads` (paged by cursor), `/{form}?fields=questions`, `/{page}/leadgen_forms`, `/{page}?fields=access_token|instagram_business_account|has_lead_access…`, `/{page}/subscribed_apps` (GET/POST), `/{app}/subscriptions`, `/debug_token` (app token **in the header only**, with `granular_scopes`), `/{pnid}?fields=…`, `/{waba}?fields=owner_business_info`, `/{waba}/phone_numbers`, `/{waba}/subscribed_apps`, `POST /oauth/access_token`, `/oauth/revoke`, the `fb_exchange_token` refresh;
- hands out a **fresh fake secret** for every derived Page token, business token and refreshed token, and records them all, so test_94 can grep for every one;
- for `POST /{pnid}/messages` and `POST /{page}/messages`, returns a fake `wamid`/`mid` and **appends every call to `storage/fake-graph.log`**, which the tests read;
- scripts failures by recipient:
  - `+447700900131` → 131047;
  - `+447700900999` → sleeps 15 s (timeout);
  - PSID `psid_window` → 10/2018278;
  - lead id `444444444444` → 100/33;
  - token `TEST_expired` → 190;
  - WABA `waba_other` → another business in `owner_business_info`;
  - `X-Business-Use-Case-Usage` at 80% on request.

`FakeTransport` (in-process) uses the same route table for unit tests.

### 8.3 Automated tests (`php api/tests/run.php`)

| File | Cases |
|---|---|
| `test_00_lint` (changed) | `curl_init` only in `Meta/Transport/CurlTransport.php`; `graph.facebook` only in `Meta/Graph.php`; `ChatSend::` only in `Controllers/ChatController.php`; no `Meta\Graph` call with `/messages` outside `ChatSend`; `Cron/` and `Meta/Events*` never reference `ChatSend`; no `paging.next`/`paging']['next']` use in `Meta/`; no `"type":"template"` in `app/src/Meta/`; the seeded-wording lint globs **every** `migrations/*.php`, adds `chat` to its channel regex, and uses `/new NHS dental practice,? opening soon/i` as `HouseRules` does; no route contains `sms`/`text` (already in test_70) |
| `test_05_migrations` (changed) | Every table's collation is `utf8mb4_unicode_ci` |
| `test_30_security` (changed) | team.kirkcaldydental.co.uk still has exactly **three** PHP front controllers; `index.html` sends `Cross-Origin-Opener-Policy: same-origin-allow-popups`; the connect folder's `.htaccess` sends its CSP and denies PHP. `apache_check.php` updated to match |
| `test_70_domain_rules` (changed) | `HouseRules::check` passes on both sheet opener fixtures and on every seeded `chat` template; each `CHAT_EXTRA` pattern catches its examples and passes Q_REGISTER, Q_OPEN and CH3–CH5 |
| `test_90_meta_webhook` | GET: right token → challenge as text/plain; wrong token, wrong mode, missing token, non-numeric challenge → 403. POST: good signature → 200 `EVENT_RECEIVED` and rows; bad, missing, sha1-only, wrong-secret → 403, nothing stored; wrong Content-Type → 403 before reading; unicode body signed raw; batch of 3 → 3 events; **1000-item batch answers in under 2 s locally**; same body twice → no new rows; WhatsApp 3 MB body accepted on `/wa` (or main with `wa_on_main`), 2 MB body on the Page endpoint → 413; body with no `Content-Length` over the cap → 413, not a signature failure; `/api/meta/webhook/xyz` → 404; **valid signature with an unknown page id, phone_number_id or form id → `ignored`, `unknown_asset`, zero calls in `fake-graph.log`**; a 9-day-old item and one 11 minutes in the future → `ignored`, `stale`; history with `wa_history_import = false` → stored without payload, `ignored`; disallowed object for the endpoint → `ignored`; dedupe keys contain no fixture digits; 31 failed signatures → one `sig_fail` flag and no further rate-limit rows, and a correctly signed POST still gets 200; DB failure → 500; answers in under 300 ms locally; `Origin` absent is fine; partner route (if built): signed → stored, unsigned → 403 |
| `test_91_meta_leads` | Webhook lead → person with source facebook/instagram, `consent_source = meta_form`, `consent_text_version = form_id`, `ad_id`/`ad_name` (only `ad_id` when the name is missing), `marketing_opt_in` from `custom_disclaimer_responses`; **no `send_email` or `send_text` row queued and no outbox change from the webhook path**; R1 slot `cancelled / opener_sent_by_sheet`. Then Claude's `leads:upsert` with the same `meta_lead_id` → `unchanged`/`updated`, `sheet_row` filled, `sheet_matched_at` set. **Claude row without `meta_lead_id` matches by phone within ±10 min → `sheet_matched_at` set, no `sheet_lag` flag.** Reverse order (Claude first) → the webhook gives `unchanged`. Same lead from webhook + poll → one person. Forced 1062 → fill, not error. Two parallel upserts (webhook vs Claude) → one person (lock). **A forced 1213 retry leaves `IS_USED_LOCK(CONCAT(DATABASE(),':kd_signup'))` NULL afterwards; a held lock → webhook row stays `queued`, Claude gets `503 busy`.** Opener reconciliation: Claude says `first_email_sent_at: null` → one C1 decision, never a text, deferred if she was messaged today; Claude says a time → time replaced. "Not in the sheet" flag after 45 min. TEST-form lead → `ignored_test`, no person, Settings shows mapped fields. Dashboard sample → `sample`. Ignored or unknown form → `ignored_form`, **no GET**; set Live → re-queued. `meta_leads_live = false` → `held`, no GET, no person; switched on → fetched. Erased person → webhook, poll and Claude upsert answer `erased`, nobody recreated. Poll overlap of 900 s dedupes; paging by cursor, `paging.next` never requested; 80005 → skip and back off. Graph 190 → `meta_down`, events kept. Alerts kept (H18) → `next_step_at = upserted_at + 20 min`. Practice Patient never matched |
| `test_92_chats_ingest` | WhatsApp in → identity + thread + message, auto-link by phone (built through `ContactIndex`); two matching leads → suggestions, no link; BSUID only → not linked; phone only, then BSUID later → **one** identity, key backfilled; `user_changed_user_id` → BSUID replaced in place; echo → `source = phone_app`, thread answered, counts for L8; echo with no `to` → matched on `to_user_id`; statuses move `accepted → sent → delivered → read`; failed status with 131047 and no `recipient_user_id` → matched on `id`/callback data, message failed; status with our `biz_opaque_callback_data` resolves an `unknown`; billable statuses counted for the month; edit replaces the body; revoke wipes it; `unsupported` → system line; changed number → new identity keeps the link; `PARTNER_REMOVED` (entry id = partner business) → resolved by `waba_info.waba_id`, WhatsApp light down, sends blocked, flag; **a replayed RECONNECTED after PARTNER_REMOVED keeps sends blocked until the Graph check passes**; **a duplicate inbound changes nothing** (state, unread, activity, window); **a 9-day-old message is ignored**; window = `GREATEST(current, timestamp + 24 h)`, never receive time; referral stored as `source_type`, `source_id`, `headline` only. Messenger in/echo: `app_id 263902037430900` (and `26390203743090`) → `meta_inbox`, our metadata → matched; standby → `inbox_owned`. Instagram `is_deleted` → body NULL. **STOP:** exact STOP on WhatsApp → Stop set on **every** live lead with that number (main or alt), one per person; exact STOP with no matching lead → `stopped_at`, and a later sign-up with that mobile is born stopped; unlinked Messenger/IG STOP → `chat_stop_check` flag, Stop applied on link; "please stop messaging me" → held for a check (`stop_check_at`), not an automatic Stop; "please stop by on Friday" → held for a check, not an automatic Stop; a stopped person's inbound → thread handled, not waiting, no badge; an echo to a stopped person → `stop_breach` flag. **Processing any inbound makes zero calls in `fake-graph.log`** (never auto-reply). **No fixture digits (`447700900`) or fixture PSIDs/BSUIDs appear in `storage/logs`, `meta_event`, `activity`, `flag` or `audit`** |
| `test_93_chat_send` | Each refusal, with its code: both switches (`send_live` false; `meta_send_enabled` false; channel not listed), free tier used up with budget 0 → `sending_off`; env not production → refused even with `send_live` true; `app_url` host not team… → refused; before sign-off, a recipient other than the allowlist entry → refused; Practice Patient; **thread linked to a child lead whose mother's lead on the same mobile has `stop_all` → `stop_on`; a match only on `alt_contact_phone` → `stop_on`**; another identity linked to the same lead stopped → `stop_on`; `stop_check_at` set → `stop_on`; stage lost (and a same-number lost lead) → `not_going_ahead`; already on list → `already_on_list`, with no override route; 07:59 and 21:00 (`X-KD-Test-Now`); window 24 h + 1 min ago; standby; `daily_limit` after a phone echo today / after a confirmed `wa.me` send / after the opener today / for an unlinked WhatsApp number whose lead was emailed today; **Claude email queued today → `daily_limit` "Claude is emailing her today"; with `cancel_claude_email` → sent and the outbox item cancelled in the same transaction**; an echo event still `new` and under 2 min old → `confirm_needed checking_phone`; house rules (banned wording, a date, "text us", price, NHS wording, blocked name → `house_rules` and the response never contains the term); each `CHAT_EXTRA` pattern in own words; own words "private" without `asked_about_private` → refused; W3 rendered "on Tuesday at 17:30" and a name like April → **not** a dates failure; 601 characters, Instagram over 1000 bytes; `{first}` on an unlinked thread; **CH3, CH4 and CH5 on an unlinked thread through `renderForChat`** (CH4 → `needs_person`); CH3 on a linked thread → refused; CH4 when details are complete → refused; Q_OTHER with the exemption off → refused; W1/W2/W4/W5 in Chats → refused; **unlinked Messenger/IG without `unlinked_check` → `confirm_needed`; with it → stored on the message and in the audit**; a name suggestion matching a stopped lead → `confirm_needed name_match`; first `{first}` send on a hand-linked thread → `staff_link_name`; own words when `chat_own_words = nobody`. `phone_url` absent when Stop is on, lost, already registered, outside hours or messaged today. **App send, then Claude's outbox claim → deferred to 08:00 tomorrow. Add someone from a chat → no C1 row, text slot `opener_by_chat`, consent `chat-v1`. `POST /api/leads/{id}/whatsapp` after a chat send today → `daily_limit`.** `PATCH chat_daily_limit` → 400. Reception can't call override (403); override route absent unless H20. Same `client_key` twice → one call in the log; a key used by another user or thread → 409. Timeout recipient → `unknown`, flag, **one** call only, no retry by cron. 131047 from fake → `window_closed`. Send audit holds no body. Read receipts off → opening a thread logs no call; on → only the Mark read button sends one. In env test with `transport = curl` the client still refuses (guard) |
| `test_94_meta_admin` | Secrets: PUT returns hint only; GET status never contains the value; not in `GET /api/settings`. **Grep `storage/logs`, `audit`, `audit_value`, `flag` and `meta_event` for EVERY fake secret the fake server handed out** (pasted token, derived Page token, business token from `/oauth/access_token`, refreshed token, app secret, verify token): no hits. A meta secret ciphertext copied into another key, or used with a different `app_url` → refused. Verify token shown once. Reception → 403 on every `/api/meta/*`. A role with `leads.read` but not `chats.read` → 403 on 17.13 and no `chats` in `GET /api/leads/{id}`. `PATCH meta_send_enabled` without `send_live` → `sending_off`. Discovery with an extra Page and ad account in the fake → only the Kirkcaldy ones stored, a hidden count shown. Onboard: wrong `target_ids`, wrong owner business, unknown `phone_number_id` or a number different from the typed one → 422, token revoked in the fake log, nothing stored, `wa_onboard_refused`; nonce missing, reused or from another session → refused. Subscribe sends the full field list. Health re-subscribes when the fake drops the app; a call without `appsecret_proof` that succeeds → `tokens: warn`. Flipping `send_live` in config → `meta_send_live_changed` audit + flag on the next health run. Token refresh at 50 days → new token stored, old one revoked |

**Front end (`web/tests`):**
- `mock-api.mjs` gains chats and meta fixtures, and enforces the gate like the server (as it does for `dial_source`).
- Playwright at 1280px and 390px covers: the Chats list and badge; open thread; quick reply preview; a disabled Send showing its reason; the confirm sheet, including the unlinked tick and "Cancel Claude's email"; "Stop is on: no reply" with no phone button; the "Might be a Stop" strip; Got details from a chat, then "Remove these details from the chat copy"; Add someone from a chat with the required tick; Settings › Meta lights; key fields never re-showing a value.
- The bundle check stays under 80 KB.

### 8.4 Checks against Meta, with no real people

| Phase | How | What protects real people |
|---|---|---|
| All | **Staging and dev use a separate Meta test app** ("Lead Desk – staging", development mode, owned by the builders, never by the clinic's business), a test Page, a test form and that app's test WhatsApp number. Its webhooks point at staging; the production app's webhook objects (`page`, `instagram`, `whatsapp_business_account`) always point at production, so production leads are never diverted | Staging has synthetic data only and its own secrets (the instance binding refuses copied ones). SendGuard refuses every send off production |
| A | On the test app: Lead Ads Testing Tool or `POST /{test_form_id}/test_leads` with `field_data` = "TEST Lead", `test@example.com`, `+447700900123`. On production: **only the TEST form** (§9.2 step 13) | **Before any production test lead, Hamza confirms the TEST form is in neither sheet path:** not in `META_FORM_IDS` (`meta-leads.gs`, which **texts and emails every lead and texts staff**), and not in Meta's Google Sheets connection that feeds `fb-sheet-sync.gs`. Lead Desk ignores Test forms. One test lead per form: delete it before the next |
| A | App Dashboard › Webhooks › **Test** button | Sample ids fail the lead read and are recorded as `sample` |
| B | Inbound only on the test app's number (builders may message it from their own phones; nothing is ever sent back). Every send path is proven on the fake server | No app send happens off production. The production phone-number id is never used in tests |
| B, C | **Owner acceptance (§9.6)**, by Hamza only, on production: his own number or accounts as the single allowlist entry, every send pressed by him. App Review recordings are made in the same step | Until he signs off, SendGuard sends to nobody else |
| All | Production stays at `meta.send_live = false` and **Send from the app: off** until Hamza signs off §9.6 and chooses H6 | Two keys, plus the acceptance lock |

---

## 9. Owner set-up steps (plain English)

These are the things only you, Hamza, can do, because they need your Facebook, WhatsApp or Hostinger log-in. Every step says **when** you can do it:

- **Now**: you can do it today. Nothing needs to be built first.
- **After go-live**: wait until we tell you the Meta part of Lead Desk is live on team.kirkcaldydental.co.uk.
- **After Meta approves**: wait for Meta's email saying the review or verification passed.

Three rules for every step:
1. **Never paste a key, token or secret into a chat, an email, WhatsApp, or a message to Claude.** Paste it only into Lead Desk › Settings › Meta connection, which locks it away and never shows it again.
2. **You stay the only admin.** Don't give anyone else an admin role on the Meta app or the business. The people building Lead Desk use their own separate test app.
3. **Nothing is sent to patients during set-up.** The only test messages in the whole project go to your own phone and accounts, sent by you, in 9.6.

Keep Meta Business Settings open in one tab and Lead Desk in another.

### 9.1 Before anything (about 45 minutes; all Now)

1. **Check the clinic phone's WhatsApp.** *Now, 5 min.* Open WhatsApp Business › Settings › Account › **Business Platform**. Write down what it says and send it to us. Your chats show "Your business is now using a secure service from Meta to manage this chat", which may mean the number is already linked to something (the Meta Business Suite inbox, Business AI or a partner). We need to know before WhatsApp can be connected.
2. **Switch off WhatsApp's automatic messages.** *Now, 5 min.* In WhatsApp Business › Business tools, turn **Greeting message**, **Away message** and **Business AI** off. Why: they send words nobody has checked against our house rules, and each one uses up that person's one message for the day. Quick replies can stay, because they are only shortcuts you choose to send.
3. **Switch off Facebook and Instagram automatic messages.** *Now, 10 min.* In Meta Business Suite › Inbox › Automations, turn off **Instant reply**, **Away message**, **Frequently asked questions** and any **comment auto-replies**. Turn **Business AI** off for the Page and for Instagram. If you want to keep any automatic message, tell us first: it would have to use approved wording.
4. **Check Instagram is linked to the Page.** *Now, 2 min.* Meta Business Suite › Settings › Accounts › Instagram.
5. **Tell us which sign-up script is running.** *Now, 5 min.* In the Waiting List sheet: Extensions › Apps Script › Triggers. Is it `pollMetaLeads` (every minute, texts the lead), `fbsSync` (every 5 minutes, emails the lead), or both?
6. **Check the business portfolio and switch on two-factor for everyone.** *Now, 10 min.* At business.facebook.com › Settings, check that the Page, the ad account `1207154818311419`, the Instagram account and (later) WhatsApp are all in the practice's one business portfolio, with nothing belonging to any other business in it. Then Security Centre › **Two-factor authentication: required for everyone**.
7. **Keep the admin role to yourself.** *Now, 5 min.* In Business Settings › People, check that you are the only Admin. Anyone who is helping build Lead Desk should have no role here.

### 9.2 Phase A: instant sign-ups (about 2 hours of your time, plus Meta's waits)

1. **Start Business Verification.** *Now, 20 min, then Meta's review (days; Meta gives no time).* Business Settings › Security Centre › Start verification. You need the company's legal name, address and phone exactly as on Companies House, the website, and possibly a document. WhatsApp, Messenger and Instagram all need it, so start it now.
2. **Create the Meta app.** *Now, 15 min.* developers.facebook.com › My Apps › Create app. Name it "Lead Desk – Kirkcaldy Dental" (no other practice or group name). Business portfolio: the practice's. Use case: **"Capture & manage ad leads with Marketing API"**. Messenger, Instagram and WhatsApp are added later.
3. **Fill in the app details.** *Now, 10 min.* Settings › Basic: app icon (the gold logo icon, 1024×1024); category "Business and pages"; privacy policy URL `https://kirkcaldydental.co.uk/privacy.html`; user data deletion instructions URL `https://kirkcaldydental.co.uk/privacy.html#delete` (we add that section to the website first); app domains `kirkcaldydental.co.uk` and `team.kirkcaldydental.co.uk`.
4. **Turn on "Require app secret".** *Now, 2 min, and before any key or token goes anywhere.* App settings › Advanced › **Require app secret: On**. This means a stolen token is useless without the app secret as well. It doesn't affect the sign-up sheet: its script uses an older token from a different app. If you have made the script a new token with this new app, tell us before this step. Optional: set the **Server IP allowlist** to the Hostinger address we give you.
5. **Make the "Lead Desk" system user, with only what it needs.** *Now, 10 min.* Business Settings › Users › System users › Add. Name "Lead Desk", role **Employee** (not Admin). Assign assets, Kirkcaldy only:
   - the **Page**: tick only **Leads**, **Ads** and **Community activity**. Don't tick Messages or Insights.
   - the **ad account**: **View performance** only. Never more.
   - the **app**: Manage app.
6. **Give Lead Desk access to leads.** *Now, 5 min.* Business Settings › Integrations › **Leads access** › the Page › **CRMs** tab › Assign › tick "Lead Desk". On the People tab, make sure you and the Lead Desk system user have access. If there is no CRMs tab, leads access isn't restricted and nothing is needed.
7. **Make a TEST form.** *Now, 15 min.* Meta Business Suite › All tools › Instant forms › Create form "TEST – Lead Desk (do not use)". Same questions as the real form, sharing **Restricted**, **never attached to an ad**. **Don't add it to either sign-up script** (not in `META_FORM_IDS`, not in Meta's Google Sheets connection).
8. **Update the two sign-up scripts.** *Now, 15 min. We prepare the exact text for you to paste (H22).*
   - `leads/meta-leads.gs`: change `v21.0` to `v27.0`; add `"Lead ID": l.id` and `"Form ID": l._form` to the values it writes (check the sheet has "Lead ID" and "Form ID" columns); in the welcome email, replace "and we'll keep you updated with opening dates" with "and we'll let you know as soon as we open" (the sentence then reads "A member of our team will be in touch, and we'll let you know as soon as we open.").
   - `leaflet/fb-sheet-sync.gs`: in the welcome email, replace "Joining the waiting list doesn't register you with the practice yet – we'll be in touch before we open." with "This puts you on our waiting list. When we open, we'll be in touch to book you in." (the approved "Does this register me?" answer).
   - Do it before **21 Jan 2027**: after that date Meta quietly runs the old script on a newer version, so things could change without us knowing.
9. **Paste the app secret into Lead Desk.** *After go-live, 3 min.* In Meta: Settings › Basic › App secret › Show (it asks your Facebook password) › copy. In Lead Desk: Settings › Meta connection › **App secret** › paste › Save (it asks your Lead Desk password).
10. **Make the token and paste it into Lead Desk.** *After go-live, 5 min.* System users › Lead Desk › Generate new token › app "Lead Desk" › expiry **60 days** (Lead Desk renews it by itself; see H19) › tick `leads_retrieval`, `pages_show_list`, `pages_read_engagement`, `pages_manage_metadata`, `pages_manage_ads`, `ads_read`, `ads_management`, `business_management` › Generate. **It is shown once:** copy it straight into Lead Desk › Settings › Meta connection › **System user token** › Save. Don't keep a copy anywhere else.
11. **Find the Page and form in Lead Desk.** *After go-live, 3 min.* Settings › Meta connection › **[Find my Page and forms]** › mark "Waiting list form (3049644222050365)" **Live** and the TEST form **Test** › Save › **[Connect Page]**. If it says other Pages are hidden, that's fine: Lead Desk only keeps the Kirkcaldy ones. If [Connect Page] works, tell us, and we'll check whether "Community activity" can be taken off the system user.
12. **Connect the webhook and publish the app.** *After go-live, 10 min.* In Lead Desk press **[Make a verify token]** and copy it. In Meta: App Dashboard › Use cases › Capture leads › Customize › **Webhooks** › product **Page** › Callback URL `https://team.kirkcaldydental.co.uk/api/meta/webhook` › Verify token: paste › Mutual TLS: off › **Verify and save** › subscribe the field **leadgen** (version v27.0). Then App Dashboard › **Publish** (Live). Webhooks and real leads only work once the app is published.
13. **Send one test sign-up.** *After go-live, 5 min.* developers.facebook.com/tools/lead-ads-testing › the Page › the **TEST form** › Create lead. Within 5 minutes Lead Desk › Meta connection should show "Last test sign-up … fields found: name, phone, email, postcode", and **no person is created**. Then press Delete lead in the tool. If it says "Can't read the sign-up (permission)", Meta wants **App Review** for `leads_retrieval` and `pages_manage_ads`: a short screen recording of Lead Desk receiving the TEST form lead (about 30 minutes to make, then Meta's review).
14. **Turn on instant sign-ups.** *After go-live, 5 min.* Settings › Meta connection › **Instant sign-ups: On**. At the same time, if you chose to (H18), switch off the sheet's "NEW LEAD … call now" texts to staff (we prepare the one-line change), so Lead Desk's Ring next is the only "call now". The sheet still sends each sign-up her welcome text and email. The next real sign-up should be in Lead Desk within a few minutes.

### 9.3 Phase B: WhatsApp in the app (about 3 hours of your time, plus Meta's waits of days to weeks)

First decide H1: Meta's **Tech Provider** route (below) or a **WhatsApp partner** (BSP). If you choose a partner, we first check how they prove their messages are genuine and their data terms (§10 R1), and they give you their own steps.

1. **Business Verification finished.** *After Meta approves (9.2 step 1).*
2. **Make the connect subdomain.** *Now, 10 min.* hPanel › Domains › Subdomains › create `connect` under kirkcaldydental.co.uk, with its own folder, and make sure SSL is on. We put the one-off connect page there at go-live. Lead Desk's log-in deliberately doesn't work on it.
3. **Apply to be a Tech Provider.** *Start now (1 hour), then Meta's review.* App Dashboard › Add use case **"Connect with customers through WhatsApp"** › Customize › **Tech Provider onboarding**. After Business Verification, request **Advanced Access** to `whatsapp_business_messaging` and `whatsapp_business_management`. Meta asks for two screen videos; you record them in 9.6 part B, to your own phone only.
4. **Set up Facebook Login for the connect page.** *Now, 15 min (after step 2).* Facebook Login for Business › Settings: **Login with the JavaScript SDK: Yes**; **Allowed domains for the JavaScript SDK:** `https://connect.kirkcaldydental.co.uk` only; **Enforce HTTPS: Yes**; **Use strict mode for redirect URIs: Yes**; **Valid OAuth redirect URI:** `https://connect.kirkcaldydental.co.uk/`. Then Configurations › Create › variant "WhatsApp Embedded Signup". Keep the configuration id; you paste it into Lead Desk at go-live (it isn't a secret).
5. **Add a payment method.** *Now, 10 min.* WhatsApp Manager › Billing (Billing Hub) › add a card. Replies from the clinic phone stay free. Messages sent **from Lead Desk** are free for the first 1,000 delivered a month, then about 1.6p each (Meta's UK rate; check it in Billing Hub). Lead Desk stops app sends when the free 1,000 are used up, unless you set a monthly budget for paid ones (H21). Without a card, Meta stops delivering them after the free 1,000 anyway.
6. **Get the clinic phone ready and secure.** *Now, 20 min.* Update WhatsApp Business (version 2.24.17 or newer) and back up your chats. Turn on **two-step verification** (WhatsApp › Settings › Account › Two-step verification, choose a PIN). Make sure the phone has a screen lock and remote wipe (Find My / Find My Device). Know that when you connect: **every linked device is unlinked** (you can re-link up to 4 afterwards); broadcast lists become read-only; disappearing messages, view-once and live location switch off.
7. **Set up the WhatsApp webhook.** *After go-live, 10 min.* App Dashboard › WhatsApp › Configuration › Webhook: Callback URL `https://team.kirkcaldydental.co.uk/api/meta/webhook` (we tell you if it is `/api/meta/webhook/wa` instead) › a verify token (press **[Make a verify token]** in Lead Desk again if you didn't keep the last one; the Page webhook keeps working) › subscribe **messages**, **smb_message_echoes** and **account_update**, all on v27.0. Leave **history** and **smb_app_state_sync** unsubscribed (we don't import old chats or contacts, H8).
8. **Check the automatic messages are still off.** *Just before step 9, 5 min.* Repeat 9.1 steps 2 and 3.
9. **Connect the clinic number.** *After go-live, 20–30 min, phone in hand, on a laptop.* Lead Desk › Settings › Meta connection › WhatsApp: type the clinic's WhatsApp number › **[Open the connect page]** (it asks your Lead Desk password; the page then stays open for 30 minutes, so there's no rush). The connect page opens on connect.kirkcaldydental.co.uk › log in to Facebook › choose the practice's portfolio › "Connect your existing WhatsApp Business app" › enter the clinic number › on the phone, open the message from the Facebook Business account and tap **Connect**, then **Connect to the Business Platform**, then **Confirm** › scan the QR code or enter the code the laptop shows › when asked about sharing chat history, choose **Don't share** (this can't be changed later; H8) › Finish. Lead Desk then checks that the number connected is the one you typed and belongs to your business; if anything doesn't match, it refuses and stores nothing.
10. **Check it works.** *After step 9, 15 min.* Lead Desk shows **WhatsApp ● Working**. Then do 9.6 part B, steps 4 to 7.
11. **Re-link only what you need.** *After step 9, 5 min.* Re-link only **WhatsApp Web** (in a browser) or the **Mac app**. **Never use WhatsApp for Windows**: its replies don't reach Lead Desk, so the one-message-a-day check can't see them. Check WhatsApp › Settings › Linked devices once a week (Lead Desk reminds you).
12. **Keep it connected.** *Ongoing.* Open WhatsApp Business on the clinic phone **at least every 13 days** (Lead Desk reminds you at 10 days), and open each linked device at least every 25 days. To disconnect: WhatsApp › Settings › Account › Business Platform › Disconnect.
13. **Turn on chats, then (only if you want) sending.** *After 9.6 sign-off.* Settings › **Chats: WhatsApp On**. Sending from the app is your choice (H6): if yes, ask whoever looks after the server to set `send_live` on in `secret.php`, then turn **Send from the app** on.

### 9.4 Phase C: Messenger and Instagram (about 1½ hours of your time, plus App Review)

1. **Add Messenger to the app.** *Now, 10 min.* App Dashboard › Add use case **"Engage with customers on Messenger from Meta"**, and Instagram messaging through Messenger.
2. **Let apps see Instagram messages.** *Now, 2 min.* Instagram app › Settings › Messages and story replies › Message controls › Connected tools › **Allow access to messages: On**.
3. **Leave Page message routing alone.** *Now, 5 min.* Page settings › Advanced messaging: leave **conversation routing** at the default (no default app), and check **Business AI is still off** (9.1 step 3). Otherwise Lead Desk can only read, not reply.
4. **Give the system user message access.** *When we start Phase C, 5 min.* Business Settings › System users › Lead Desk › Assign assets: add the Page's **Messages** task and the Instagram account (**Messages**). Still no Insights.
5. **Make a new token.** *After Phase C go-live, 10 min.* As 9.2 step 10, with the extra ticks `pages_messaging`, `instagram_basic`, `instagram_manage_messages`. Paste it into Lead Desk.
6. **Add the message webhooks.** *After Phase C go-live, 10 min.* Webhooks: product **Page**, add `messages`, `message_echoes`, `messaging_postbacks`, `message_reads`, `message_deliveries`, `messaging_referrals`, `standby`; product **Instagram**: `messages`, `messaging_postbacks`, `messaging_seen`, `message_reactions`, `standby`. Then Lead Desk › **[Connect Page]** again.
7. **Apply for App Review.** *After Phase C go-live, 45 min, then Meta's review (often days).* Request Advanced Access to `pages_messaging`, `instagram_manage_messages` (say "custom inbox, staff reply"), `instagram_basic`, `pages_manage_metadata`, and `business_management` as a dependency. Describe it as "an internal staff tool for the clinic's own Page, with no public sign-in". Use the screen recording from 9.6 part C. If Meta insists on a log-in for reviewers, we give them a time-limited account on a staging copy with made-up data only, never the real Lead Desk, and close it when the review ends. If a reviewer messages the Page, reply from Meta Business Suite with the approved "When do you open?" answer.
8. **Don't add staff as Testers.** *Ongoing.* Only you test (9.6). If anyone was added as a Tester, remove them once Meta approves.
9. **Turn on Messenger and Instagram chats.** *After Meta approves and 9.6 part C.* Settings › **Chats: Messenger On, Instagram On**.

### 9.5 When someone asks to be deleted

1. **Erase them in Lead Desk.** *Whenever it happens, 5 min.* Lead Desk removes their sign-up, chats and Meta records, and remembers only that the number or account must not be messaged or re-added.
2. **Do the three things Lead Desk can't.** *Same day, 5 min.* Lead Desk shows a checklist: delete the chat on the clinic phone's WhatsApp; delete the conversation in Meta Business Suite; delete the lead in Meta's Leads Center. Tick each one as you do it.

### 9.6 Owner acceptance (after the build, by you only)

This is the only time anything is really sent during set-up, and it only ever goes to your own phone or your own Facebook and Instagram accounts, when you press Send.

**Part A, instant sign-ups:** nothing is sent. 9.2 step 13 (the TEST form) is the check.

**Part B, WhatsApp** (*after go-live*, about 1 hour):
1. **Set your own number as the only test recipient.** Lead Desk › Settings › Meta connection › Owner test › **[Set my number]** (password). Only one number is allowed, and it clears itself after 24 hours.
2. **Switch sending on for the test.** Ask whoever looks after the server to set `send_live` on, then turn **Send from the app** on. Until you sign off in step 7, Lead Desk will only send to your own number, and only when you press Send.
3. **Record the Tech Provider review videos** (before the real connection). In App Dashboard › WhatsApp › API Setup, add **your own phone** as the only recipient of Meta's test number, and enter the test number in Lead Desk › Meta connection › WhatsApp › **Meta's test number** (we show you which ids to copy). From your phone, message the test number first (Meta only allows a free reply after you have written). Record: (a) Lead Desk's reply arriving on your phone; (b) creating a message template in WhatsApp Manager named `review_only_do_not_send`, category Utility, body "We're opening soon. Everyone on the waiting list hears from us as soon as appointments are available." Never send that template; delete it once the review is approved.
4. **After the real connection (9.3 step 9), with Send from the app off:** from your **personal** phone, message the clinic number. Check it appears in Chats. Reply on the clinic phone, and check it shows as "Sent from the clinic phone".
5. **Turn Send from the app on and send one test reply** from Lead Desk to your personal number. Check it arrives and the ticks update.
6. **Check the name people see.** On your personal phone, the chat header and business info must show only "Kirkcaldy Dental & Implant Clinic": no group, other practice or partner name.
7. **Sign off.** Lead Desk › Owner test › **[Sign off]** (password). The test number clears. If you don't want app sending yet (H6), turn Send from the app off again.

**Part C, Messenger and Instagram** (*after Phase C go-live*, about 30 minutes): as the app's admin, Meta lets your own accounts through before App Review.
1. From your own Facebook account, message the Page; from your own Instagram account, message the clinic's Instagram. Check both appear in Chats.
2. Open your own thread › **Use this chat for the owner test** (password).
3. Record the App Review screencast: a message arriving, your reply from Lead Desk, a photo, and an Instagram message you unsend disappearing.
4. Check the Page and Instagram names show only Kirkcaldy Dental & Implant Clinic.
5. **[Sign off]**.

---

## 10. Risks, unknowns and decisions for Hamza

### 10.1 Risks and unknowns

| # | Risk or unknown | Effect | What we do |
|---|---|---|---|
| R1 | **Coexistence needs Tech Provider or partner status.** Meta: "You must already be a Solution Partner or Tech Provider". Self-onboarding your own number this way is not described in Meta's docs [unverified]. **A partner route changes inbound security too:** WhatsApp would then arrive from the partner, not Meta, so X-Hub-Signature-256 no longer applies | Phase B could take weeks, or be refused | Start Business Verification now. H1 picks the route. WhatsApp sits behind `WaTransport` + `WaInbound`. **Before H1(b) is chosen**, write down for the chosen partner: how its inbound webhooks are verified (e.g. Twilio's `X-Twilio-Signature`, HMAC over URL and params with the auth token, compared in constant time); reject a partner that doesn't sign, or at minimum use a 256-bit secret path segment plus its published IP ranges; store its key as `wa_bsp_key` (and `partner_webhook_secret`) in `meta_secret` under the same write-only, re-auth and audit rules; add exactly its API host to the Graph/SendGuard allow-list; check its DPA, sub-processors and UK transfer basis and add it to the DPIA; check its "managed by" wording shows no other name to patients. Signed and unsigned partner fixtures go into test_90 |
| R2 | The "secure service from Meta" notice may mean the number is **already linked** (Business Suite inbox, Business AI or a partner). A number already on the Cloud API can't use coexistence | Phase B blocked until it is unlinked | §9.1 step 1 |
| R3 | **Companion devices.** Every linked device is unlinked at onboarding. Meta supports WhatsApp Web and the Mac app as companions, but **not WhatsApp for Windows or WearOS, and messages sent from an unsupported companion trigger no webhook**. DESIGN §5.11 assumes WhatsApp Desktop on the reception PC | If reception re-links WhatsApp for Windows and replies there, Lead Desk never sees it and the one-a-day check misses it | §9.3 step 11: re-link only WhatsApp Web or the Mac app. Update DESIGN §5.11 and add a What to say line. Handle `COMPANION_INACTIVITY` (about 30 days) |
| R4 | **About 14 days without opening the phone app → disconnected** (`PRIMARY_INACTIVITY`) | Chats stop arriving | Reminder at 10 days without an echo, cleared by any echo. `account_update` handling, red light and a flag |
| R5 | **App-sent WhatsApps cost money** after 1,000 delivered a month (about £0.0159 each, before VAT; Meta's invoice currency, VAT and the exact rate are unverified: check Billing Hub). Phone sends stay free | "Texts cost money" applies to app WhatsApps too | App sends stop at the free tier unless Hamza sets a budget (H21). Counts and cost come from Meta's own status webhooks (`pricing.billable`) |
| R6 | **App Review for `leads_retrieval` is unclear.** Meta's docs conflict on whether an own-business app needs review | Phase A may wait for review | Test with the TEST form. If refused, record a short screencast and submit |
| R7 | **Messenger/Instagram need Advanced Access** (App Review + Business Verification) to hear from the public | Phase C waits on Meta | Build on the fake server; Hamza tests with his own accounts (§9.6) |
| R8 | Messenger **unsubscribes an app after 1 h of webhook failures**. This may also stop `leadgen` on the same Page [inference] | Silent loss | Hourly re-subscribe and the 5-minute lead poll |
| R9 | **Hostinger unknowns:** WAF/ModSecurity on JSON POSTs, LiteSpeed caching, `post_max_size` (hPanel can override `.user.ini`) and LiteSpeed body limits for 3 MB bodies, `max_allowed_packet`, the `curl` extension, `litespeed_finish_request` | Webhooks refused or truncated | `MetaStatus.server` shows each one as a light; §3.1.4 checks after the first deploy; inline processing off by default |
| R10 | **Test leads on the real form trigger the sheet scripts:** an SMS and email to the dummy contact, plus SMS alerts to staff | Money, and "nothing sent" broken | TEST form only, excluded from both scripts (§8.4) |
| R11 | **Retiring the sheet poller** would silently stop all openers, because R1 assumes the form sent one | Sign-ups get no welcome | `meta_opener_by_sheet` stays on. H2. "Not in the sheet" flag |
| R12 | `meta-leads.gs` uses **Graph v21.0, which expires on 21 Jan 2027**. Meta then silently runs it on the next oldest usable version (v22.0) | The sheet path changes without anyone knowing | §9.2 step 8 and the daily reminder |
| R13 | **WhatsApp users with usernames may arrive without a phone number** (BSUID only), and some businesses get no BSUID | No auto-link; possible double identities | Both keys stored and backfilled (§1.8). Staff link or Add someone |
| R14 | **One message a day vs. a live chat:** strict L8 blocks a second answer on the same day, including on sign-up day, when the opener has already gone | Staff fall back to ringing; patients wait | H4 asks whether to amend L8. Strict is the default; CH1 and Q_OTHER ("I'll get back to you") are not offered under strict L8 |
| R15 | **Health details in chats**; Meta's role differs by channel (processor for the WhatsApp Cloud API, controller for Messenger/Instagram) | GDPR duties | DPIA and privacy notice per channel, encryption, no media storage, retention, the Got details "remove from the chat copy" option (§7.6) |
| R16 | **Architecture change:** the server now makes outbound calls (vs DESIGN §8.1) | Bigger attack surface | One client file, host allow-list, two-key send switch, acceptance lock, lint (§7.4, §8.3) |
| R17 | **Docs gaps:** the lead `platform` values (`fb`/`ig` assumed), whether `subscribed_fields` replaces or adds (we always send the full list), the Page Inbox app id typo (26390203743090 vs 263902037430900, so both are accepted), singular/plural field names on Instagram (use what the dashboard shows), whether one app can hold WhatsApp plus the other use cases (else `app_key = wa`), whether `DELETE /{leadgen_id}` works on real leads, whether 60-day system-user tokens refresh with `fb_exchange_token`, whether `subscribed_apps` needs the Page's MODERATE task | Small rework | Tolerant parsing; Appendix B; try each on the test app first |
| R18 | **The sheet scripts' own opener wording** has never been through the house-rules checker. `fb-sheet-sync.gs` says "doesn't register you with the practice yet – we'll be in touch before we open" (banned wording plus a timing promise); `meta-leads.gs` says "we'll keep you updated with opening dates" | Every Facebook/Instagram sign-up gets unchecked wording | H22 and §9.2 step 8; test_70 checks the fixed bodies |
| R19 | **Names on Messenger** need Business Asset User Profile Access (App Review) | Threads show "Messenger user" | Link by staff. Request the feature with Phase C review if wanted |
| R20 | **Business AI or conversation routing** on the Page puts threads on standby | The app can't reply | §9.1 step 3, §9.4 step 3. `inbox_owned` read-only |
| R21 | Meta's **90-day inactivity** rule and the **90-day permission disuse** rule | Tokens die | The poll keeps the app active. The health check spots missing scopes |
| R22 | **Replayed webhooks:** the signature has no timestamp | An old signed `account_update` could switch WhatsApp back on | Freshness bound, ≥ 9-day dedupe, webhooks only lower status (§3.1.2, §4.3) |
| R23 | **Families share one mobile.** A thread linked to a child's sign-up can reach a mother who said Stop | A Stop broken | The gate checks every sign-up on the number (§5.1 #4), and STOP is applied to all of them (§5.4) |
| R24 | **Meta's own automations** (greeting, away, instant replies, Business AI) send unchecked wording and use up the one-a-day message | House rules broken without anyone pressing Send | §9.1 steps 2–3, §5.5 detector |
| R25 | **Two "call now"s** for one sign-up: the sheet's staff alert and Lead Desk's Ring next | She is rung twice within minutes; call counts are wrong | H18 |
| R26 | **Hostinger's Single plan allows two cron jobs**, both in use | A third cron line can't be added | The Meta jobs ride on `cron.php minute` (§4) |

### 10.2 Decisions for Hamza

| # | Decision | Options | Recommendation |
|---|---|---|---|
| H1 | WhatsApp route | (a) Tech Provider: Business Verification + App Review, free apart from Meta's message charges; (b) a coexistence partner (360dialog, Twilio, Wati…): monthly fee, their contract and processor terms, and they must sign their webhooks (R1); (c) skip Phase B and keep WhatsApp on the phone | (a), if you are happy to do verification and record two short videos to your own phone; otherwise (c) until Messenger/IG are live |
| H2 | Who sends the welcome text and email to form sign-ups | (a) the sheet scripts, as now; (b) move it into Lead Desk/Claude and retire the poller | (a) for now |
| H3 | Which sheet script is live, and does Claude send `meta_lead_id` | – | Tell us (§9.1 step 5). Claude must send it; `meta-leads.gs` must start writing the Lead ID (§9.2 step 8) |
| H4 | **Amend L8** ("at most one message per person per day") for live chats? | (a) no: strict, anything we send counts, including the opener and phone replies; (b) yes: an app reply to someone who wrote to us today doesn't count, up to 3 a day; anything we start, Claude's emails and the opener still count | Your call: it changes a house rule. Strict is the default until you choose. If (b), it is recorded in DESIGN §7.1 as an amendment |
| H5 | What "already registered" means for the block (no override) | (a) stage Booked, or a *Registered* tag staff set; (b) as (a) plus stage On the list (details complete); (c) ✓ in Dentally | (a) + (c). Note: with (b), someone on the list who asks "when do you open?" can't be answered from the app at all, only rung. "Registered with another dentist" on the form is **not** a block |
| H6 | Sending from the app at all | (a) WhatsApp + Messenger + IG; (b) Messenger + IG only (WhatsApp replies stay on the phone, free); (c) read-only chats | (b) or (a) once you have seen the costs |
| H7 | Own words | everyone · owner only · nobody (quick replies only) | Owner only for the first two weeks, then decide |
| H8 | Chat history and contacts at onboarding | Share history (up to 180 days, can't be changed later) · don't | **Don't share.** No contacts sync; those webhook fields aren't subscribed |
| H9 | Read receipts (blue ticks) from the app | off · on (only from a staff button, never on opening a thread) | Off |
| H10 | *(Withdrawn.)* The "doesn't register you quite yet" quick reply (CH2) is deleted: the wording is banned. Use "Does this register me?" (Q_REGISTER) | – | – |
| H11 | Accept the coexistence side effects | Devices unlinked, no WhatsApp for Windows, broadcast lists read-only, open the phone app at least every 13 days, linked devices every 25 days | – |
| H12 | Chat retention | Linked: as the person · not linked: 90 days | As stated |
| H13 | Photos in the app | (a) placeholder only; (b) view on demand (images only, cleaned and kept 24 h) | (a) to start |
| H14 | Human Agent tag (reply up to 7 days later on Messenger/IG) | Needs its own App Review; human replies only | Not now |
| H15 | WhatsApp payment method | Card in Billing Hub | Needed for Phase B |
| H16 | DPIA and privacy notice wording, per channel | – | We draft it, you approve it |
| H17 | Approve the new quick replies CH3, CH4 and CH5 | – | Review them in Templates (CH1 and CH2 are withdrawn) |
| H18 | The sheet's "NEW LEAD … call now" texts to staff, once instant sign-ups are on | (a) switch them off: Lead Desk's Ring next is the only "call now" (the lead's own text and email stay); (b) keep them: Lead Desk holds the person back 20 minutes | (a): one call, no double ringing, and fewer paid staff texts |
| H19 | How long the Meta token lasts | (a) 60 days, renewed by Lead Desk automatically, old one revoked; (b) never expires, rotated yearly and when staff or a contractor leave | (a), once we've confirmed renewal works on the test app |
| H20 | May the owner ever override "one message a day"? | (a) never (the house rule as written); (b) owner only, with a reason, re-auth and a timeline note | (a). If (b), it is recorded in DESIGN §7.1 as an amendment |
| H21 | Paid WhatsApps after the free 1,000 a month | £0 (app sends stop; reply from the phone, free) · a monthly budget you set | £0 to start |
| H22 | The sheet scripts' welcome-email wording | Approve the replacements in §9.2 step 8: in `fb-sheet-sync.gs`, "This puts you on our waiting list. When we open, we'll be in touch to book you in."; in `meta-leads.gs`, "…and we'll let you know as soon as we open." | Approve |

---

## 11. Share lead quality with Meta (Conversions API)

**Asked by the owner on 15 Nov:** "connect my CRM directly to Facebook", and Meta's recommendation "24% lower cost per quality lead if you connect your CRM with Meta's Conversions API". Built with Phase A; the contract is `CONTRACT.md` §17.6.

### 11.1 Purpose
Tell Meta what happened to each lead-form sign-up, so Meta can optimise the ads for **conversion leads** (quality sign-ups) instead of raw form fills. Only for people whose sign-up has a Meta lead id (`lead.meta_lead_id`, from the webhook, the poll or Claude's sheet row).

### 11.2 What is sent, and nothing else
`POST https://graph.facebook.com/v27.0/{dataset_id}/events`; the dataset id is a setting (`meta_capi_dataset_id`, default **1640383664300956** "Kirkcaldy Dental – website", the clinic's only dataset). The token is a **Conversions API token the owner generates in Events Manager** (dataset › Settings › Conversions API › Generate access token), stored write-only in `meta_secret` (`capi_token`) like the other Meta secrets: re-auth and an audit row (key + hint) to set, never shown again, never logged. Events Manager makes that token for Meta's own Conversions API app, so **no `appsecret_proof`** goes with it (our app secret can't prove another app's token; Meta would refuse it).

Body `{"data": [event, …]}`, at most 20 events a call. Each event:

| Field | Value |
|---|---|
| `event_name` | one of the stable custom names below |
| `event_time` | unix seconds of the change |
| `action_source` | `"system_generated"` |
| `event_id` | deterministic: the first 32 hex of `sha256("kd-capi-v1:{meta lead id}:{stage}")`, so Lead Desk and Meta both drop a repeat |
| `user_data` | `{"lead_id": <Meta's lead id as an integer>}`: only an id of **15–17 digits with no leading zero** (`Capi::LEAD_ID_RE`), which fits a 64-bit integer and is never a UK phone number in any form (11 digits with a leading 0, 12 in E.164, 14 with 00), a date of birth or a sheet row. `payload()` itself refuses anything else |
| `custom_data` | `{"event_source": "crm", "lead_event_source": "Kirkcaldy Lead Desk"}` |

**No names, phone numbers, emails, dates of birth, addresses, notes, health or any other personal data, ever.** The tests check the wire (`test_95`, the acceptance item "Meta link").

### 11.3 The funnel stages (stable names: never rename them, Meta learns on the names)

| Event name | When | `event_time` |
|---|---|---|
| **Signed up** | the sign-up is in Lead Desk (created or imported) | `signed_up_at` |
| **Details complete** | the household's **main person** has her own date of birth **and** first line of address. **The quality stage Meta should optimise for** | the main person's `details_taken_at` |
| **Not interested** | Not going ahead, for any reason except `duplicate` (not a person's choice) and `couldnt_reach` (says nothing about interest) | `lost_at` |
| **Wrong number** | the Wrong number outcome (or its tag) | that outcome's time |
| **Booked** | stage Booked, **only while `practice_mode` is `booking` and for a booking made after booking mode started** (an imported "Booked in" from the prototype is not one) | when the stage was entered |

Each stage is sent **once per Meta lead id**. **Undo:** a stage other than Signed up is not queued until Undo's window (10 s + 2 s grace + 3 s margin) has closed (the next scan overlaps the last by a minute, so it is picked up then), and every row is checked again at send time: a stage no longer true (an outcome or Got details undone) is cancelled `undone` and never sent. If it really happens again later, that row is queued again and sent once. A stage that has already gone can't be "unsent" (Meta has no such call).

**Imported people** (Sunday's import from the prototype, `lead.import_ref` set): the import stamps a later stage (Not going ahead, a Wrong number tag, the main person's details, Booked in) with the moment of the import, not when it happened, so for them only **Signed up** (whose real time the sheet kept) is sent; a stage that happens after the import (more than 2 minutes after the person was created) is sent as usual.

### 11.4 Never sent for
The Practice Patient; test data (a lead from a Test-mode form, an intake row `ignored_test`/`sample`, an organic sign-up with no ad and an example.com email, Meta's test pattern, A5, or **Meta's Lead Ads Testing Tool values**, a name with "test lead"/"dummy data" or the email test@fb.com, however the lead arrived); merged or erased people; anyone without a Meta lead id of 15–17 digits (§11.2). Checked when an event is queued and again when it is sent. **Erasure** deletes her events, queued or sent (§7.6; `Meta\Erasure`), and the minute sweep does the same for an erasure made by any path.

### 11.5 Mechanics
- **The queue:** `meta_capi_event` (migration `0009_meta_capi.php`):
  ```sql
  CREATE TABLE meta_capi_event (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_id CHAR(32) NOT NULL,                 -- deterministic (§11.2)
    lead_id BIGINT UNSIGNED NOT NULL,           -- ours, internal
    meta_lead_id VARCHAR(32) NOT NULL,          -- Meta's: the only person key that is sent
    stage ENUM('signed_up','details_complete','not_interested','wrong_number','booked') NOT NULL,
    event_time DATETIME(3) NOT NULL,
    origin ENUM('live','backfill') NOT NULL DEFAULT 'live',
    status ENUM('queued','sending','sent','failed','dead','cancelled') NOT NULL DEFAULT 'queued',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0, next_try_at DATETIME(3) NOT NULL, lease_until DATETIME(3) NULL,
    sent_at DATETIME(3) NULL, cancel_reason VARCHAR(32) NULL, last_error VARCHAR(64) NULL,
    created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL,
    UNIQUE KEY uq_capi_event (event_id), KEY ix_capi_todo (status, next_try_at), KEY ix_capi_lead (lead_id)
  ) $T
  ```
- **Filled on state changes:** every minute, a scan of the sign-ups whose lead row or main person changed since the last scan (one minute's overlap) works out their stages (§11.3) and inserts any not queued yet (`INSERT … ON DUPLICATE KEY UPDATE id = id`). One place, so a new code path (an outcome, Got details, a reply Claude reads, the import) can't forget it.
- **The backfill:** switching on starts the same scan over every sign-up once (by id, 200 a minute), sending each person's **current** stage history once; afterwards the change scan carries on from the moment the backfill started. Switching off and on again re-scans, and the unique `event_id` keeps it to once.
- **Sending:** the existing `cron.php minute` (inside the Meta jobs, §4) sends what is due in batches of 20; a row that failed before goes alone, so one bad event can't hold the rest back. Backoff 1, 5, 15, 60, 240 minutes, then every 6 hours; `dead` after 8 tries with one `meta_down` flag (`capi_dead`). A refused token (190 and other auth codes) raises `meta_down` (`capi_token`) and stops the run. **Rate limited** (4, 17, 32, 613, 80001, 80005): the run stops at the first refusal, the batch goes back to `queued` without using up a try, and nothing more is sent for 15 minutes (`meta_job.capi_throttle`). A 5xx from Meta also stops the run (that batch counts a try). A batch whose answer never came back (the lease ran out) goes again: Meta drops repeats by `event_id`. **Meta refuses events more than 7 days old**, so a stage older than that is cancelled `too_old` rather than sent (this matters for the backfill: sign-ups older than a week send nothing).
- **Switched off:** nothing is queued and nothing is sent; queued rows wait.
- **Kept:** sent rows as long as the person is (the once-only record; erasure deletes them); cancelled and dead rows 30 days, except `too_old` (§4.4).
- **The send guard (§7.4):** off production nothing leaves the server (dev and test reach only the fake Graph server on 127.0.0.1); in production only with `app_url` on team.kirkcaldydental.co.uk. A guard refusal leaves the rows queued and shows as the last error.

### 11.6 Settings › Meta connection
**"Share lead quality with Meta"** [Off/On], default **Off**, re-auth, audited (`setting_change`); switching on needs the token. Under it: the dataset id (editable), the status lights (**last sent**, **last error**, **events waiting**, "sending the history once" while the backfill runs), the stage names, and **[Send test event]** with the test code from Events Manager › Test events: one "Signed up" event with Meta's `test_event_code` and a **made-up lead id** (`100000000000000`), never a real person's, so it works (and shares nobody) while the switch is off. The area `capi` ("Lead quality to Meta") is one of the lights at the top.

### 11.7 Privacy
The staged privacy page adds wording to the existing Meta advertising sentence (the main session handles the page). It must cover **every stage that is sent**, not only "Details complete" (UK GDPR Art. 13 transparency), so the wording handed to the main session is:

> "…including whether you went on to complete your details, told us you weren't interested, or the phone number we had for you was wrong. We share only Meta's own reference for the form you filled in and that step, never your name, contact details, date of birth or address."

**Staged wording used (15 Nov, kept short on Hamza's instruction not to spell out the strategy):** "…we may also ask Meta to use this to help decide who sees our ads. This can include letting Meta know how things went after you signed up, for example whether you completed your details or told us you weren't interested, but never the details themselves." "How things went after you signed up" covers every stage sent (Details complete, Not interested, Wrong number and, later, Booked) as a category, which is what Art. 13 needs; the examples are not a closed list. So no change is needed before booking mode either. Publish it before "Share lead quality" is switched on.

The longer list above is the fallback if a reviewer wants every stage named. When the practice starts booking (booking mode, the only time "Booked" is sent), the staged wording already covers it. **The data sent** is Meta's own lead id for the form she filled in on Facebook or Instagram, the stage name and the time it happened: nothing Meta didn't already have from the form except the stage. Recorded in the DPIA with the Lead Ads entry (Meta's role per the Lead Ads terms).

### 11.8 Owner steps (also DEPLOY.md part E)
1. Update the privacy page sentence (§11.7, all the stages) **before** switching on.
2. Events Manager › the dataset **Kirkcaldy Dental – website** (1640383664300956) › Settings › **Conversions API** › Generate access token. Copy it straight into Lead Desk › Settings › Meta connection › **Conversions API token** › Save (password). Don't keep it anywhere else.
3. Events Manager › Test events: copy the test code › Lead Desk › **Send test event**: it shows in Test events within a minute.
4. Lead Desk › **Share lead quality with Meta: On**. The history goes once (only stages from the last 7 days), then each change within a minute.
5. After Meta has seen enough events (days to weeks; Meta says when), Ads Manager can optimise the lead ads for conversion leads, with **Details complete** as the quality stage [check the exact Ads Manager wording when Meta offers it].

### 11.9 Risks
| # | Risk | What we do |
|---|---|---|
| Q1 | Events Manager tokens belong to Meta's Conversions API app; an `appsecret_proof` from our app would be refused | None is sent with that token (the fake server refuses one, like Meta) |
| Q2 | Meta's 7-day limit: the backfill can't carry older history | Older stages are cancelled `too_old`; the lights show it as normal, not an error |
| Q3 | A custom event name changed later would split Meta's learning | Names are constants (`Capi::EVENTS`); renaming one is a decision for Hamza |
| Q4 | `lead_id` must be the Meta lead id as Meta issued it; a mis-mapped sheet column could put a phone number there | Only ids of 15–17 digits with no leading zero go (never a UK phone number, a DOB or a row number); the prototype's non-numeric references are never sent |
| Q5 | An outcome undone inside Undo's 10 seconds could reach Meta | Not queued until the window closes; re-checked at send time (`undone`) |
| Q6 | A purge of sent rows would let a later edit send "Details complete" twice | Sent rows are kept (ids and the stage only) and deleted only on erasure |

---

## 12. Build status (15 Nov)

**Built and tested:** Phase 0 (0.1–0.9), Phase A (A1–A10) and §11, against the fake Graph server (`api/tests/fake_graph/`); every switch OFF. Tests: `test_90_meta_webhook`, `test_91_meta_leads`, `test_94_meta_admin`, `test_95_meta_capi` (plus changes to test_00, test_05, test_70), the smoke and real-API runs of Settings › Meta connection, and the acceptance item "Meta link". `test_92`/`test_93` (chats) wait for Phase B.

**Built differently (CONTRACT §17.8 has the list):**
- Migrations are `0008_meta.php` and `0009_meta_capi.php` (0006/0007 were the staff texts).
- The fake Graph server is reached through the real cURL transport on 127.0.0.1 in dev/test (so the cURL code is exercised); `FakeTransport` is the in-process twin for unit tests and is offline without a handler. Real Graph off production needs `meta.dev_real_graph` on a dev instance (its own test app).
- The verify challenge must be digits; no webhook payload is stored at all in this build (leadgen items are id-only receipts).
- One "App and webhook" light (`app`); a `capi` light for §11.
- `meta_opener_by_sheet` can't be switched off from the API (H2 is open); `meta_sheet_alerts` is the switch for H18(b).
- Settings › Meta connection is in the main bundle (79.3 KB of 80 KB): a lazy chunk cost 1.3 KB more in total under the budget script.
- The erase flow is week 3, so `Meta\Erasure::forLead()` is the hook it must call, and the minute cron sweeps erasures made any other way.

**Review fixes (15 Nov, security and acceptance reviews of the build):** CAPI sends only 15–17-digit Meta lead ids (a phone number in the sheet's Lead ID column never reaches Meta); stages are held through Undo's window and re-checked at send time (`undone`); sent CAPI rows are kept (no second "Details complete" after a purge); "Booked" only in booking mode; imported people's import-stamped stages are not sent; Meta's testing-tool values are test data on every path; a throttle stops the run for 15 minutes without using up tries; one odd sign-up (or one failing step) can't block the Meta job; names are cut to the 80-character columns; the erasure sweep covers every Meta id an erased person had (incl. `lead_key`); the daily purge waits for the Meta lock; refused webhook verifications are logged at most 30 times per IP per 10 minutes; the privacy wording covers every stage (§11.7). The two findings not taken as given are in the Review log (15, 16).

**Not built (Phase 0/A items, by choice or because they need Phase B):** automatic renewal of a 60-day system user token (H19 is open; Lead Desk warns 14 days before the end, so a "never expires" token or a manual renewal both work), the daily Graph-version reminder for `meta-leads.gs` (in DEPLOY part E instead), `DELETE /{leadgen_id}` on erasure (unverified at Meta), the `/wa` and partner webhooks, the 4 MiB WhatsApp body cap, `post_max_size = 8M`, the COOP change for the connect popup, the `send_live` watch. Phases B and C entirely.

---

## Appendix A: every Graph call the server makes

Base `https://graph.facebook.com/v27.0`. Every call carries:
- the token as `Authorization: Bearer …` (the app token too: `Bearer {app_id}|{app_secret}`, built at call time);
- `appsecret_proof`.

The calls never use `date_format` (it errors since v26) and never use `?ids=`. They never follow a URL from a response. Parse ISO `created_time` yourself (it comes as `+0000`, which `Clock::parseIso` accepts). **Sensitive** calls keep their URL and body out of every log and error (§7.2).

| Purpose | Method and path | Token | Key fields / body |
|---|---|---|---|
| Discover the business and assets | `GET /me?fields=id,name` · `GET /{system_user_id}?fields=assigned_pages,assigned_ad_accounts` · `GET /me/accounts?fields=id,name,tasks` | system user | ids, names; only the Kirkcaldy assets are kept (17.24) |
| Page token | `GET /{page_id}?fields=access_token` | system user | → `page_token` (derived) |
| Forms | `GET /{page_id}/leadgen_forms?fields=id,name,status,leads_count,created_time` | page | – |
| Form questions | `GET /{form_id}?fields=id,name,questions{key,label,type,options{key,value}}` | page | → `form_map_json` |
| Read one lead (Live/Test forms only) | `GET /{leadgen_id}?fields=id,created_time,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,form_id,field_data,platform,is_organic,custom_disclaimer_responses` | page | Appendix C |
| Poll | `GET /{form_id}/leads?limit=100&fields=(as above)&filtering=[{"field":"time_created","operator":"GREATER_THAN","value":<unix>}]`, next pages `&after={cursors.after}` | page | never `paging.next` |
| Lead access check | `GET /{page_id}?fields=has_lead_access.user_id({su_id}).app_id({app_id})` | page | `can_access_lead`, `failure_resolution` |
| Install on the Page | `POST /{page_id}/subscribed_apps?subscribed_fields=leadgen[,messages,message_echoes,messaging_postbacks,message_reads,message_deliveries,messaging_referrals,standby]` | page | always the full list for the live phases |
| Check install | `GET /{page_id}/subscribed_apps` | page | our app + fields |
| App subscriptions | `GET /{app_id}/subscriptions` | app (header) | `object`, `fields`, `active` |
| Token health | `GET /debug_token?input_token={t}` | app (header) | `is_valid`, `type`, `expires_at`, `scopes`, `granular_scopes` |
| "Require app secret" check | one cheap `GET` **without** `appsecret_proof` | page | must be refused |
| Token refresh (H19a) | `GET /oauth/access_token?grant_type=fb_exchange_token&client_id&client_secret&fb_exchange_token` | – | **sensitive** |
| Token revoke | `GET /oauth/revoke?client_id&client_secret&revoke_token&access_token` | – | **sensitive** |
| WhatsApp code exchange | `POST /oauth/access_token` (form body `client_id`, `client_secret`, `code`) | – | within 30 s → `wa_business_token`; **sensitive** |
| WhatsApp onboarding checks | `GET /debug_token?input_token={business_token}` · `GET /{waba_id}?fields=id,owner_business_info` · `GET /{waba_id}/phone_numbers?fields=id,display_phone_number` | app (header) / business | §3.3, 17.30 |
| WhatsApp subscribe | `POST /{waba_id}/subscribed_apps` · check `GET` | business | – |
| WhatsApp number check | `GET /{phone_number_id}?fields=display_phone_number,is_on_biz_app,platform_type,status,quality_rating,whatsapp_business_manager_messaging_limit` | business | `is_on_biz_app: true`, `CLOUD_API`; the only thing that sets the light back to `ok` |
| WhatsApp sync (only if H8 = share) | `POST /{phone_number_id}/smb_app_data` `{"messaging_product":"whatsapp","sync_type":"history"}` | business | once, within 24 h of onboarding. Never called while H8 = don't share |
| WhatsApp send | `POST /{phone_number_id}/messages` | business | §3.5 |
| WhatsApp read receipt (only if H9 on, staff button) | `POST /{phone_number_id}/messages` `{"messaging_product":"whatsapp","status":"read","message_id":"wamid…"}` | business | through `ChatSend::markRead` |
| WhatsApp media (B6) | `GET /{media_id}?phone_number_id={pnid}` → `url` (5 min) → `GET url` with Bearer, only if the host is exactly `lookaside.fbsbx.com` over HTTPS | business | check `sha256`, `mime_type` **and** magic bytes; re-encode |
| Messenger / IG send | `POST /{page_id}/messages` | page | §3.5 |
| IG link | `GET /{page_id}?fields=instagram_business_account{id,username}` | page | – |
| Gap fill after an outage (Phase C, optional) | `GET /{page_id}/conversations?platform=messenger\|instagram&fields=participants,updated_time,messages.limit(20){id,created_time,from,to,message}` | page | only the last 20 messages per thread are readable |

**WhatsApp webhook fields** (App Dashboard › WhatsApp › Configuration, §9.3 step 7): `messages`, `smb_message_echoes`, `account_update`. **Not** `history` or `smb_app_state_sync` unless H8 = share.

---

## Appendix B: webhook payloads and how each is handled

Every item first passes the known-asset and freshness checks (§3.1.2 step 6). Ids are hashed before storage.

| Object / field | Shape (abridged) | Handler |
|---|---|---|
| `page` / `leadgen` | `entry[].changes[] {field:"leadgen", value:{leadgen_id, page_id, form_id, adgroup_id, ad_id, created_time(unix)}}` | receipt only; `meta_lead_intake` queued / held / ignored_form → fetch → `Signups::upsert` (§1.5) |
| `whatsapp_business_account` / `messages` (message) | `value.metadata{display_phone_number, phone_number_id}`, `contacts[{profile{name, username?}, wa_id?, user_id?}]`, `messages[{from?, from_user_id?, id:"wamid…", timestamp(unix s), type, text{body}\|image{id,mime_type,sha256,caption?}\|…, context?, referral?, errors?}]` | identity by BSUID, then by phone on the same asset, backfilling the other key (§1.8); thread; message `in/patient`; window = `GREATEST(current, timestamp + 24 h)`; STOP and "might be a Stop" checks; activity `reply`. An existing `external_id_hmac` → no-op |
| … `type: edit` / `revoke` | `edit{original_message_id, …}` / `revoke{original_message_id}` | replace the body + `edited_at` / wipe the body + `deleted_at` (matched by HMAC) |
| … `type: system` | `system{type:"user_changed_number"\|"user_changed_user_id", …}` + `previous_user_id` | number change: new identity copies the link, old gets `replaced_by_id`; id change: `bsuid_hmac` replaced in place. Processed first for that identity |
| … `type: unsupported`, or any `errors[]` (e.g. 131051) | – | system line "A message arrived that the app can't show. Check the clinic phone."; the code is stored |
| `messages` (status) | `statuses[{id, status:sent\|delivered\|read\|played\|failed, timestamp, recipient_id?, recipient_user_id?, biz_opaque_callback_data?, pricing?{type, category, billable}, errors?[]}]` | match by `id` (HMAC) or callback data **before** `recipient_user_id` (failed statuses may omit it); move status forward only (`accepted < sent < delivered < read`; `failed` from any); store pricing and `billable`; month counts |
| `smb_message_echoes` | `message_echoes[{from:<biz number>, to?, to_user_id?, id, timestamp, type, text{body}…}]` | match the recipient on `to_user_id` or `to`; message `out/phone_app`; thread `answered`; counts for L8; `last_echo_at`; B7 auto-confirm by `text_hmac`; completes a pending phone-route row; `stop_breach` flag if the person is stopped or lost; feeds the §5.5 detector |
| `account_update` | `value.event: PARTNER_ADDED\|PARTNER_REMOVED\|ACCOUNT_OFFBOARDED\|ACCOUNT_RECONNECTED…`, `waba_info{waba_id, …}`, `disconnection_info{reason, initiated_by}` | asset from `waba_info.waba_id`, else `entry[].id`. Events that mean "off" lower the WhatsApp light and block sends at once, with a `meta_down` flag in plain words. Events that mean "on" **only run the number check** (§4.3), which decides. Reasons → plain words: `PRIMARY_INACTIVITY` "the clinic phone's WhatsApp wasn't opened for about 14 days", `COMPANION_INACTIVITY` "a linked device wasn't used for about 30 days", `CHANGE_NUMBER` "the number was changed", `USER_RE_REGISTERED` "WhatsApp was re-registered on the phone", others "Meta disconnected the number ({reason})" |
| `history` / `smb_app_state_sync` | chunks with `metadata.chunk_order`, `progress` | not subscribed; if they arrive anyway: ignored and not stored (H8). If H8 = share: keep only chats whose `wa_id` matches a live lead, as `source = history`; these never open a window or count for L8 |
| `page` / messaging `message` | `entry[].messaging[{sender{id:PSID}, recipient{id:PAGE}, timestamp(ms), message{mid, text?, attachments?[], reply_to?, quick_reply?}}]` | identity (PSID), thread, message `in/patient`, window; STOP checks |
| … `message.is_echo: true` (`message_echoes`) | `sender{id:PAGE}, recipient{id:PSID}, message{mid, is_echo, app_id, metadata?}` | `metadata` starting `kd:` → our send (update); `app_id` 263902037430900 or 26390203743090 → `meta_inbox`; else `other_app`; `stop_breach` check |
| … `read` / `delivery` | `read{watermark}` / `delivery{watermark, mids?}` | out messages ≤ watermark → read / delivered |
| … `postback`, `reaction`, `referral` | – | `postback`/`referral` open the window; a reaction opens it on Messenger; shown as a system line. Referral reduced to `source_type`, `source_id`, `headline` |
| `standby[]` | the same shapes | `inbox_owned = 1`; stored read-only |
| `instagram` / `messaging[]` | `sender{id:IGSID}`, `recipient{id:IG_ID}`, `message{mid, text?, attachments?, is_echo?, is_deleted?, is_unsupported?, reply_to?}` | as Messenger; `is_echo` → ours if `mid` matches a send, else `meta_inbox`; **`is_deleted` → wipe the body at once** |
| `instagram` / `messaging_seen` | `read{mid}` | read |

**Timestamps:** WhatsApp sends unix seconds as strings; Messenger and Instagram send milliseconds. Sort by them, because delivery order isn't guaranteed. They also drive the freshness bound and the window, never the receive time.

---

## Appendix C: lead-form field mapping

Exact keys come from the form's `questions` (A4). The fallback heuristics match `leads/meta-leads.gs`, so both paths read a form the same way.

| `UpsertLead` field | From |
|---|---|
| `ref` | `"meta:" + leadgen_id` |
| `meta_lead_id` | `id` (string, never a JS number) |
| `signed_up_at` | `created_time` |
| `source` | `platform == "ig"` → `instagram`, otherwise `facebook` |
| `ad_id`, `ad_name` | `ad_id`, `ad_name` (absent for organic and test leads). If `ad_name` doesn't come through with View-performance access, store `ad_id` only; the ad-account task is never raised |
| `name` | `full_name`; or `first_name` + `last_name`; or the key matching `/name/` |
| `phone` | `phone_number` (or `/phone/`) → `Phone::toE164` (UK only; otherwise `phone_type = invalid`) |
| `email` | `email` (or `/email/`) |
| `postcode` | `post_code` / `zip_code` (or `/post\|zip/`) |
| `form_people` | key matching `/how_many\|people/` → 1–4 (`4+` → 4) |
| `form_who_for` | key matching `/who\|adult\|family/` → adult / child / family |
| `form_registered_elsewhere` | key matching `/registered\|currently/` → yes / no / not_sure |
| `consent` | `{source:"meta_form", at: created_time, text_version: form_id}` |
| `marketing_opt_in` | any `custom_disclaimer_responses[].is_checked` truthy ("1" or true) on the optional box |
| `first_email_sent_at`, `text_sent_at` | **left out** while `meta_opener_by_sheet` (§1.7) |

If there is no usable name → `failed` with `map:no_name`, plus a `meta_down` flag (dedupe `map`): "A Facebook sign-up arrived without a name. Check the form's questions." The poll and Claude's sheet path still cover her.

---

## Appendix D: Meta error codes and what the app does

Error text shown or logged is built only from `error.code`, `error_subcode` and `fbtrace_id`, never from Meta's message or the request URL.

| Code | Meaning | App |
|---|---|---|
| 190 | Token invalid or expired | `tokens: down`, `meta_down`; events kept for retry |
| 200 / 10 | Permission missing | light + fix text naming the scope |
| 100 subcode 33 | Object missing / no access / test id | lead: `gone` after 2 tries; sample id → `sample` |
| 103 | CRM access revoked (Leads Access Manager) | `leads: down`, "Assign Lead Desk as a CRM in Leads access" |
| 4 / 17 / 32 / 613 / 80001 / 80005 | Rate limits | back off per `X-Business-Use-Case-Usage` / `X-App-Usage` |
| 104 | Bad `appsecret_proof` | the app secret in Settings is wrong |
| WhatsApp 131047 | More than 24 h since the patient's last message | `window_closed` |
| WhatsApp 131026 | Undeliverable (not on WhatsApp / old app) | failed: "Not reachable on WhatsApp" |
| WhatsApp 131056 / 130429 / 80007 | Pair, throughput or WABA rate limit | failed: "Too fast, try again in a minute" (no auto-retry) |
| WhatsApp 131057 | Account in maintenance | `503 meta_unavailable` |
| WhatsApp 133010 | Number not registered (e.g. offboarded) | failed; WhatsApp light down + `meta_down` |
| WhatsApp 131048 / 368 / 131031 | Spam restriction / account restricted | failed + `meta_down`, sends off |
| WhatsApp 131042 | Payment problem | failed + `meta_down` "Add or fix the card in Billing Hub" |
| WhatsApp inbound `type: unsupported` / `errors[]` (e.g. 131051) | A message type the API can't show | system line "check the clinic phone"; code stored |
| WhatsApp 2593109 | History sharing declined | expected (H8) |
| Messenger 10 / 2018278, IG 10 / 2534022 | Outside the window | `window_closed` |
| Messenger 200 / 2018028 | App not reviewed / not Live | `sending_off` "Waiting for Meta's review" |
| 551, 200 / 1545041, 10 / 2018108 | Person unavailable / blocked | failed: "This person can't receive messages" |
| Messenger 10 / 2018300, IG 100 / 2534037 | Not the thread owner | `inbox_owned = 1`; "Being answered in Meta Business Suite" |
| IG 200 / 2534041 | "Allow access to messages" off | `instagram: down` with the fix (§9.4 step 2) |
| IP restriction error | The app's Server IP allowlist refuses this server | `tokens: down` with the fix |
| 100 (deprecated tags) | – | never sent |

---

## Appendix E: files to add or change, and CONTRACT/DESIGN edits

**New**
- `api/app/src/Meta/`: `Graph.php`, `Transport/{Transport,CurlTransport,FakeTransport}.php`, `SendGuard.php`, `Secrets.php` (the 0x02 AEAD), `Webhook.php` (checks, split + dedupe), `Events.php` (dispatch), `Leadgen.php`, `LeadPoll.php`, `FormMap.php`, `Health.php`, `Chats.php`, `ChatSend.php`, `ContactBudget.php`, `Jobs.php`, `Onboard.php`, `WaTransport.php`, `WaInbound.php` (partner route only).
- `api/app/src/Domain/Signups.php`: moved from `SyncController`, plus `withLock`, the 1062 retry, reconciliation and the `erased` result.
- `api/app/src/Controllers/`: `MetaWebhookController.php`, `ChatController.php`, `MetaAdminController.php`.
- `api/app/migrations/0006_meta.php`, `0007_chats.php` (or the next free numbers), every table with `$T`.
- **The connect page**, for the `connect.kirkcaldydental.co.uk` document root: `connect_html/index.html`, `connect_html/connect.js`, `connect_html/.htaccess` (static only; Tech Provider route only). Packaged as its own folder.
- Tests: `api/tests/test_90…94_*.php`, `api/tests/fixtures/meta/`, `api/tests/fake_graph/router.php`.
- Web:
  - `web/src/screens/chats.tsx` (lazy) and `web/src/screens/settings-meta.tsx` (lazy);
  - additions to `api/endpoints.ts` and `api/types.ts`;
  - the Messages tab entry, the shell badge, and the person-page section;
  - `web/tests` fixtures.

**Changed**
- `api/app/routes.php`: §3 routes (literal `/wa` and `/partner` webhook paths only).
- `api/public_html/.htaccess` and `Core/Http/SecurityHeaders`: `Cross-Origin-Opener-Policy` for `index.html` → `same-origin-allow-popups`. The three-front-controller rule is unchanged.
- `api/public_html/api/index.php`: `Kernel::afterSend()` post-response hook.
- `Core/Config.php`: the `meta` defaults (§2.3).
- `Core/Http/Request.php`: `MAX_BODY_WEBHOOK` (WhatsApp endpoint only), Content-Type/signature pre-checks, cap + 1 read → 413.
- `Core/Http/Problems.php`: §3.4 codes.
- `Core/Log.php`: scrubbing on every `Log::write` context string, with the §7.2 patterns.
- `Core/Crypto.php`: the `enc:meta_secret` subkey (or in `Meta/Secrets.php`).
- `cron.php`: after `Jobs::minute()`, the non-blocking `cron-meta.lock` and `Meta\Jobs::minute()`; optional `meta` entry point.
- `Cron/Jobs.php`: daily purges, token refresh, reminders.
- `Domain/HouseRules.php`: `CHAT_EXTRA` and the `own_words` use key. **No** `APPROVED_PHRASES`.
- `Domain/Templates.php`: `renderForChat`.
- `Domain/Outbox.php`: the L8 deferral in `recheck` (C1 included).
- `Domain/Rules.php`: `firstContact` option `opener_by_chat`; `sameContact` also reads stopped `chat_identity` rows by `wa_phone_hmac`.
- `Domain/Stops.php`: `Stops::HOWS`.
- `Domain/Views.php`: labels.
- `Controllers/SyncController.php`: delegates to `Signups`, unchanged behaviour; `erased` result.
- `Controllers/PeopleController.php`: `from_chat` (needs `chats.link`, `asked_to_join`, refused on token auth).
- `Controllers/MessageController.php`: `daily_limit` on `whatsapp` and `email`; `staff_message.text_hmac`.
- `api/public_html/.user.ini`: `post_max_size = 8M`.
- `tests/test_00_lint.php`, `test_05_migrations.php`, `test_30_security.php`, `test_70_domain_rules.php`, `tests/apache_check.php`: as §8.3.
- `tools/package.py`, `tools/verify_upload_zip.py`: the `connect_html/` folder; COOP check.
- `Install/Installer.php`: `curl` in the requirement check.
- `api/README.md` and `DEPLOY.md`: no new cron line (and why: Single plan's two-cron limit); `curl` in step 3; the `connect` subdomain; `post_max_size` in hPanel PHP options; staging runs `env = dev` with the separate Meta test app.
- Outside `crm/` (pasted by Hamza, §9.2 step 8): `leads/meta-leads.gs` (v27.0, Lead ID, Form ID, wording; `alertTeam()` off for new leads if H18a) and `leaflet/fb-sheet-sync.gs` (wording).

**CONTRACT.md**
- New **§17 Meta link**: §3.1–§3.5 of this file.
- **§3:** the new codes.
- **§5.1:** enums for flag kinds, activity kinds, `consent_source`, `stop_how`, `last_contact_channel`, `details_source`, `template.channel`, the permissions and the `Source` labels.
- **§9:** `from_chat` on `POST /api/leads`; `daily_limit` on the WhatsApp and email routes; `chats` on `GET /api/leads/{id}` only with `chats.read`.
- **§12.2.4:** a note that Claude will see `unchanged`/`updated` for webhook-created sign-ups, and the new `erased` result; `503 busy` with `Retry-After`.
- **§12.2.7:** "one message a day (L8) → deferred to 08:00" in the re-check list, C1 included.
- **§14:**
  - house rule 1 stays as amended on 15 Nov (the server never sends a text; staff texts are queued and Claude sends them through Dentally, CONTRACT §9.22);
  - add "only `KD\Meta\Graph` makes outbound calls; only a staff press sends a chat message; nothing replies by itself, including Meta's automations; one message per person per day (L8) in every channel; nothing is sent off production".
- **§15.3:** the opener-reconciliation decision (§1.7.5), including the ±10 min fallback match.

**DESIGN.md**
- **§8.1:** the Meta exception (§1.3).
- **§3.1 / §4.10:** the Chats tab.
- **§4.14:** Settings › Meta connection.
- **§5.11:** coexistence and the reception PC: WhatsApp Web or Mac only, never WhatsApp for Windows (R3).
- **§7.1:** L8–L10; any amendment from H4 or H20.
- **§7.2:** R21.
- **§10.5:** chat retention and the Meta steps of the erase flow (§7.6).
- **§12.5:** CH3–CH5 once approved.

---

## Review log

All 3 blockers and every major from the security, rules and feasibility review were checked against the code (Outbox, Rules::sameContact, MeController, the root `.htaccess`, Config, Settings::put, Templates::render, Leads::contactSet, the migrations' ENUMs and `$T`, HouseRules, Log::scrub, Request, the two sheet scripts) and, where possible, Meta's documentation, and were applied; the minors were applied too. Where two fixes clashed, or a fix didn't fully hold up, this is what was done instead:

1. **Connect page: separate host instead of a 4th front controller** (feasibility blocker vs security major). Both hold up: `/connect/` can't be reached through today's root `.htaccess`, and inside the Lead Desk session Facebook's SDK could read the CSRF token from `/api/me`. The security fix (a separate host with no Lead Desk cookie) wins. The page is static, so team.kirkcaldydental.co.uk keeps three PHP front controllers and test_30 still holds; the feasibility fix's header and packaging changes are applied to the connect folder instead. One addition the review missed: the SPA's `Cross-Origin-Opener-Policy: same-origin` would cut the popup's `window.opener`, so `index.html` moves to `same-origin-allow-popups` and the connect page sends `unsafe-none` (to be checked on staging).
2. **`event.origin`:** the exact-match rule (`https://www.facebook.com` / `https://web.facebook.com`) is used, not "ends with `facebook.com`", which would also accept look-alike hosts.
3. **History and contact-sync webhooks** (feasibility says subscribe them, security says don't): not subscribed while H8 = don't share. Nothing arrives without an `smb_app_data` call anyway; the drop rule stays as a backstop.
4. **Read receipts** (feasibility: `markRead` called from opening a thread; rules: never automatic): the rules fix wins. `ChatSend::markRead` exists so the lint holds, but it is only called from a staff button.
5. **Page "Community activity" (MODERATE) task: partly rejected.** The review says never assign it, but Meta's subscribed-apps endpoint is documented as needing a Page token from someone with the MODERATE task, so removing it could break [Connect Page]. It stays for Phase A, with a check to remove it if subscribing works without it. Messages and Insights are removed as advised.
6. **Staff test phones and Testers: rejected in favour of the stricter rules fix.** The feasibility fixes still had staff phones as verified recipients and Phase C tests with staff Testers. Under "nothing is sent to real people during the build or tests", the only live sends are Hamza's own, in §9.6; staff are not made Testers.
7. **"Refuse real Graph reads unless production or fake transport": softened.** That would also stop the separate staging test app the same review asks for. Instead `dev` defaults to the fake transport, and real reads off production only work with that instance's own secrets (the instance binding), so production secrets or data copied to staging still can't be used. All sends off production are refused.
8. **Unlinked Messenger/IG: CH1/CH3 became CH3/CH5.** CH1 is withdrawn (rules major), so the allowed set is CH3 and CH5 (an approved answer with no name), both behind the `unlinked_check` and `unlinked_budget` ticks.
9. **The unlinked phone route records a `chat_message`, not a `staff_message`.** `staff_message.lead_id` is `NOT NULL`, and an unlinked thread has no lead, so the pending phone-route send is a `phone_app` row completed by its echo.
10. **Unknown and not-yet-live forms keep their lead ids** (`ignored_form`, ids only, no fetch) rather than being dropped, so a form Hamza later marks Live doesn't lose those sign-ups. No Graph call is made for them, which is what the security fix requires.
11. **Hostinger's two-cron limit** on the Single plan is reported by Hostinger support and not checked against this account's plan; the piggy-back design works on every plan, so it was applied either way.
12. **Token lifetime** is offered as decision H19 (60-day auto-renewed recommended) rather than imposed, because refreshing system-user tokens with `fb_exchange_token` is to be confirmed on the test app first.
13. **"Already registered" is still Hamza's definition (H5)**; the override on it is removed as required, and H5 now says what the stricter option would mean for people on the list who ask a question.
14. **Sheet-script wording:** the review's exact replacements were smoothed so the emails read naturally: "This puts you on our waiting list…" (Q_REGISTER with "This" for "It", because it stands alone in the email) and "…and we'll let you know as soon as we open" (instead of a second "be in touch" in the same sentence). Both, and CH3/CH4, pass today's `HouseRules::check`; Hamza approves them under H22.
15. **(Build review, 15 Nov) "Send CAPI only when a `meta_lead_intake` row backs the id" (security, optional): not taken.** With Instant sign-ups off, or before they are switched on, Claude's sheet row is the only source of a genuine Meta lead id, so requiring an intake row would stop lead quality for exactly those people. The 15–17-digit rule (no leading zero) already rules out every UK phone form, dates of birth and sheet rows, and `payload()` refuses anything else.
16. **(Build review, 15 Nov) Imported stage times (security, "consider or document"):** taken one step further than documenting. For a person from Sunday's import (`import_ref`), a stage stamped by the import (within 2 minutes of her creation) is not sent; only "Signed up", whose real time the sheet kept, goes. The daily-lock fix waits at most 3 minutes (then logs `cron_meta_daily_skipped`) rather than blocking without limit, and the verify-log cap reads the counter first so a flood writes no more rate-limit rows after 30, like the signature path.
