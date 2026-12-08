#!/usr/bin/env python3
"""
Move the prototype tracker's waiting list into the Lead Desk (at the cut-over: DEPLOY.md, part D).

It reads a JSON export of the prototype's leads and activity, maps each lead to an ImportLead
(CONTRACT.md §12.2.15, DESIGN.md §6.12) and posts them to Claude's import endpoint,
POST /api/v1/import, in batches. The token comes from an environment variable, never from
the command line or a file in the repo.

    export LEAD_DESK_TOKEN='kd_...'            # Claude's token, shown once by the installer
    python3 import_from_prototype.py export.json --offline     # map and check only: nothing is sent
    python3 import_from_prototype.py export.json --dry-run     # the server checks it all, saves nothing
    python3 import_from_prototype.py export.json               # the real import (safe to run again)
    python3 import_from_prototype.py export.json --refresh     # also bring leads imported earlier up to date

REFRESH (--refresh, with --dry-run or --offline too)
  Sends `refresh: true`: a lead an earlier run imported (same ref) is updated from the export instead of
  skipped (details, stage, follow-up, tags, background, family members added, new history rows only) and
  answers "updated" or "unchanged". A Stop tag goes in the payload as `stop` and the server sets it; a Stop is
  never lifted. A refresh queues nothing: no text, no email, no Dentally push or note. New refs are created
  as usual (and their Stop set through the Stop route, as without --refresh).

"She already got the opener." Everyone in the prototype has already had their first text and
email from the sign-up form, so every lead is sent with `text_sent_at` and `first_email_sent_at`
(the sign-up time unless the export says otherwise). The server then takes each person's
one-text slot and queues no first email and no opener. This tool never sends a message itself.

STAFF TEXTS IN THE PROTOTYPE'S OUTBOX (README I10)
  Sent ones go across as `staff_texts` with status "sent", so they show as Sent and count toward
  the Lead Desk's 3-per-person limit. Ones still "queued" stop the run by default (they are listed
  by id, never by content): let Claude's prototype run deliver or block them, export again, and
  re-run. --queued-texts carry queues them in the Lead Desk instead (Claude sends them through
  Dentally, 08:00-21:00, after every re-check), but only one waiting text per person and never past
  the 3-per-person limit: the server drops the rest (warning staff_text_dropped, kept in the history);
  --queued-texts note keeps them as history only.

THE EXPORT
  Either a list of lead objects (the shape of the prototype's `leads` collection), or
      {"leads": [...] or {id: lead}, "activity": [...], "outbox": [...], "users": {...}}
  Lead fields read (all optional except name): id, sheetRow(s), metaLeadId(s), name, phone, email,
  postcode, source, ad, signedUp, familyAnswer, peopleOnForm, dentallyId, dob, address, members[
  {name, dob, dentallyId}], stage, tags[], followUp, owner, attempts, background, needs[], lostReason,
  pendingDetails{dob, address, postcode, family[], synced}, manual, createdAt, updatedAt, and the
  optional overrides textSentAt / firstEmailSentAt (a time, or null for "it did not go").
  Activity rows: {leadId, kind, outcome, text, by, at} (or an `activity` list inside each lead).
  `users` (or --user-map FILE) maps the prototype's user ids to Lead Desk sign-in emails, so the
  owner and "who did it" carry over. Unmapped ids import as no owner / "System".

WHAT IT PRINTS
  Prototype ids, results and warning codes only. Never a name, number, email, date of birth or
  address. --out writes the mapped payload (it DOES hold personal data: chmod 600, delete it after).

Exit code: 0 when every lead was sent and answered, 1 on any error, 2 on bad usage.
"""
from __future__ import annotations

import argparse
import datetime as dt
import hashlib
import ipaddress
import json
import os
import re
import unicodedata
import secrets
import ssl
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from collections import Counter
from typing import Any

DEFAULT_URL = "https://team.kirkcaldydental.co.uk"
TOKEN_ENV = "LEAD_DESK_TOKEN"
URL_ENV = "LEAD_DESK_URL"
MAX_BATCH = 100
MAX_BODY = 900_000  # the API refuses bodies over 1 MiB; keep each request under this
USER_AGENT = "lead-desk-import/1.0"

STAGES = {
    "new": "new", "awaiting": "awaiting", "waiting": "awaiting", "waiting for reply": "awaiting",
    "tocall": "tocall", "to call": "tocall", "callback": "callback", "call back": "callback",
    "complete": "complete", "on the list": "complete", "booked": "booked", "booked in": "booked",
    "lost": "lost", "not going ahead": "lost",
}
SOURCES = {
    "facebook": "facebook", "fb": "facebook", "meta": "facebook", "instagram": "instagram", "ig": "instagram",
    "website": "website", "web": "website", "banner": "banner", "leaflet": "leaflet", "flyer": "leaflet",
    "fbgroups": "fbgroups", "fb groups": "fbgroups", "facebook groups": "fbgroups", "phone": "phone",
    "walk-in": "walk_in", "walk in": "walk_in", "walk_in": "walk_in", "word of mouth": "word_of_mouth",
    "word_of_mouth": "word_of_mouth", "other": "other",
}
WHO_FOR = {"just me": "adult", "me": "adult", "adult": "adult", "myself": "adult", "family": "family",
           "my family": "family", "child": "child", "my child": "child", "children": "child"}
# Prototype tag (lower case, dashes and colons folded) → the server's tag alias.
TAGS = {
    "wrong number": "Wrong number",
    "phone not working use email": "Phone not working: use email",
    "asked about private": "Asked about private",
    "moved away": "Moved away",
    "duplicate": "Duplicate",
}
# The server works these out from the phone number itself.
DERIVED_TAGS = {"landline"}
STOP_TAG = re.compile(r"\b(stop|stopped|do not contact|don'?t contact|unsubscribe[d]?|opted out)\b", re.I)
ACTIVITY_KINDS = {"call": "call_out", "call_out": "call_out", "call_in": "call_in", "whatsapp": "whatsapp",
                  "email": "email", "note": "note", "details": "details", "stage": "stage", "system": "system",
                  "claude": "claude", "reply": "reply", "question": "question", "next_step": "next_step"}
CALL_OUTCOMES = {"no answer": "no_answer", "left voicemail": "voicemail", "voicemail": "voicemail",
                 "call back": "callback", "callback": "callback", "got details": "got_details",
                 "wrong number": "wrong_number", "not interested": "not_interested",
                 "prefers messages": "prefers_messages", "skip": "skip", "ask hamza": "ask_hamza"}


class UsageError(Exception):
    pass


# ---------------------------------------------------------------------------- time
def _london_offset(naive_local: dt.datetime) -> dt.timedelta:
    """Europe/London offset for a local wall-clock time."""
    try:
        from zoneinfo import ZoneInfo
        return naive_local.replace(tzinfo=ZoneInfo("Europe/London")).utcoffset() or dt.timedelta(0)
    except Exception:  # no tz database on this machine (some Windows Pythons)
        return _uk_rule(naive_local)


def _uk_rule(naive_local: dt.datetime) -> dt.timedelta:
    """BST by hand: from 01:00 on the last Sunday of March to 02:00 (local) on the last Sunday of October."""
    y = naive_local.year

    def last_sunday(month: int) -> dt.datetime:
        d = dt.datetime(y, month, 31)
        return d - dt.timedelta(days=(d.weekday() + 1) % 7)

    start = last_sunday(3).replace(hour=1)
    end = last_sunday(10).replace(hour=2)
    return dt.timedelta(hours=1) if start <= naive_local < end else dt.timedelta(0)


ISO_RX = re.compile(r"^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,9}))?)?)?\s*(Z|[+-]\d{2}:?\d{2})?$")


def to_iso(v: Any) -> tuple[str | None, bool]:
    """(ISO-8601 with an offset, had_a_time). Naive times are UK local. None if unreadable or empty."""
    if v is None or v == "":
        return None, False
    if isinstance(v, dict):  # a Firestore-style timestamp
        secs = v.get("seconds", v.get("_seconds"))
        if isinstance(secs, (int, float)):
            return dt.datetime.fromtimestamp(secs, dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%S+00:00"), True
        return None, False
    if isinstance(v, (int, float)) and v > 10**9:  # epoch seconds or milliseconds
        secs = v / 1000 if v > 10**11 else v
        return dt.datetime.fromtimestamp(secs, dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%S+00:00"), True
    if not isinstance(v, str):
        return None, False
    m = ISO_RX.match(v.strip())
    if not m:
        return None, False
    y, mo, d, hh, mm, ss, _frac, off = m.groups()
    has_time = hh is not None
    try:
        local = dt.datetime(int(y), int(mo), int(d), int(hh or 0), int(mm or 0), int(ss or 0))
    except ValueError:
        return None, False
    if off is None:
        o = _london_offset(local)
        sign = "+" if o >= dt.timedelta(0) else "-"
        secs = abs(int(o.total_seconds()))
        off = f"{sign}{secs // 3600:02d}:{secs % 3600 // 60:02d}"
    elif off == "Z":
        off = "+00:00"
    elif ":" not in off:
        off = off[:3] + ":" + off[3:]
    return local.strftime("%Y-%m-%dT%H:%M:%S") + off, has_time


def to_dob(v: Any) -> str | None:
    """YYYY-MM-DD from 'YYYY-MM-DD' or 'DD/MM/YYYY' (as typed in the prototype). Never guessed otherwise."""
    if not isinstance(v, str) or not v.strip():
        return None
    s = v.strip()
    m = re.match(r"^(\d{4})-(\d{1,2})-(\d{1,2})$", s)
    if m:
        y, mo, d = int(m[1]), int(m[2]), int(m[3])
    else:
        m = re.match(r"^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})$", s)
        if not m:
            return None
        d, mo, y = int(m[1]), int(m[2]), int(m[3])
    try:
        return dt.date(y, mo, d).isoformat()
    except ValueError:
        return None


# ---------------------------------------------------------------------------- helpers
def s(v: Any) -> str:
    return v.strip() if isinstance(v, str) else ""


def split_name(full: str) -> tuple[str, str | None]:
    parts = full.split()
    return (parts[0] if parts else ""), (" ".join(parts[1:]) or None)


def national_digits(phone: str) -> str:
    d = re.sub(r"\D", "", phone)
    if d.startswith("0044"):
        d = d[4:]
    elif d.startswith("44") and (phone.strip().startswith("+") or len(d) >= 12):
        d = d[2:]
    d = d.lstrip("0")
    return "0" + d if d else ""


def is_mobile(phone: str) -> bool:
    return national_digits(phone).startswith("07")


def fold(t: str) -> str:
    return re.sub(r"\s+", " ", re.sub(r"[–—:\-–—,]+", " ", t.lower())).strip()


_FOLD = {"ß": "ss", "æ": "ae", "œ": "oe", "ø": "o", "ł": "l", "đ": "d", "ð": "d", "þ": "th", "ı": "i", "ħ": "h"}


def norm_name(n: str) -> str:
    """The match key for "the same person twice in one export": the server's Text::nameKey (lower-case; accents,
    ß/æ/ł/ø folded; apostrophes of any kind removed; hyphens and other punctuation as spaces; single-spaced), so
    "Siobhán O’Neill" and "siobhan o'neill" match here as they do in the server's name match (name_hmac, CONTRACT
    M40). A same-key member is only dropped when the dates of birth agree too (see map_persons)."""
    n = "".join(_FOLD.get(c, c) for c in n.lower())
    n = "".join(c for c in unicodedata.normalize("NFKD", n) if not unicodedata.combining(c))
    n = re.sub(r"['\u2018\u2019\u201b\u02bc\u02b9`\u00b4]+", "", n)
    n = re.sub(r"[\W_]+", " ", n)
    return re.sub(r"\s+", " ", n).strip()


def listify(v: Any) -> list:
    if v is None:
        return []
    return v if isinstance(v, list) else [v]


# ---------------------------------------------------------------------------- export
def load_export(path: str) -> tuple[list[dict], list[dict], list[dict], dict[str, str]]:
    with open(path, encoding="utf-8") as fh:
        data = json.load(fh)

    def rows(v: Any) -> list[dict]:
        if isinstance(v, dict):
            return [{"id": k, **x} if isinstance(x, dict) and "id" not in x else x for k, x in v.items() if isinstance(x, dict)]
        return [x for x in (v or []) if isinstance(x, dict)]

    if isinstance(data, list):
        return rows(data), [], [], {}
    if not isinstance(data, dict):
        raise UsageError("The export must be a JSON list of leads or an object with a 'leads' key.")
    leads = rows(data.get("leads"))
    activity = rows(data.get("activity") or data.get("activities") or data.get("acts"))
    outbox = rows(data.get("outbox"))
    return leads, activity, outbox, parse_users(data.get("users") or {})


def parse_users(u: Any) -> dict[str, str]:
    out: dict[str, str] = {}
    if isinstance(u, dict):
        for k, v in u.items():
            email = v if isinstance(v, str) else (v.get("email") if isinstance(v, dict) else None)
            if isinstance(email, str) and "@" in email:
                out[str(k)] = email.strip().lower()
    elif isinstance(u, list):
        for v in u:
            if isinstance(v, dict) and isinstance(v.get("email"), str) and v.get("id") is not None:
                out[str(v["id"])] = v["email"].strip().lower()
    return out


# ---------------------------------------------------------------------------- mapping
QUEUED_STATUSES = ("queued", "pending", "waiting")
SENT_STATUSES = ("sent", "done", "delivered")
QUEUED_MODES = ("stop", "carry", "note")


class Mapped:
    def __init__(self) -> None:
        self.leads: list[dict] = []
        self.not_sent: list[tuple[str, str]] = []          # (ref, reason)
        self.notes: dict[str, list[str]] = {}               # ref → local warning codes
        self.stops: dict[str, str] = {}                     # ref → "sms" | "email"
        self.people = 0
        self.queued: list[tuple[str, str]] = []             # (prototype lead id, outbox id) texts still waiting

    def note(self, ref: str, code: str) -> None:
        self.notes.setdefault(ref, []).append(code)


def map_export(leads: list[dict], activity: list[dict], outbox: list[dict], users: dict[str, str], queued_mode: str = "stop") -> Mapped:
    """queued_mode is what happens to prototype texts still waiting to send (README I10):
    stop = list them and send nothing (deliver or block them in the prototype first, then export again);
    carry = queue them in the Lead Desk, where Claude sends them through Dentally with every re-check;
    note = keep them as history only (never sent)."""
    out = Mapped()
    acts_by_lead: dict[str, list[dict]] = {}
    for a in activity:
        if a.get("leadId") is not None:
            acts_by_lead.setdefault(str(a["leadId"]), []).append(a)
    texts_by_lead: dict[str, list[str]] = {}
    staff_by_lead: dict[str, list[dict]] = {}
    notes_by_lead: dict[str, list[dict]] = {}
    for o in outbox:
        status = s(o.get("status")).lower()
        lid = o.get("leadId")
        if lid is None:
            continue
        body = s(o.get("body"))
        by = o.get("by")
        actor = ("user:" + users[str(by)]) if by not in (None, "") and str(by) in users else None
        if status in SENT_STATUSES:
            at, _ = to_iso(o.get("sentAt") or o.get("at"))
            if at:
                texts_by_lead.setdefault(str(lid), []).append(at)
                if body:  # a staff text the prototype sent: it counts toward the Lead Desk's 3-per-person limit
                    staff_by_lead.setdefault(str(lid), []).append({"status": "sent", "body": body, "sent_at": at, **({"by": actor} if actor else {})})
        elif status in QUEUED_STATUSES:
            out.queued.append((str(lid), str(o.get("id") or "?")))
            q_at, _ = to_iso(o.get("at"))
            if queued_mode == "carry" and body:
                staff_by_lead.setdefault(str(lid), []).append({"status": "queued", "body": body, **({"queued_at": q_at} if q_at else {}), **({"by": actor} if actor else {})})
            elif queued_mode == "note" and q_at:
                notes_by_lead.setdefault(str(lid), []).append({"at": q_at, "actor": actor or "system", "kind": "note",
                                                              "text": ("Text waiting in the old tracker, never sent" + (f": {body}" if body else ""))[:5000]})
    seen: set[str] = set()

    def sort_key(l: dict) -> str:
        return to_iso(l.get("signedUp"))[0] or "9999"

    for lead in sorted(leads, key=sort_key):
        pid = lead.get("id")
        if pid is not None and str(pid).strip():
            ref = "proto:" + str(pid).strip()
        elif isinstance(lead.get("sheetRow"), int):
            ref = f"sheet:{lead['sheetRow']}"
        else:
            out.not_sent.append(("(no id)", "no prototype id or sheet row"))
            continue
        if len(ref) > 64:
            out.not_sent.append((ref[:64], "prototype id longer than 58 characters"))
            continue
        if ref in seen:
            out.not_sent.append((ref, "the same prototype id twice in the export"))
            continue
        seen.add(ref)
        il = map_lead(lead, ref, acts_by_lead.get(str(pid), []) + listify(lead.get("activity")),
                      texts_by_lead.get(str(pid), []), users, out)
        if il is not None:
            if staff_by_lead.get(str(pid)):
                il["staff_texts"] = staff_by_lead[str(pid)][:10]
            if notes_by_lead.get(str(pid)):
                il["activity"] = sorted(il["activity"] + notes_by_lead[str(pid)], key=lambda r: r["at"])
            out.leads.append(il)
            out.people += len(il["persons"])
    return out


def map_lead(l: dict, ref: str, acts: list[dict], outbox_texts: list[str], users: dict[str, str], out: Mapped) -> dict | None:
    name = re.sub(r"\s+", " ", s(l.get("name")))
    if not name:
        out.not_sent.append((ref, "no name"))
        return None
    stage = STAGES.get(s(l.get("stage")).lower())
    if stage is None:
        out.not_sent.append((ref, "unknown stage"))
        return None

    signed, _ = to_iso(l.get("signedUp") or l.get("signed_up_at"))
    if signed is None:
        # The one prototype row without a sign-up time: the earliest thing known about it, flagged.
        cands = [to_iso(l.get("createdAt"))[0]] + [to_iso(a.get("at"))[0] for a in acts] + [to_iso(l.get("updatedAt"))[0]]
        cands = sorted(c for c in cands if c)
        if not cands:
            out.not_sent.append((ref, "no sign-up time and nothing to estimate it from"))
            return None
        signed = cands[0]
        out.note(ref, "signed_up_estimated")

    phone = s(l.get("phone"))
    email = s(l.get("email"))
    manual = l.get("manual") is True
    il: dict[str, Any] = {"ref": ref, "name": name, "signed_up_at": signed, "stage": stage}
    if phone:
        il["phone"] = phone
    if email:
        il["email"] = email
    if s(l.get("postcode")):
        il["postcode"] = s(l.get("postcode")).upper()
    src = s(l.get("source")).lower()
    il["source"] = SOURCES.get(src, "other")
    if src and src not in SOURCES:
        out.note(ref, "source_other")
    if s(l.get("ad")) or s(l.get("adName")):
        il["ad_name"] = s(l.get("ad")) or s(l.get("adName"))

    # Every Facebook lead id and sheet row folded into this person (Monday's upsert matches on them).
    rows = [r for r in listify(l.get("sheetRow")) + listify(l.get("sheetRows")) if isinstance(r, int) and r > 0]
    if rows:
        il["sheet_rows"] = sorted(set(rows))
    metas = [str(m).strip() for m in listify(l.get("metaLeadId")) + listify(l.get("metaLeadIds")) if m not in (None, "")]
    if metas:
        il["meta_lead_ids"] = sorted(set(metas))

    who = WHO_FOR.get(s(l.get("familyAnswer")).lower())
    if who:
        il["form_who_for"] = who
    if isinstance(l.get("peopleOnForm"), int) and l["peopleOnForm"] >= 1:
        il["form_people"] = l["peopleOnForm"]

    # Next step: a follow-up with a time becomes a call-back for anyone on shift (the server decides).
    fu_at, fu_has_time = to_iso(l.get("followUp"))
    if fu_at:
        il["follow_up"] = {"at": fu_at, "has_time": fu_has_time}
    elif l.get("followUp"):
        out.note(ref, "follow_up_unreadable")

    owner = l.get("owner")
    if owner not in (None, "", "claude"):
        if str(owner) in users:
            il["owner_email"] = users[str(owner)]
        else:
            out.note(ref, "owner_not_mapped")
    if isinstance(l.get("attempts"), int) and l["attempts"] >= 0:
        il["attempts"] = l["attempts"]

    # Tags: known ones carry over; "Landline" is worked out from the number; the rest go into the notes.
    tags, loose = [], []
    for t in listify(l.get("tags")):
        if not isinstance(t, str) or not t.strip():
            continue
        f = fold(t)
        if f in TAGS:
            tags.append(TAGS[f])
        elif f in DERIVED_TAGS:
            continue
        else:
            loose.append(t.strip())
        if STOP_TAG.search(t):
            out.stops[ref] = "email" if re.search(r"e-?mail", t, re.I) else "sms"
    if any(l.get(k) for k in ("stop", "stopped", "doNotContact", "do_not_contact")):
        out.stops.setdefault(ref, "sms")
    if tags:
        il["tags"] = sorted(set(tags))

    # The old tracker's "needs" (V1.2 F3): sent as they are. The server drops the ones it works out itself (DOB,
    # address, family) and keeps the rest, such as "CONFIRM NAME (could be ...)", under the person's Still needed.
    needs = [s(n) for n in listify(l.get("needs")) if isinstance(n, str) and s(n)]
    if needs:
        il["needs"] = needs[:20]
    # "What they've told us" (V1.2 F1): {channel: one short line}, only the channels the person used.
    told = l.get("told_us")
    if isinstance(told, dict):
        tl = {k: s(v)[:600] for k, v in told.items() if k in ("whatsapp", "messenger", "text", "email", "call") and isinstance(v, str) and s(v)}
        if tl:
            il["told_us"] = tl

    background = [s(l.get("background"))]
    if loose:
        background.append("Tags in the old tracker: " + "; ".join(loose))
        out.note(ref, "tag_kept_in_notes")
    if stage == "lost" and s(l.get("lostReason")):
        background.append("Not going ahead (old tracker): " + s(l.get("lostReason")))
    bg = "\n\n".join(b for b in background if b)
    if bg:
        il["background"] = bg

    # "She already got the opener": the sign-up form texted and emailed her when she signed up.
    def override(*keys: str) -> tuple[bool, str | None]:
        for k in keys:
            if k in l:
                return True, to_iso(l[k])[0]
        return False, None

    has_t, t_at = override("textSentAt", "text_sent_at", "smsSentAt")
    if not has_t:
        texted = sorted(outbox_texts)
        if not manual and phone and is_mobile(phone):
            t_at = signed  # the form's opener (its exact time isn't in the prototype)
        elif texted:
            t_at = texted[0]
    if t_at is not None:
        il["text_sent_at"] = t_at
    has_e, e_at = override("firstEmailSentAt", "first_email_sent_at", "emailSentAt")
    if not has_e and not manual and email:
        e_at = signed
    if e_at is not None:
        il["first_email_sent_at"] = e_at

    consent_src = "import" if manual else {"facebook": "meta_form", "instagram": "meta_form", "website": "website_form"}.get(il["source"], "import")
    il["consent"] = {"source": consent_src, "at": signed}

    il["persons"] = map_persons(l, name, il.get("postcode"), ref, out)
    il["activity"] = map_activity(acts, users, ref, out)
    return il


def map_persons(l: dict, name: str, postcode: str | None, ref: str, out: Mapped) -> list[dict]:
    first, last = split_name(name)
    main: dict[str, Any] = {"role": "main", "first_name": first}
    if last:
        main["last_name"] = last
    pd = l.get("pendingDetails") if isinstance(l.get("pendingDetails"), dict) else None
    pending = pd is not None and pd.get("synced") is not True
    did = l.get("dentallyId")
    has_did = did not in (None, "")

    dob_raw = l.get("dob") or (pd.get("dob") if pd else None)
    if pending and pd.get("dob"):
        dob_raw = pd.get("dob")
    if dob_raw:
        dob = to_dob(dob_raw)
        if dob:
            main["dob"] = dob
        else:
            out.note(ref, "dob_unreadable:persons.0")
    addr = s(l.get("address")) or (s(pd.get("address")) if pd else "")
    if pending and s(pd.get("address")):
        addr = s(pd.get("address"))
    if addr:
        main["address_line1"] = addr.split(",")[0].strip()
    pc = (s(pd.get("postcode")).upper() if pending and pd and s(pd.get("postcode")) else None) or postcode
    if pc:
        main["postcode"] = pc
    if has_did:
        main["dentally_patient_id"] = str(did)
        if pending:
            # A new DOB or address for someone already in Dentally: the import can't queue that update.
            out.note(ref, "pending_update_not_synced")
    elif pending and (main.get("dob") or main.get("address_line1")):
        main["pending"] = True  # → Claude's push_dentally creates them
    persons = [main]
    # name key -> the dates of birth already taken under it (None: someone with no DOB)
    named: dict[str, list[str | None]] = {norm_name(name): [main.get("dob")]}

    def add_member(full: str, dob_raw: Any, did: Any, is_pending: bool, idx: int) -> None:
        full = re.sub(r"\s+", " ", full).strip()
        if not full:
            out.note(ref, f"member_without_name:{idx}")
            return
        key = norm_name(full)
        dob = to_dob(dob_raw) if dob_raw else None
        # The same person listed twice: the same name AND the same date of birth (or one side has none). A father
        # and son with the same name, or "René" and "Rene" born years apart, are two people (as the server keeps
        # them apart), so both are kept.
        seen = named.get(key)
        if seen is not None and (dob is None or any(d is None or d == dob for d in seen)):
            out.note(ref, f"member_duplicate_dropped:{idx}")
            return
        named.setdefault(key, []).append(dob)
        f, la = split_name(full)
        m: dict[str, Any] = {"role": "member", "first_name": f}
        if la:
            m["last_name"] = la
        if dob_raw:
            d = to_dob(dob_raw)
            if d:
                m["dob"] = d
            else:
                out.note(ref, f"dob_unreadable:persons.{len(persons)}")
        if did not in (None, ""):
            m["dentally_patient_id"] = str(did)
        elif is_pending:
            m["pending"] = True
        persons.append(m)

    for i, mem in enumerate(listify(l.get("members"))):
        if isinstance(mem, dict):
            add_member(s(mem.get("name")) or " ".join(x for x in (s(mem.get("first_name")), s(mem.get("last_name"))) if x),
                       mem.get("dob"), mem.get("dentallyId"), False, i)
    if pd:
        for i, line in enumerate(listify(pd.get("family"))):
            if not isinstance(line, str):
                continue
            # "John Smith 07/07/1967" or "John Smith, 07/07/1967"
            m = re.match(r"^(.*?)[\s,]+(\d{1,2}[/.\-]\d{1,2}[/.\-]\d{4}|\d{4}-\d{2}-\d{2})\s*$", line.strip())
            nm, d = (m[1], m[2]) if m else (line, None)
            add_member(nm.strip(" ,"), d, None, pending, i)
            if not pending:
                out.note(ref, "synced_family_without_dentally_id")
    return persons


def map_activity(acts: list[dict], users: dict[str, str], ref: str, out: Mapped) -> list[dict]:
    rows = []
    unmapped = 0
    for a in acts:
        at, _ = to_iso(a.get("at"))
        if at is None:
            continue
        kind_in = s(a.get("kind")).lower()
        outcome = s(a.get("outcome"))
        text = s(a.get("text"))
        if kind_in == "sms":
            # The prototype's queued texts are history only; the import keeps them as notes so they
            # aren't shown as "the one text".
            kind, text = "note", ("Text in the old tracker" + (f" ({outcome})" if outcome else "") + (f": {text}" if text else ""))
            outcome = ""
        else:
            kind = ACTIVITY_KINDS.get(kind_in, kind_in or "system")
        if kind in ("call_out", "call_in"):
            outcome = CALL_OUTCOMES.get(outcome.lower(), outcome)
        by = a.get("by")
        if by == "claude":
            actor = "claude"
        elif by not in (None, "") and str(by) in users:
            actor = "user:" + users[str(by)]
        else:
            actor = "system"
            if by not in (None, ""):
                unmapped += 1
        row: dict[str, Any] = {"at": at, "actor": actor, "kind": kind}
        if outcome:
            row["outcome"] = outcome[:40]
        if text:
            row["text"] = text[:5000]
        rows.append(row)
    if unmapped:
        out.note(ref, f"activity_user_not_mapped:{unmapped}")
    rows.sort(key=lambda r: r["at"])
    return rows


def chunks(leads: list[dict], size: int) -> list[list[dict]]:
    """Batches of at most `size` leads whose JSON stays under MAX_BODY."""
    out: list[list[dict]] = []
    cur: list[dict] = []
    cur_bytes = 0
    for il in leads:
        n = len(json.dumps(il, separators=(",", ":"), ensure_ascii=False).encode()) + 1
        if cur and (len(cur) >= size or cur_bytes + n > MAX_BODY):
            out.append(cur)
            cur, cur_bytes = [], 0
        cur.append(il)
        cur_bytes += n
    if cur:
        out.append(cur)
    return out


# ---------------------------------------------------------------------------- HTTP
class Api:
    def __init__(self, base: str, token: str, cafile: str | None, x_kd_auth: bool) -> None:
        self.base = base.rstrip("/")
        self.token = token
        self.x_kd_auth = x_kd_auth
        self.ctx = ssl.create_default_context(cafile=cafile) if base.startswith("https://") else None

    def call(self, method: str, path: str, body: Any = None, key: str | None = None) -> tuple[int, Any]:
        data = None if body is None else json.dumps(body, separators=(",", ":"), ensure_ascii=False).encode()
        headers = {"Accept": "application/json", "User-Agent": USER_AGENT}
        headers["X-KD-Authorization" if self.x_kd_auth else "Authorization"] = "Bearer " + self.token
        if data is not None:
            # One key per request of this run: a retry after a lost answer replays it instead of
            # running it twice, and a later run gets fresh answers ("skipped: already_imported").
            headers["Content-Type"] = "application/json"
            headers["Idempotency-Key"] = key or ("import:" + hashlib.sha256(data).hexdigest()[:40])
        for attempt in range(1, 6):
            req = urllib.request.Request(self.base + path, data=data, method=method, headers=headers)
            try:
                with urllib.request.urlopen(req, timeout=120, context=self.ctx) as r:
                    return r.status, json.loads(r.read() or b"null")
            except urllib.error.HTTPError as e:
                raw = e.read()
                try:
                    payload = json.loads(raw or b"null")
                except ValueError:
                    payload = {"detail": raw[:200].decode("utf-8", "replace")}
                if e.code == 429 and attempt < 5:
                    wait = int(e.headers.get("Retry-After") or 30)
                    print(f"  rate limited: waiting {wait}s")
                    time.sleep(min(wait, 120))
                    continue
                if e.code >= 500 and attempt < 3:
                    time.sleep(3 * attempt)  # 5xx answers aren't stored, so the same key runs again
                    continue
                return e.code, payload
            except (urllib.error.URLError, TimeoutError, ConnectionError) as e:
                if attempt < 3:
                    time.sleep(3 * attempt)
                    continue
                raise SystemExit(f"Can't reach {self.base}: {getattr(e, 'reason', e)}")
        return 0, None


def problem(status: int, payload: Any) -> str:
    if not isinstance(payload, dict):
        return f"HTTP {status}"
    code = payload.get("code") or payload.get("error") or ""
    hint = {
        "token_invalid": f"the token in ${TOKEN_ENV} was not accepted",
        "scope_missing": "the token has no import:write any more (it ends at the time set in Settings › Claude & API, by default Mon 23 Nov 12:00 UTC) or lacks a scope",
        "https_required": "use the https:// address",
        "not_installed": "the Lead Desk isn't installed yet: run /install/ first",
        "validation_failed": "the server refused a field",
        "idempotency_conflict": "an earlier request used the same key with a different body",
    }.get(code, "")
    errs = payload.get("errors")
    extra = f" fields: {', '.join(sorted(errs))[:400]}" if isinstance(errs, dict) else ""
    return f"HTTP {status} {code}{' (' + hint + ')' if hint else ''}{extra}"


def check_base(url: str, allow_http: bool) -> str:
    u = urllib.parse.urlparse(url)
    if u.scheme == "https" and u.hostname:
        return url
    if u.scheme == "http" and allow_http and u.hostname:
        try:
            local = u.hostname == "localhost" or ipaddress.ip_address(u.hostname).is_loopback
        except ValueError:
            local = False
        if local:
            return url
    raise UsageError("Use the https:// address (plain http only with --allow-http on this computer).")


# ---------------------------------------------------------------------------- main
def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__.split("\n\n")[0], epilog=f"Token: set ${TOKEN_ENV}. Address: --base-url or ${URL_ENV}.")
    ap.add_argument("export", help="the prototype export (JSON)")
    mode = ap.add_mutually_exclusive_group()
    mode.add_argument("--dry-run", action="store_true", help="the server checks every lead and saves nothing")
    mode.add_argument("--offline", action="store_true", help="map and check here only; nothing is sent anywhere")
    ap.add_argument("--base-url", default=os.environ.get(URL_ENV, DEFAULT_URL), help=f"default {DEFAULT_URL}")
    ap.add_argument("--user-map", help="JSON file: {prototype user id: Lead Desk email}")
    ap.add_argument("--batch", type=int, default=50, help="leads per request (1-100, default 50)")
    ap.add_argument("--limit", type=int, help="only the first N leads (oldest sign-ups first)")
    ap.add_argument("--out", help="write the mapped payload here (it holds personal data; chmod 600)")
    ap.add_argument("--report", help="write the results here as JSON (ids, results and warning codes only)")
    ap.add_argument("--cafile", help="trust this CA certificate (a local test server only)")
    ap.add_argument("--allow-http", action="store_true", help="allow http://127.0.0.1 or localhost (local tests only)")
    ap.add_argument("--x-kd-auth", action="store_true", help="send the token as X-KD-Authorization (if the host strips Authorization)")
    ap.add_argument("--refresh", action="store_true",
                    help="update leads an earlier run imported (same ref) instead of skipping them; works with --dry-run and --offline")
    ap.add_argument("--reapply-stops", action="store_true", help="also set Stop on leads an earlier run already imported (if that run failed part-way)")
    ap.add_argument("--queued-texts", choices=QUEUED_MODES, default="stop",
                    help="prototype texts still waiting to send: stop (default: list them, send nothing; deliver or block them "
                         "in the prototype first), carry (queue them here for Claude to send through Dentally), note (history only)")
    args = ap.parse_args(argv)

    try:
        if not 1 <= args.batch <= MAX_BATCH:
            raise UsageError("--batch must be 1 to 100.")
        leads, activity, outbox, users = load_export(args.export)
        if args.user_map:
            with open(args.user_map, encoding="utf-8") as fh:
                users.update(parse_users(json.load(fh)))
        base = None if args.offline else check_base(args.base_url, args.allow_http)
        token = os.environ.get(TOKEN_ENV, "").strip()
        if not args.offline and not token:
            raise UsageError(f"Set ${TOKEN_ENV} to Claude's token first (or use --offline).")
    except (UsageError, OSError, ValueError) as e:
        print(f"Error: {e}", file=sys.stderr)
        return 2

    m = map_export(leads, activity, outbox, users, args.queued_texts)
    if args.limit is not None:
        m.leads = m.leads[: max(0, args.limit)]
    if args.refresh:
        # The server sets the Stop itself when it updates a lead imported earlier (never lifts one).
        for il in m.leads:
            if il["ref"] in m.stops:
                il["stop"] = m.stops[il["ref"]]
        print("Refresh: leads imported earlier (same ref) will be updated, not skipped, and nothing is queued for them. "
              "Work done in the Lead Desk since the import is kept (warnings crm_newer:...). Refs new to the Lead Desk "
              "are created as on a normal import: their pending Dentally pushes, waiting texts (--queued-texts) and "
              "Stop notes are queued as usual.")
    print(f"Export: {len(leads)} leads, {len(activity)} activity rows, {len(outbox)} outbox rows, {len(users)} users mapped.")
    print(f"Mapped: {len(m.leads)} leads ({sum(len(x['persons']) for x in m.leads)} people named), "
          f"{sum(len(x['activity']) for x in m.leads)} history rows, {len(m.not_sent)} not sendable, {len(m.stops)} with a Stop tag.")
    print(f"Openers already sent: text {sum(1 for x in m.leads if x.get('text_sent_at'))}, "
          f"first email {sum(1 for x in m.leads if x.get('first_email_sent_at'))} (nothing will be sent again).")
    for ref, why in m.not_sent:
        print(f"  NOT SENT {ref}: {why}")
    if m.queued:
        print(f"Texts still waiting in the prototype's outbox: {len(m.queued)} "
              + {"stop": "(nothing will be sent: see below)", "carry": "(queued here: Claude sends them through Dentally, 08:00-21:00, with every re-check; at most one waiting per person, never past 3)",
                 "note": "(kept as history only: never sent)"}[args.queued_texts])
        for lid, oid in m.queued:
            print(f"  QUEUED TEXT lead proto:{lid} (outbox {oid})")
        if args.queued_texts == "stop":
            print("Stopped: the prototype still has texts waiting to send. Let Claude's prototype run deliver or block them "
                  "(cut-over step 3 in DEPLOY.md), export again, then re-run. Or pass --queued-texts carry (send them from "
                  "the Lead Desk) or --queued-texts note (history only).", file=sys.stderr)
            return 2
    tally = Counter(c.split(":")[0] for codes in m.notes.values() for c in codes)
    for code, n in sorted(tally.items()):
        refs = [r for r, codes in m.notes.items() if any(c.split(":")[0] == code for c in codes)]
        print(f"  note {code} ×{n}: {', '.join(refs[:12])}{' …' if len(refs) > 12 else ''}")
    if args.out:
        fd = os.open(args.out, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        if hasattr(os, "fchmod"):
            os.fchmod(fd, 0o600)  # also when the file was already there
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            json.dump({"leads": m.leads}, fh, ensure_ascii=False, indent=1)
        print(f"Payload written to {args.out} (personal data: delete it when done).")
    if args.offline:
        print("Offline: nothing was sent.")
        return 1 if m.not_sent else 0
    if not m.leads:
        print("Nothing to send.")
        return 1

    api = Api(base, token, args.cafile, args.x_kd_auth)
    st, ping = api.call("GET", "/api/v1/ping")
    if st != 200:
        print("Ping failed: " + problem(st, ping), file=sys.stderr)
        return 1
    scopes = set(ping.get("scopes") or [])
    need = {"import:write"} | ({"stop:write"} if m.stops else set())
    if not need <= scopes:
        print(f"The token is missing {', '.join(sorted(need - scopes))} (import:write ends at the time set in Settings › "
              f"Claude & API: by default Mon 23 Nov 12:00 UTC).", file=sys.stderr)
        return 1
    print(f"Server {api.base} answers (server time {ping.get('server_time')}). {'DRY RUN: nothing will be saved.' if args.dry_run else 'Importing.'}")

    run_id = time.strftime("%Y%m%dT%H%M%S") + "-" + secrets.token_hex(4)
    results: list[dict] = []
    failed = False
    for b, chunk in enumerate(chunks(m.leads, args.batch), start=1):
        body = {"leads": chunk, "dry_run": True} if args.dry_run else {"leads": chunk}
        if args.refresh:
            body["refresh"] = True
        st, res = api.call("POST", "/api/v1/import", body,
                           key=f"import:{run_id}:{'dry' if args.dry_run else 'real'}{':refresh' if args.refresh else ''}:{b}")
        if st != 200 or not isinstance(res, dict) or not isinstance(res.get("results"), list):
            print(f"  batch {b}: " + problem(st, res), file=sys.stderr)
            print("  Leads before the failing one may already be in. Fix it and run again: imported ones are skipped.", file=sys.stderr)
            failed = True
            break
        results.extend(res["results"])
        c = Counter(r.get("result") for r in res["results"])
        print(f"  batch {b}: {len(chunk)} sent · " + ", ".join(f"{k} {v}" for k, v in sorted(c.items())))

    # Stops carried over: set on the lead the import made, or on the existing lead it matched
    # (the person said stop, whichever sign-up it was). Done even if a later batch failed.
    stopped, left = [], []
    if args.dry_run:
        if m.stops:
            print(f"  would set Stop on {len(m.stops)}: {', '.join(sorted(m.stops))}")
    else:
        for r in results:
            ref = r.get("ref")
            if ref not in m.stops or not r.get("id"):
                continue
            if args.refresh and (r.get("result") in ("updated", "unchanged") or
                                 {"erased", "merged"} & set(r.get("warnings") or [])):
                continue  # the refresh set it on the server (or the lead is gone)
            again = r.get("result") == "skipped" and "already_imported" in (r.get("warnings") or [])
            if again and not args.reapply_stops:
                left.append(ref)
                continue
            st, res = api.call("POST", f"/api/v1/leads/{urllib.parse.quote(str(r['id']))}/stop",
                               {"channels": ["all"], "how": m.stops[ref], "note": "Carried over from the prototype tracker"},
                               key=f"import-stop:{run_id}:{ref}"[:128])
            if st == 200:
                stopped.append(ref)
            else:
                print(f"  STOP NOT SET for {ref}: " + problem(st, res), file=sys.stderr)
                failed = True
        if left:
            print(f"  {len(left)} with a Stop tag were imported by an earlier run, which set their Stop "
                  f"({', '.join(left)}). If that run failed part-way, run again with --reapply-stops.")

    print("\nResults")
    for r in results:
        w = ",".join(r.get("warnings") or [])
        print(f"  {str(r.get('ref')):28} {str(r.get('result')):8} {r.get('id') or ''} {w}")
    c = Counter(r.get("result") for r in results)
    wt = Counter(w.split(":")[0] for r in results for w in (r.get("warnings") or []))
    if args.refresh:
        print(f"\nRefresh: updated {c.get('updated', 0)}, unchanged {c.get('unchanged', 0)}, created {c.get('created', 0)}, "
              f"skipped {c.get('skipped', 0)}.")
    print(f"\n{'Dry run' if args.dry_run else 'Done'}: " + ", ".join(f"{k} {v}" for k, v in sorted(c.items()))
          + (f" · stops applied {len(stopped)}" if stopped else "") + f" · of {len(m.leads)} sent.")
    if wt:
        print("Server warnings: " + ", ".join(f"{k} ×{v}" for k, v in sorted(wt.items())))
    if args.report:
        fd = os.open(args.report, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        if hasattr(os, "fchmod"):
            os.fchmod(fd, 0o600)
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            json.dump({"dry_run": args.dry_run, "refresh": args.refresh, "results": results, "not_sent": m.not_sent, "notes": m.notes,
                       "stops_applied": stopped}, fh, indent=1)
    if len(results) != len(m.leads):
        failed = True
    return 1 if failed or m.not_sent else 0


if __name__ == "__main__":
    sys.exit(main())
