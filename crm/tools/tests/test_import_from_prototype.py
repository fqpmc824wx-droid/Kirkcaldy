"""
Offline tests for tools/import_from_prototype.py (no network, synthetic data only).

    python3 -m unittest discover -s crm/tools/tests -v
"""
from __future__ import annotations

import contextlib
import io
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent))
sys.path.insert(0, str(HERE))

import import_from_prototype as imp  # noqa: E402
import fake_prototype  # noqa: E402


def mapped():
    ex = fake_prototype.build()
    m = imp.map_export(ex["leads"], ex["activity"], ex["outbox"], imp.parse_users(ex["users"]))
    return ex, m, {x["ref"]: x for x in m.leads}


class TimeTests(unittest.TestCase):
    def test_naive_times_are_uk_local(self):
        self.assertEqual(imp.to_iso("2026-11-08T14:22:00"), ("2026-11-08T14:22:00+00:00", True))
        self.assertEqual(imp.to_iso("2026-07-08T14:22"), ("2026-07-08T14:22:00+01:00", True))
        self.assertEqual(imp.to_iso("2026-11-08T14:22:00.123Z"), ("2026-11-08T14:22:00+00:00", True))
        self.assertEqual(imp.to_iso("2026-11-16"), ("2026-11-16T00:00:00+00:00", False))
        self.assertEqual(imp.to_iso({"seconds": 0}), ("1970-01-01T00:00:00+00:00", True))
        self.assertEqual(imp.to_iso("not a time"), (None, False))
        self.assertEqual(imp.to_iso("2026-02-30T10:00"), (None, False))

    def test_bst_rule_without_tz_database(self):
        import datetime as dt
        for when in (dt.datetime(2026, 3, 29, 0, 30), dt.datetime(2026, 3, 29, 2, 30), dt.datetime(2026, 7, 1, 12),
                     dt.datetime(2026, 10, 25, 1, 30), dt.datetime(2026, 10, 25, 3, 0), dt.datetime(2026, 11, 16, 9),
                     dt.datetime(2027, 3, 28, 0, 30), dt.datetime(2027, 3, 28, 2, 30), dt.datetime(2027, 10, 31, 0, 30)):
            self.assertEqual(imp._uk_rule(when), imp._london_offset(when), when)

    def test_dob(self):
        self.assertEqual(imp.to_dob("12/08/1984"), "1984-08-12")
        self.assertEqual(imp.to_dob("1984-08-12"), "1984-08-12")
        self.assertIsNone(imp.to_dob("31/02/1990"))
        self.assertIsNone(imp.to_dob("12/08/84"))  # two-digit years are never guessed


class MappingTests(unittest.TestCase):
    def test_counts_and_refs(self):
        ex, m, by = mapped()
        self.assertEqual(len(m.leads), 16)
        self.assertEqual(m.not_sent, [])
        self.assertTrue(all(r.startswith("proto:TEST") for r in by))
        self.assertTrue(all(len(x["persons"]) >= 1 for x in m.leads))
        self.assertEqual(by["proto:TEST01"]["sheet_rows"], [101])
        self.assertNotIn("sheet_rows", by["proto:TEST12"])

    def test_she_already_got_the_opener(self):
        _, m, by = mapped()
        one = by["proto:TEST01"]
        # The sign-up form texted and emailed at sign-up: both times are sent, so nothing goes again.
        self.assertEqual(one["text_sent_at"], one["signed_up_at"])
        self.assertEqual(one["first_email_sent_at"], one["signed_up_at"])
        self.assertNotIn("text_sent_at", by["proto:TEST05"])           # a landline is never texted
        self.assertIn("first_email_sent_at", by["proto:TEST05"])
        self.assertEqual(by["proto:TEST12"]["text_sent_at"], "2026-11-12T16:00:00+00:00")  # from the outbox
        self.assertNotIn("first_email_sent_at", by["proto:TEST12"])    # added by hand: no form email
        self.assertNotIn("text_sent_at", by["proto:TEST14"])           # explicit null: it didn't go
        self.assertEqual(by["proto:TEST14"]["first_email_sent_at"], "2026-11-02T11:00:00+00:00")
        no_email = [x for x in m.leads if "email" not in x]
        self.assertTrue(all("first_email_sent_at" not in x for x in no_email))

    def test_stage_follow_up_owner_and_consent(self):
        _, m, by = mapped()
        cb = by["proto:TEST03"]
        self.assertEqual(cb["stage"], "callback")
        self.assertEqual(cb["follow_up"], {"at": "2026-11-16T17:30:00+00:00", "has_time": True})
        self.assertEqual(cb["owner_email"], fake_prototype.RECEPTION)
        self.assertEqual(by["proto:TEST01"]["follow_up"], {"at": "2026-11-16T00:00:00+00:00", "has_time": False})
        self.assertEqual(by["proto:TEST01"]["consent"]["source"], "meta_form")
        self.assertEqual(by["proto:TEST12"]["consent"]["source"], "import")
        self.assertEqual(by["proto:TEST12"]["source"], "walk_in")
        self.assertEqual(by["proto:TEST09"]["source"], "instagram")
        self.assertEqual(by["proto:TEST02"]["form_who_for"], "family")
        self.assertEqual(by["proto:TEST01"]["form_who_for"], "adult")
        self.assertIn("Not going ahead (old tracker): Not interested", by["proto:TEST04"]["background"])

    def test_tags_and_stops(self):
        _, m, by = mapped()
        self.assertEqual(by["proto:TEST06"]["tags"], ["Phone not working: use email"])
        self.assertEqual(by["proto:TEST07"]["tags"], ["Wrong number"])
        self.assertNotIn("tags", by["proto:TEST05"])  # "Landline" is worked out from the number
        self.assertIn("Tags in the old tracker: Two tracker records", by["proto:TEST09"]["background"])
        self.assertEqual(m.stops, {"proto:TEST08": "sms"})

    def test_needs_carried_over(self):
        # V1.2 F3: the old tracker's needs go across as they are (the server keeps the warnings, drops DOB/address).
        _, m, by = mapped()
        self.assertEqual(by["proto:TEST09"]["needs"], ["Date of birth", "CONFIRM NAME (could be Eilidh Sampleford)"])
        self.assertEqual(by["proto:TEST01"]["needs"], ["Date of birth", "Address"])
        self.assertNotIn("needs", by["proto:TEST02"])  # an empty list is left out

    def test_persons(self):
        _, m, by = mapped()
        fam = by["proto:TEST02"]["persons"]
        self.assertEqual([p["role"] for p in fam], ["main", "member", "member"])
        self.assertEqual(fam[0], {"role": "main", "first_name": "Callum", "last_name": "Sampleton", "dob": "1980-05-04",
                                  "address_line1": "12 Example Road", "postcode": "KY99 9ZZ", "dentally_patient_id": "900101"})
        self.assertEqual(fam[1]["dentally_patient_id"], "900102")
        pend = by["proto:TEST10"]["persons"]
        self.assertEqual(pend[0]["dob"], "1984-08-12")
        self.assertEqual(pend[0]["address_line1"], "4 Sample Street")
        self.assertEqual(pend[0]["postcode"], "KY99 8ZZ")
        self.assertTrue(pend[0]["pending"])
        self.assertEqual([(p["first_name"], p.get("dob"), p.get("pending")) for p in pend[1:]],
                         [("Morag", "2015-02-01", True), ("Gregor", "2017-04-03", True)])  # the empty line is dropped
        upd = by["proto:TEST11"]["persons"][0]
        self.assertEqual(upd["dentally_patient_id"], "900111")
        self.assertNotIn("pending", upd)
        self.assertIn("pending_update_not_synced", m.notes["proto:TEST11"])
        self.assertNotIn("dob", by["proto:TEST15"]["persons"][0])
        self.assertIn("dob_unreadable:persons.0", m.notes["proto:TEST15"])
        self.assertIn("signed_up_estimated", m.notes["proto:TEST13"])
        self.assertEqual(by["proto:TEST13"]["signed_up_at"], "2026-11-09T12:00:00+00:00")

    def test_same_person_twice_in_one_family_is_sent_once(self):
        """Duplicate family members in one export (case, spacing, accents, apostrophes) are dropped, as the server
        matches same-name people on the normalised name (it stores names encrypted, M40)."""
        self.assertEqual(imp.norm_name("Siobhán O'Néill"), imp.norm_name("  siobhan   ONEILL "))
        self.assertNotEqual(imp.norm_name("Morag Murray"), imp.norm_name("Morven Murray"))
        ex = fake_prototype.build()
        lead = next(x for x in ex["leads"] if x["id"] == "TEST02")
        lead["members"] = list(lead.get("members") or []) + [{"name": "ISLA  sampleton", "dob": "2014-02-03"}, {"name": "Ísla Sampleton"}]
        m = imp.map_export(ex["leads"], ex["activity"], ex["outbox"], imp.parse_users(ex["users"]))
        fam = {x["ref"]: x for x in m.leads}["proto:TEST02"]["persons"]
        self.assertEqual([p["first_name"] for p in fam].count("Isla"), 1)
        self.assertEqual(len(fam), 3)

    def test_same_name_different_dob_is_two_people(self):
        """Only the same name AND the same date of birth (or one side without one) is the same person twice: a
        father and son, "René" and "Rene" years apart, "O'Neil"/"ONeil" or "Smith-Jones"/"Smith Jones" with other
        dates of birth are all kept (as the server keeps them apart). Every member dropped leaves a note."""
        ex = fake_prototype.build()
        lead = next(x for x in ex["leads"] if x["id"] == "TEST02")
        lead["members"] = [
            {"name": "René Sampleton", "dob": "1950-03-03"},
            {"name": "Rene Sampleton", "dob": "2016-06-06"},       # a grandson: kept
            {"name": "Callum Sampleton", "dob": "2015-01-01"},     # a son with the main person's name: kept
            {"name": "Sean O'Neil", "dob": "2012-01-01"},
            {"name": "Sean ONeil", "dob": "2019-01-01"},           # kept
            {"name": "Ana Smith-Jones", "dob": "2010-01-01"},
            {"name": "Ana Smith Jones", "dob": "2011-01-01"},      # kept
            {"name": "Sean O’Neil", "dob": "01/01/2012"},           # the same as Sean O'Neil 2012: dropped
            {"name": "RENE sampleton"},                            # no DOB: the same name already there, dropped
        ]
        m = imp.map_export(ex["leads"], ex["activity"], ex["outbox"], imp.parse_users(ex["users"]))
        fam = {x["ref"]: x for x in m.leads}["proto:TEST02"]["persons"]
        got = [(p["first_name"], p.get("last_name"), p.get("dob")) for p in fam]
        self.assertEqual(got, [
            ("Callum", "Sampleton", "1980-05-04"),
            ("René", "Sampleton", "1950-03-03"), ("Rene", "Sampleton", "2016-06-06"), ("Callum", "Sampleton", "2015-01-01"),
            ("Sean", "O'Neil", "2012-01-01"), ("Sean", "ONeil", "2019-01-01"),
            ("Ana", "Smith-Jones", "2010-01-01"), ("Ana", "Smith Jones", "2011-01-01"),
        ])
        notes = m.notes["proto:TEST02"]
        self.assertIn("member_duplicate_dropped:7", notes)
        self.assertIn("member_duplicate_dropped:8", notes)
        self.assertEqual(len([n for n in notes if n.startswith("member_duplicate_dropped:")]), 2)

    def test_norm_name_is_the_servers_name_key(self):
        """The same folding as the server's Text::nameKey (name_hmac): ß/ss, ł, ø, curly apostrophes, hyphens."""
        self.assertEqual(imp.norm_name("Hans Strauß"), imp.norm_name("hans strauss"))
        self.assertEqual(imp.norm_name("Siobhan O’Neil"), imp.norm_name("Siobhan O'Neil"))
        self.assertEqual(imp.norm_name("Siobhan O'Neil"), "siobhan oneil")
        self.assertEqual(imp.norm_name("Ruth Smith-Jones"), "ruth smith jones")
        self.assertEqual(imp.norm_name("ŁUCJA ØVERGAARD"), "lucja overgaard")
        php = (HERE.parent.parent / "api" / "app" / "src" / "Domain" / "Text.php").read_text(encoding="utf-8")
        for k, v in imp._FOLD.items():
            self.assertIn(f"'{k}' => '{v}'", php, f"{k} folds as on the server")

    def test_activity(self):
        _, m, by = mapped()
        acts = by["proto:TEST03"]["activity"]
        self.assertEqual([a["at"] for a in acts], sorted(a["at"] for a in acts))
        self.assertEqual(acts[0]["kind"], "note")  # a prototype text is history, never "the one text"
        self.assertTrue(acts[0]["text"].startswith("Text in the old tracker (Text queued)"))
        self.assertEqual(acts[0]["actor"], "user:" + fake_prototype.OWNER)
        self.assertEqual([(a["kind"], a.get("outcome")) for a in acts[1:]], [("call_out", "no_answer"), ("call_out", "callback")])
        t13 = by["proto:TEST13"]["activity"]
        self.assertEqual(t13[0]["actor"], "system")        # an unknown user id
        self.assertEqual(t13[1]["actor"], "claude")
        self.assertEqual(t13[1]["outcome"], "voicemail")
        self.assertIn("activity_user_not_mapped:1", m.notes["proto:TEST13"])
        kinds = {"call_out", "call_in", "whatsapp", "email", "text", "note", "details", "stage", "next_step", "stop", "reply", "claude", "system", "question"}
        self.assertTrue(all(a["kind"] in kinds for x in m.leads for a in x["activity"]))
        self.assertTrue(all(a["kind"] != "text" for x in m.leads for a in x["activity"]))

    def test_every_time_has_an_offset(self):
        import re
        _, m, _ = mapped()
        rx = re.compile(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$")
        for x in m.leads:
            for k in ("signed_up_at", "text_sent_at", "first_email_sent_at"):
                if k in x:
                    self.assertRegex(x[k], rx)
            self.assertRegex(x["consent"]["at"], rx)
            for a in x["activity"]:
                self.assertRegex(a["at"], rx)

    def test_bad_rows_are_held_back_not_sent(self):
        leads = [{"id": "A", "name": "", "stage": "new", "signedUp": "2026-11-01T10:00"},
                 {"id": "B", "name": "X Y", "stage": "maybe", "signedUp": "2026-11-01T10:00"},
                 {"id": "C", "name": "X Y", "stage": "new"},
                 {"id": "D", "name": "X Y", "stage": "new", "signedUp": "2026-11-01T10:00"},
                 {"id": "D", "name": "X Y", "stage": "new", "signedUp": "2026-11-01T10:00"}]
        m = imp.map_export(leads, [], [], {})
        self.assertEqual([x["ref"] for x in m.leads], ["proto:D"])
        self.assertEqual(sorted(r for r, _ in m.not_sent), ["proto:A", "proto:B", "proto:C", "proto:D"])

    def test_list_export_shape_uses_sheet_rows(self):
        m = imp.map_export([{"sheetRow": 7, "name": "Test Person", "stage": "complete", "signedUp": "2026-11-01T10:00"}], [], [], {})
        self.assertEqual(m.leads[0]["ref"], "sheet:7")


class BatchTests(unittest.TestCase):
    def test_batches_respect_count_and_size(self):
        small = [{"ref": f"r{i}", "background": "x"} for i in range(7)]
        self.assertEqual([len(c) for c in imp.chunks(small, 3)], [3, 3, 1])
        big = [{"ref": f"b{i}", "background": "y" * 400_000} for i in range(5)]
        sizes = [len(c) for c in imp.chunks(big, 100)]
        self.assertEqual(sum(sizes), 5)
        self.assertTrue(all(s <= 2 for s in sizes))


class CliTests(unittest.TestCase):
    def run_cli(self, *args, env=None):
        out, err = io.StringIO(), io.StringIO()
        old = dict(os.environ)
        try:
            os.environ.pop(imp.TOKEN_ENV, None)
            os.environ.update(env or {})
            with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
                code = imp.main(list(args))
        finally:
            os.environ.clear()
            os.environ.update(old)
        return code, out.getvalue(), err.getvalue()

    def test_queued_prototype_texts_stop_the_run_by_default(self):
        ex = fake_prototype.build()
        ex["outbox"].append({"id": "OB7", "leadId": "TEST03", "to": "07700 900203", "body": "Hi Fiona, reminder from Kirkcaldy Dental & Implant Clinic.", "status": "queued", "by": "u-recep-2", "at": "2026-11-18T20:55:00.000Z"})
        with tempfile.TemporaryDirectory() as t:
            src = Path(t) / "export.json"
            src.write_text(json.dumps(ex))
            code, out, err = self.run_cli(str(src), "--offline")
            self.assertEqual(code, 2, out + err)
            self.assertIn("QUEUED TEXT lead proto:TEST03 (outbox OB7)", out)
            self.assertIn("deliver or block them", err)
            self.assertNotIn("reminder from Kirkcaldy", out + err)  # ids only, never the words
            for v in fake_prototype.personal_values(ex):
                self.assertNotIn(v, out + err)
            code, out, err = self.run_cli(str(src), "--offline", "--queued-texts", "carry")
            self.assertEqual(code, 0, out + err)
            self.assertIn("queued here: Claude sends them through Dentally", out)

    def test_queued_texts_carry_or_note_and_sent_ones_count(self):
        ex = fake_prototype.build()
        ex["outbox"].append({"id": "OB7", "leadId": "TEST03", "body": "Hi Fiona, reminder from Kirkcaldy Dental & Implant Clinic.", "status": "queued", "by": "u-recep-2", "at": "2026-11-18T20:55:00.000Z"})
        users = imp.parse_users(ex["users"])
        carry = {x["ref"]: x for x in imp.map_export(ex["leads"], ex["activity"], ex["outbox"], users, "carry").leads}
        st = carry["proto:TEST03"]["staff_texts"]
        self.assertEqual([x["status"] for x in st], ["queued"])
        self.assertEqual(st[0]["queued_at"], "2026-11-18T20:55:00+00:00")
        self.assertTrue(st[0]["by"].startswith("user:"))
        # The prototype's sent staff text goes across as sent (it counts toward the 3-per-person limit).
        self.assertEqual(carry["proto:TEST12"]["staff_texts"][0]["status"], "sent")
        note = {x["ref"]: x for x in imp.map_export(ex["leads"], ex["activity"], ex["outbox"], users, "note").leads}
        self.assertNotIn("staff_texts", note["proto:TEST03"])
        self.assertTrue(any("never sent" in (a.get("text") or "") for a in note["proto:TEST03"]["activity"]))
        stop = imp.map_export(ex["leads"], ex["activity"], ex["outbox"], users)
        self.assertEqual(stop.queued, [("TEST03", "OB7")])
        self.assertNotIn("staff_texts", {x["ref"]: x for x in stop.leads}["proto:TEST03"])

    def test_offline_prints_no_personal_values_and_needs_no_token(self):
        ex = fake_prototype.build()
        with tempfile.TemporaryDirectory() as t:
            src = Path(t) / "export.json"
            src.write_text(json.dumps(ex))
            payload = Path(t) / "payload.json"
            code, out, err = self.run_cli(str(src), "--offline", "--out", str(payload))
            self.assertEqual(code, 0, out + err)
            self.assertIn("Mapped: 16 leads", out)
            self.assertIn("Offline: nothing was sent.", out)
            for v in fake_prototype.personal_values(ex):
                self.assertNotIn(v, out + err)
            self.assertEqual(oct(payload.stat().st_mode & 0o777), "0o600")
            self.assertEqual(len(json.loads(payload.read_text())["leads"]), 16)

    def test_offline_refresh_puts_the_stop_in_the_payload_and_prints_no_personal_values(self):
        ex = fake_prototype.build()
        with tempfile.TemporaryDirectory() as t:
            src = Path(t) / "export.json"
            src.write_text(json.dumps(ex))
            payload = Path(t) / "payload.json"
            code, out, err = self.run_cli(str(src), "--offline", "--refresh", "--out", str(payload))
            self.assertEqual(code, 0, out + err)
            self.assertIn("Refresh: leads imported earlier (same ref) will be updated", out)
            self.assertIn("Offline: nothing was sent.", out)
            for v in fake_prototype.personal_values(ex):
                self.assertNotIn(v, out + err)
            by = {x["ref"]: x for x in json.loads(payload.read_text())["leads"]}
            self.assertEqual(by["proto:TEST08"]["stop"], "sms")
            self.assertEqual([r for r, x in by.items() if "stop" in x], ["proto:TEST08"])
            # Without --refresh the payload is as before (the Stop goes through the Stop route).
            code, out, err = self.run_cli(str(src), "--offline", "--out", str(payload))
            self.assertEqual(code, 0, out + err)
            self.assertFalse(any("stop" in x for x in json.loads(payload.read_text())["leads"]))

    def test_refresh_against_a_local_fake_server(self):
        """--refresh (and --dry-run --refresh) send refresh: true, count updated/unchanged, and set no Stop the server already set."""
        import http.server
        import threading

        calls: list[tuple[str, str, dict]] = []

        class H(http.server.BaseHTTPRequestHandler):
            def log_message(self, *a):
                pass

            def _send(self, obj):
                data = json.dumps(obj).encode()
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(data)))
                self.end_headers()
                self.wfile.write(data)

            def do_GET(self):
                calls.append(("GET", self.path, {}))
                self._send({"ok": True, "server_time": "2026-12-06T10:00:00Z", "scopes": ["import:write", "stop:write"]})

            def do_POST(self):
                body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
                calls.append(("POST", self.path, body))
                if self.path == "/api/v1/import":
                    res = []
                    for i, il in enumerate(body["leads"]):
                        kind = "created" if il["ref"] == "proto:TEST01" else ("unchanged" if i % 2 else "updated")
                        warn = ["person_name_differs:persons.1", "name_unreadable"] if i == 2 else []
                        res.append({"ref": il["ref"], "id": f"01TESTREFRESH{i:013d}", "result": kind, "persons": [], "warnings": warn})
                    self._send({"results": res, "dry_run": body.get("dry_run", False), "refresh": body.get("refresh", False)})
                else:
                    self._send({"lead": {}})

        srv = http.server.HTTPServer(("127.0.0.1", 0), H)
        threading.Thread(target=srv.serve_forever, daemon=True).start()
        try:
            ex = fake_prototype.build()
            with tempfile.TemporaryDirectory() as t:
                src = Path(t) / "export.json"
                src.write_text(json.dumps(ex))
                base = f"http://127.0.0.1:{srv.server_address[1]}"
                env = {imp.TOKEN_ENV: "kd_test_token"}
                report = Path(t) / "report.json"
                code, out, err = self.run_cli(str(src), "--refresh", "--base-url", base, "--allow-http", "--report", str(report), env=env)
                self.assertEqual(code, 0, out + err)
                # The report holds ids, results and warning codes only: never a name (M40 keeps them encrypted
                # on the server; the tool must not leave them in a file either).
                rep = report.read_text()
                self.assertEqual(oct(report.stat().st_mode & 0o777), "0o600")
                for v in fake_prototype.personal_values(ex):
                    self.assertNotIn(v, rep)
                    self.assertNotIn(v.lower(), rep.lower())
                posts = [c for c in calls if c[0] == "POST" and c[1] == "/api/v1/import"]
                self.assertTrue(posts and all(p[2].get("refresh") is True for p in posts))
                self.assertFalse(any(c[1].endswith("/stop") for c in calls), "the server set the Stop on the updated lead")
                self.assertRegex(out, r"Refresh: updated \d+, unchanged \d+, created 1, skipped 0\.")
                for v in fake_prototype.personal_values(ex):
                    self.assertNotIn(v, out + err)
                calls.clear()
                code, out, err = self.run_cli(str(src), "--refresh", "--dry-run", "--base-url", base, "--allow-http", env=env)
                self.assertEqual(code, 0, out + err)
                posts = [c for c in calls if c[0] == "POST"]
                self.assertTrue(all(p[2].get("refresh") is True and p[2].get("dry_run") is True for p in posts))
                self.assertIn("Dry run:", out)
        finally:
            srv.shutdown()
            srv.server_close()

    def test_refuses_without_token_and_plain_http(self):
        ex = fake_prototype.build()
        with tempfile.TemporaryDirectory() as t:
            src = Path(t) / "export.json"
            src.write_text(json.dumps(ex))
            code, _, err = self.run_cli(str(src), "--dry-run")
            self.assertEqual(code, 2)
            self.assertIn("LEAD_DESK_TOKEN", err)
            code, _, err = self.run_cli(str(src), "--dry-run", "--base-url", "http://team.example.test", env={imp.TOKEN_ENV: "kd_x"})
            self.assertEqual(code, 2)
            self.assertIn("https://", err)
            code, _, err = self.run_cli(str(src), "--dry-run", "--base-url", "http://203.0.113.5", "--allow-http", env={imp.TOKEN_ENV: "kd_x"})
            self.assertEqual(code, 2)  # plain http only to this computer


if __name__ == "__main__":
    unittest.main()
