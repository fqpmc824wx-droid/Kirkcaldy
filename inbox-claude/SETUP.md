# Setting up Claude to answer your WhatsApp and Messenger chats

This gets a second Claude, on your computer, reading and answering the waiting-list chats in Meta Business Suite. It follows the rulebook (RULEBOOK.md) and puts what people tell it on the Lead Desk. The hourly cloud job then copies it into Dentally and the sheet, as it does now.

It never touches Dentally, the sheets, Gmail or the ads, and it never sends texts or emails. Nothing it does costs money.

Setup takes about 20 minutes, once.

---

## Before you start

- A computer that stays on while you want replies going out. It only works while the computer is on and the chat is open.
- Google Chrome.
- The **Claude desktop app**, signed in with **the same Claude account you use for the cloud chat**. That account owns the Lead Desk; another account won't be able to open it.

---

## Step 1: Create the project

1. Open the Claude desktop app.
2. Click **Projects**, then **Create project**.
3. Name it **Kirkcaldy WhatsApp replies**.

## Step 2: Put the rules in

**Best way: paste the whole rulebook into the project instructions.**
1. In the project, open **Instructions** (it may say "Set project instructions" or "Custom instructions").
2. Open RULEBOOK.md, select everything, copy it, and paste it into that box.
3. Save.

**Why this way is better:** Claude reads the instructions with **every single message** in the project, so the rules are always on. A file added to the project is different: Claude only looks at it when it decides it needs to, and it may read only part of it. For rules that must never be broken, the instructions box is the safe place.

**If the box won't take it all** (it's long):
1. Add RULEBOOK.md to the project as a file instead (**Add content** or **Project knowledge**, then upload).
2. In the instructions box, paste just the **"MOST IMPORTANT RULES"** box from the very top of the rulebook.
3. Under it, add this line: `Before anything else in every chat, read the file RULEBOOK.md in full and follow it.`

## Step 3: Add your switch lines

At the **very top** of the instructions box, above everything else, paste these three lines:

```
SAFETY EXCEPTION: OFF
HOURLY JOB UPDATED: NO
APPROVED: (none yet)
```

What they mean:
- **SAFETY EXCEPTION.** If someone writes about bad toothache, swelling or bleeding, Claude has a ready message pointing them to their dentist, NHS 24 (111) or 999.
  - **OFF:** it waits for your OK, even at 2am.
  - **ON:** it sends that message straight away, at any hour, and tells you.
  - **We recommend ON**, because someone whose swelling is making it hard to swallow shouldn't wait until you wake up. Change OFF to ON when you're happy with it.
- **HOURLY JOB UPDATED.** Change NO to YES only after the cloud chat confirms it has made the changes in Step 8.
- **APPROVED.** When you OK a new message for good, Claude gives you a short line to add here, such as `APPROVED: P3a (14 Nov)`. After that it counts as approved wording in every session.

## Step 4: Connect Claude in Chrome

1. In Chrome, install the **Claude** extension (search the Chrome Web Store for "Claude in Chrome") and sign in with the same Claude account.
2. In the Claude desktop app, switch on **Claude in Chrome**. Look in Settings, or in the tools button in a chat.
3. When it asks which sites it may use, allow **business.facebook.com**, **web.whatsapp.com** and **claude.ai**.

## Step 5: Open the inbox

1. In Chrome, go to **business.facebook.com/latest/inbox** and log in.
2. Check you can see WhatsApp, Messenger and Instagram chats there.
3. Leave the tab open.

## Step 5b: Open WhatsApp Web

1. In the same Chrome, go to **web.whatsapp.com**.
2. On your phone, open WhatsApp Business → **⋮ / Settings → Linked devices → Link a device**, and scan the QR code.
3. Leave the tab open. Claude uses it to set the WhatsApp greeting, away message and quick replies (Appendix E), and for any WhatsApp chats that don't show in Business Suite.

## Step 6: Check the Lead Desk opens for you

1. In the same Chrome, open **https://claude.ai/artifact/5UPXFsbRu91qqcMmrqrLuV**.
2. You should see the Lead Desk board with the names on it.
3. If it says you don't have access, you're signed in with a different Claude account. Switch to the one you use for the cloud chat.

## Step 6b (once): set up the automatic messages and quick replies

After Step 7 has started a session, type: **Do the Appendix E setup.** Claude shows you each change (old text and new text) and makes it only after you type OK.

## Step 7: Start a session

1. Open a **new chat inside the project** (not a normal chat, or the rules won't apply).
2. Type exactly:

   **Start a reply session. Draft mode.**

What happens next:
1. Claude checks it can open the Lead Desk. If it can't, it tells you and keeps a list in the chat instead.
2. It tells you which mode it's in (it starts in Draft mode).
3. It goes through the chats where a patient wrote last, people online now first.
4. It also offers a batch of one-off chase messages for people still missing a date of birth.

## How to answer its drafts

Each draft has a number, the person, what they wrote and the reply it suggests. Type:
- **OK 1**: send draft 1.
- **OK 1 3**: send drafts 1 and 3.
- **send all**: send every draft in that message.
- **skip 2**: don't send draft 2.
- Your own wording, e.g. **1: Thanks Billy, all done 😊**: it sends your version. If your voice typing comes out jumbled, it shows you a tidied version first and waits for one more OK.
- **approve P3a for good**: it gives you the line to add to the APPROVED line (Step 3).

It never sends anything without one of these. If you say nothing, nothing goes out.

If you reply to someone from your phone, that's fine. Claude checks the chat again just before sending, and won't send if someone has already answered.

## Auto mode (only if you want it)

In auto mode Claude sends four standard replies on its own, without asking: the thank-you when someone sends their details, asking for one missing bit, asking for family names, and the thank-you when family details arrive. Everything else still waits for you.

- To switch it on, type exactly: **AUTO ON**
- To switch it off, type exactly: **AUTO OFF**

It also switches itself off at the end of the session, at 9pm, after 20 automatic replies, or the moment anything unusual comes up. It tells you each time it sends something.

You haven't said yes to auto mode yet, so Draft mode is the normal way to run it.

## Ending a session

Type: **End session**

Claude posts a summary of who it answered, what it put on the Lead Desk, what's waiting for you, and a part headed **"For the cloud chat / Dentally"**. Copy that part into the cloud chat, so things like a changed phone number or postcode get into Dentally. Then you can close the chat.

## Step 8 (once): ask the cloud chat to update the hourly job

Paste this into the cloud chat:

> Please make the inbox Claude changes in Appendix D of the rulebook to the hourly job, and tell me when they're done.

Until it confirms, leave **HOURLY JOB UPDATED: NO**. While it's NO:
- Claude won't add anyone who messages us without having filled in the form. It lists them for you instead.
- Its summary lists the people it's chatting with, so you can make sure nobody gets a text, email or call on top.

When the cloud chat confirms the changes, change the line to **YES**.

## Six things to decide when you have a minute

Claude uses the safe choice until you answer. Tell it (or the cloud chat) your answer:
1. **Toothache and swelling:** may it send the 111/999 message straight away, at any hour? (This is the SAFETY EXCEPTION line.)
2. **Auto mode:** are you happy for it to send the four standard replies by itself?
3. **Writing details down:** it puts details on the Lead Desk as soon as a patient sends them, before your OK (the reply still waits for you). Is that OK?
4. **"This doesn't register you yet":** should that line go in every message, or in every confirmation and the first message of the day? And is the wording for people still missing details OK: "…but once we have your details you'll be all set and we'll be in touch as soon as appointments become available"?
5. **Hourly job:** OK for the cloud chat to make the changes in Step 8?
6. **Implants and other treatments:** if someone asks "Do you do implants?", may it say yes? Until you say, it answers "That's a good question! I'll check and get back to you" and tells you.

## If something goes wrong

- **It says it can't open the Lead Desk:** check you're signed in with the right account (Step 6). Until then it keeps a list in the chat; paste that list into the cloud chat.
- **It sends something wrong:** it tells you straight away and waits for you to say what correction to send.
- **The Lead Desk has moved** (planned for Monday morning, to team.kirkcaldydental.co.uk): it stops writing to the old one and tells you. Ask the cloud chat for updated rules before the next session.
