"""
Offline tests for the pure helpers of tools/verify_upload_zip.py (no root, no Apache, no database).

    python3 -m unittest discover -s crm/tools/tests -v
"""
from __future__ import annotations

import re
import sys
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent))
sys.path.insert(0, str(HERE))

import fake_prototype  # noqa: E402
import verify_upload_zip as vz  # noqa: E402


class SecretNeedles(unittest.TestCase):
    def setUp(self) -> None:
        self.ex = fake_prototype.build()
        self.n = vz.secret_needles(self.ex)

    def test_dob_iso_form(self) -> None:
        self.assertEqual(vz.iso_dob("12/08/1984"), ["12/08/1984", "1984-08-12"])
        self.assertEqual(vz.iso_dob("1980-05-04"), ["1980-05-04"])

    def test_every_phone_is_a_needle_as_digits(self) -> None:
        for l in self.ex["leads"]:
            self.assertIn(re.sub(r"\D", "", l["phone"]).lstrip("0"), self.n["phone"])
        self.assertTrue(all(p.isdigit() and len(p) == 10 for p in self.n["phone"]))

    def test_emails_dobs_addresses_and_notes_are_needles(self) -> None:
        other = set(self.n["other"])
        for l in self.ex["leads"]:
            self.assertIn(l["email"], other)
        for want in ["1980-05-04", "2014-02-03", "1984-08-12", "01/02/2015", "2015-02-01", "2017-04-03",
                     "12 Example Road", "4 Sample Street", "9 Test Avenue", "Rosebank Cottage", "Hi Hamish", "Rang the clinic number"]:
            self.assertIn(want, other)

    def test_postcodes_and_first_names_are_not_secret_needles(self) -> None:
        # Postcodes are plain until the rest of S2: a needle for them would always fail the scan. Surnames are
        # their own needle list (encrypted since M40: checked in every column but the postcode ones).
        joined = " ".join(self.n["other"])
        self.assertNotIn("KY99", joined)
        self.assertNotIn("Sampleton", joined)
        self.assertIn("Sampleton", self.n["name"])
        self.assertIn("Testwood-Second", self.n["name"])

    def test_name_columns_match_the_php_allow_list(self) -> None:
        php = (HERE.parent.parent / "api" / "tests" / "test_97_free_text_search.php").read_text()
        m = re.search(r"'deferred_s2' => \[(.*?)\]", php, re.S)
        self.assertIsNotNone(m)
        self.assertEqual(set(re.findall(r"'([a-z_]+\.[a-z_]+)'", m.group(1))), vz.NAME_COLUMNS)

    def test_no_sql_reads_a_dropped_plain_name_column(self) -> None:
        """After 0018 lead.name / first_name / name_norm and person.first_name / last_name / name_norm are gone: a
        query that selects one fails with "Unknown column" (the erasure check did, before 6 Dec)."""
        src = (HERE.parent / "verify_upload_zip.py").read_text(encoding="utf-8")
        allowed_alter = "ALTER TABLE"  # the simulated pre-0014 upgrade adds its own old columns
        bad = []
        for q in re.findall(r"SELECT[^\"]*?FROM\s+`?(?:lead|person)`?[^\"]*", src):
            if allowed_alter in q:
                continue
            cols = q.split("FROM")[0]
            if re.search(r"(?<![\w.])(?:name|first_name|last_name|name_norm)(?![\w])", re.sub(r"CONCAT_WS\('[^']*',", "", cols)):
                bad.append(q[:80])
        self.assertEqual(bad, [])
        self.assertIn("name_enc IS NULL, first_name_enc IS NULL, name_hmac IS NULL", src)


class ApacheSlowClients(unittest.TestCase):
    """Red-team R12: the Apache config the zip check serves with limits slow clients (slowloris)."""

    def setUp(self) -> None:
        self.conf = vz.apache_conf(Path("/tmp/x"), Path("/tmp/site"), "/usr/lib/apache2/modules/libphp8.3.so")

    def test_mod_reqtimeout_is_loaded_with_header_and_body_limits(self) -> None:
        self.assertIn("LoadModule reqtimeout_module /usr/lib/apache2/modules/mod_reqtimeout.so", self.conf)
        self.assertRegex(self.conf, r"RequestReadTimeout header=20-40,MinRate=500 body=20,MinRate=500")

    def test_workers_timeout_and_keepalive_are_bounded(self) -> None:
        self.assertRegex(self.conf, r"(?m)^Timeout 30$")
        self.assertRegex(self.conf, r"(?m)^KeepAliveTimeout 5$")
        self.assertRegex(self.conf, r"(?m)^MaxRequestWorkers \d+$")


if __name__ == "__main__":
    unittest.main()
