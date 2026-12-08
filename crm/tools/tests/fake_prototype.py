"""
A synthetic prototype export for testing tools/import_from_prototype.py.

EVERYTHING HERE IS INVENTED. Surnames are obviously fictional, mobiles are Ofcom drama
numbers (07700 900xxx), the landline is Ofcom's 01632 960xxx range, postcodes are in the
non-existent KY99 district, emails are @example.test and addresses are "Example Road" and
similar. Nothing is, or is derived from, a real patient.

The shape follows the prototype's collections (leads, activity, outbox) and the fields its
lead-desk.html reads and writes.
"""
from __future__ import annotations

import copy

OWNER = "owner@example.test"
RECEPTION = "reception@example.test"
USERS = {"u-owner-1": OWNER, "u-recep-2": RECEPTION}


def lead(i: int, first: str, last: str, **kw) -> dict:
    base = {
        "id": f"TEST{i:02d}",
        "sheetRow": 100 + i,
        "name": f"{first} {last}",
        "phone": f"07700 900{200 + i}",
        "email": f"{first.lower()}.{last.lower()}@example.test",
        "postcode": "KY99 9ZZ",
        "source": "facebook",
        "familyAnswer": "Just me",
        "peopleOnForm": None,
        "dentallyId": None,
        "dob": None,
        "address": None,
        "signedUp": f"2026-11-{1 + (i % 13):02d}T10:{i:02d}:00",
        "background": "",
        "members": [],
        "stage": "awaiting",
        "needs": ["Date of birth", "Address"],
        "tags": [],
        "followUp": "2026-11-16",
        "updatedAt": "2026-11-14T09:30:00Z",
        "updatedBy": "claude",
        "ad": "Ad A",
    }
    base.update(kw)
    return base


def build() -> dict:
    leads = [
        lead(1, "Morven", "Testwood"),
        lead(2, "Callum", "Sampleton", stage="complete", dentallyId=900101, dob="1980-05-04",
             address="12 Example Road, Kirkcaldy", needs=[], followUp=None, familyAnswer="Family", peopleOnForm=3,
             members=[{"name": "Isla Sampleton", "dob": "2014-02-03", "dentallyId": 900102},
                      {"name": "Euan Sampleton", "dob": "2016-07-08", "dentallyId": 900103}]),
        lead(3, "Fiona", "Fixture", stage="callback", followUp="2026-11-16T17:30", attempts=1, owner="u-recep-2"),
        lead(4, "Rory", "Mockridge", stage="lost", lostReason="Not interested – has a dentist", followUp=None),
        lead(5, "Kirsty", "Dummett", phone="01632 960015", tags=["Landline"]),
        lead(6, "Lewis", "Placeholder", tags=["Phone not working – use email"]),
        lead(7, "Ailsa", "Testwell", tags=["Wrong number"], stage="awaiting", followUp=None),
        lead(8, "Duncan", "Specimen", tags=["Said STOP by text"], stage="awaiting"),
        lead(9, "Eilidh", "Proforma", tags=["Two tracker records – check"], source="instagram", ad=None,
             needs=["Date of birth", "CONFIRM NAME (could be Eilidh Sampleford)"]),
        # Details taken on a call in the prototype, not yet in Dentally (typed DD/MM/YYYY), plus family lines.
        lead(10, "Struan", "Templeman", familyAnswer="Family", peopleOnForm=3, stage="complete", needs=[], followUp=None,
             pendingDetails={"dob": "12/08/1984", "address": "4 Sample Street, Kirkcaldy", "postcode": "KY99 8ZZ",
                             "family": ["Morag Templeman 01/02/2015", "Gregor Templeman, 03/04/2017", ""],
                             "takenBy": "u-recep-2", "at": "2026-11-13T11:00:00Z", "synced": False}),
        # A new address for someone already in Dentally, still waiting (the import can't queue that update).
        lead(11, "Catriona", "Sampleford", dentallyId=900111, dob="1975-01-02", stage="awaiting",
             pendingDetails={"dob": None, "address": "9 Test Avenue", "postcode": None, "family": [], "synced": False}),
        # Added by hand (walk-in): the sign-up form never texted or emailed them.
        lead(12, "Hamish", "Exampleton", source="walk-in", manual=True, ad=None, sheetRow=None,
             createdBy="u-owner-1", signedUp="2026-11-12T15:05:00.000Z"),
        # No sign-up time in the export: estimated from the earliest activity, and flagged.
        lead(13, "Shona", "Testcase", signedUp=None),
        # The sheet says the form's text did NOT go (an explicit null) and gives the email time.
        lead(14, "Ewan", "Fakeham", textSentAt=None, firstEmailSentAt="2026-11-02T11:00:00Z"),
        # An impossible date of birth: dropped with a note, never guessed.
        lead(15, "Iona", "Mockett", dob="31/02/1990", address="Rosebank Cottage", stage="awaiting"),
        # The same mobile as TEST01 (a second sign-up): the server matches it to the first one.
        lead(16, "Morven", "Testwood-Second", phone="07700900201", email="other.address@example.test"),
    ]
    activity = [
        {"leadId": "TEST03", "kind": "call", "outcome": "No answer", "text": "", "by": "u-recep-2", "at": "2026-11-12T10:05:00.000Z"},
        {"leadId": "TEST03", "kind": "call", "outcome": "Call back", "text": "Ring back 2026-11-16 17:30. after work", "by": "u-recep-2", "at": "2026-11-13T14:20:00.000Z"},
        {"leadId": "TEST03", "kind": "sms", "outcome": "Text queued", "text": "Hi Fiona, reminder ...", "by": "u-owner-1", "at": "2026-11-11T09:00:00.000Z"},
        {"leadId": "TEST10", "kind": "details", "outcome": "Got details", "text": "DOB 12/08/1984\n4 Sample Street KY99 8ZZ", "by": "u-recep-2", "at": "2026-11-13T11:00:00.000Z"},
        {"leadId": "TEST10", "kind": "stage", "outcome": "", "text": "To call → On the list", "by": "u-recep-2", "at": "2026-11-13T11:01:00.000Z"},
        {"leadId": "TEST12", "kind": "system", "outcome": "Added by hand", "text": "Source: walk-in", "by": "u-owner-1", "at": "2026-11-12T15:05:00.000Z"},
        {"leadId": "TEST13", "kind": "note", "outcome": "", "text": "Rang the clinic number", "by": "u-gone-9", "at": "2026-11-09T12:00:00.000Z"},
        {"leadId": "TEST13", "kind": "call", "outcome": "Left voicemail", "text": "", "by": "claude", "at": "2026-11-10T12:00:00.000Z"},
    ]
    outbox = [
        {"leadId": "TEST12", "to": "07700 900212", "body": "Hi Hamish ...", "status": "sent", "by": "u-owner-1", "at": "2026-11-12T16:00:00.000Z"},
    ]
    return {"leads": leads, "activity": activity, "outbox": outbox, "users": copy.deepcopy(USERS)}


def personal_values(export: dict) -> list[str]:
    """Every name, number, email, DOB and address in the export (for "never printed" checks)."""
    vals = []
    for l in export["leads"]:
        for k in ("name", "phone", "email", "dob", "address"):
            if l.get(k):
                vals.append(str(l[k]))
        for m in l.get("members", []):
            vals.append(m["name"])
        pd = l.get("pendingDetails") or {}
        for k in ("dob", "address"):
            if pd.get(k):
                vals.append(pd[k])
        vals += [f for f in pd.get("family", []) if f]
    return vals
