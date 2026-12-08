#!/usr/bin/env python3
"""
LOCAL ONLY. Check the Hostinger upload end to end, the way the owner will use it:

    sudo python3 crm/tools/verify_upload_zip.py [--zip crm/dist/kd-team-upload.zip] [--keep]

1. Extracts the zip into an empty temp folder laid out like Hostinger
   (<tmp>/domains/team.kirkcaldydental.co.uk/{public_html,app,config,storage}) and re-runs the
   packaging checks on what came out (no secrets, no tests, no node_modules, deny rules present).
2. Serves that public_html with Apache 2.4 + mod_php + TLS (a self-signed certificate) and the
   real .htaccess files, the nearest local stand-in for Hostinger's LiteSpeed.
3. Runs the web installer in PRODUCTION mode against a fresh local database (step 1, then the
   owner's 2-step code, Claude's token shown once, the installer locking itself), then
   `php app/migrate.php` and both cron jobs, as the web user.
4. Signs the owner in with password + code, probes the denies and headers, and runs
   tools/import_from_prototype.py against it with a SYNTHETIC prototype export
   (tools/tests/fake_prototype.py): offline, dry run, real run and a re-run. It then checks
   that the import queued no text and no first email ("she already got the opener").
5. Runs the Sunday go/no-go checks of DEPLOY.md through the API (logins, roles, one-tap links, the lock, Stop).
6. The security hardening on the real stack (docs/SECURITY-HARDENING-PLAN-2026-11-17.md, B2-B8): no phone,
   email, date of birth, address, note or name in any plain column after install + import (postcodes are the
   only plain personal values, until the rest of S2; names are encrypted since M40); search by POST only, never in Apache's access log;
   `php app/cron.php backfill` on a simulated upgrade (0014 waits, the backfill encrypts, 0014 drops); the
   single-person export (no-store) and an erasure that leaves none of the person's values anywhere in the
   database, in storage/logs or in Apache's logs, with the audit chain still verifying.

Needs: root, apache2 + libapache2-mod-php, openssl, unzip, the mariadb client, and the local test
database user (KD_TEST_DB_HOST/PORT/USER/PASS, defaults 127.0.0.1 / 3306 / kd_test / kd_test_pw).
Nothing here contacts anything but 127.0.0.1. All data is synthetic.
"""
from __future__ import annotations

import argparse
import base64
import hashlib
import hmac
import json
import os
import re
import shutil
import socket
import ssl
import struct
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

TOOLS = Path(__file__).resolve().parent
CRM = TOOLS.parent
sys.path.insert(0, str(TOOLS))
sys.path.insert(0, str(TOOLS / "tests"))
import package  # noqa: E402
import fake_prototype  # noqa: E402

HTTP_PORT, HTTPS_PORT = int(os.environ.get("KD_ZIPCHECK_HTTP_PORT", "18180")), int(os.environ.get("KD_ZIPCHECK_HTTPS_PORT", "18543"))
BASE = f"https://127.0.0.1:{HTTPS_PORT}"
DB = {
    "host": os.environ.get("KD_TEST_DB_HOST", "127.0.0.1"),
    "port": os.environ.get("KD_TEST_DB_PORT", "3306"),
    "user": os.environ.get("KD_TEST_DB_USER", "kd_test"),
    "pass": os.environ.get("KD_TEST_DB_PASS", "kd_test_pw"),
    "name": os.environ.get("KD_ZIPCHECK_DB_NAME") or os.environ.get("KD_TEST_DB_PREFIX", "kd_test_") + "zipcheck",
}
OWNER = {"name": "Hamza", "email": fake_prototype.OWNER, "password": "harbour-lamplight-violin-73"}

passed = 0
failed = 0


def check(label: str, ok: bool, extra: str = "") -> bool:
    global passed, failed
    if ok:
        passed += 1
        print(f"  PASS {label}")
    else:
        failed += 1
        print(f"  FAIL {label} {extra}".rstrip())
    return ok


def sh(cmd: list[str], **kw) -> subprocess.CompletedProcess:
    return subprocess.run(cmd, capture_output=True, text=True, **kw)


def sql(q: str, db: str | None = DB["name"]) -> str:
    cmd = ["mariadb", f"-u{DB['user']}", f"-p{DB['pass']}", f"-h{DB['host']}", f"-P{DB['port']}", "-N", "-B"]
    if db:
        cmd.append(db)
    r = sh(cmd + ["-e", q])
    if r.returncode != 0:
        raise SystemExit("mariadb: " + r.stderr.strip())
    return r.stdout.strip()


def totp(secret_b32: str, step: int) -> str:
    key = base64.b32decode(secret_b32.upper() + "=" * (-len(secret_b32) % 8))
    h = hmac.new(key, struct.pack(">Q", step), hashlib.sha1).digest()
    o = h[-1] & 0x0F
    return f"{(struct.unpack('>I', h[o:o + 4])[0] & 0x7FFFFFFF) % 1000000:06d}"


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


class Client:
    """A tiny browser: keeps cookies, sends Origin and the CSRF header, never follows redirects."""

    def __init__(self, base: str, cafile: str) -> None:
        self.base = base
        self.cookies: dict[str, str] = {}
        self.csrf: str | None = None
        self.set_cookies: list[str] = []
        ctx = ssl.create_default_context(cafile=cafile)
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPSHandler(context=ctx))

    def req(self, method: str, path: str, body: bytes | None = None, headers: dict | None = None):
        h = {"Accept": "application/json", "User-Agent": "kd-zipcheck"}
        h.update(headers or {})
        if method not in ("GET", "HEAD"):
            h.setdefault("Origin", BASE)
            if self.csrf:
                h["X-CSRF-Token"] = self.csrf
        if self.cookies:
            h["Cookie"] = "; ".join(f"{k}={v}" for k, v in self.cookies.items())
        r = urllib.request.Request(self.base + path, data=body, method=method, headers=h)
        try:
            res = self.opener.open(r, timeout=60)
        except urllib.error.HTTPError as e:
            res = e
        self.set_cookies = list(res.headers.get_all("Set-Cookie") or [])
        for c in self.set_cookies:
            kv = c.split(";", 1)[0]
            k, _, v = kv.partition("=")
            if v:
                self.cookies[k.strip()] = v
            else:
                self.cookies.pop(k.strip(), None)
        data = res.read()
        return res.status, res.headers, data.decode("utf-8", "replace")

    def get(self, path: str, accept: str = "application/json"):
        return self.req("GET", path, headers={"Accept": accept})

    def form(self, path: str, fields: dict):
        return self.req("POST", path, urllib.parse.urlencode(fields).encode(), {"Content-Type": "application/x-www-form-urlencoded", "Accept": "text/html"})

    def json(self, method: str, path: str, body: dict | None = None):
        st, hd, txt = self.req(method, path, json.dumps(body or {}).encode(), {"Content-Type": "application/json"})
        try:
            j = json.loads(txt) if txt else None
        except ValueError:
            j = None
        if isinstance(j, dict) and j.get("csrf"):
            self.csrf = j["csrf"]
        return st, j


def wait_port(port: int, secs: float = 10) -> bool:
    end = time.time() + secs
    while time.time() < end:
        with socket.socket() as s:
            if s.connect_ex(("127.0.0.1", port)) == 0:
                return True
        time.sleep(0.2)
    return False


def apache_conf(tmp: Path, site: Path, mod_php: str) -> str:
    mods = "/usr/lib/apache2/modules"
    return f"""ServerRoot "/etc/apache2"
ServerName 127.0.0.1
Listen 127.0.0.1:{HTTP_PORT}
Listen 127.0.0.1:{HTTPS_PORT}
PidFile "{tmp}/httpd.pid"
ErrorLog "{tmp}/error.log"
LogLevel warn
LogFormat "%h %t \\"%r\\" %>s %b" kdcommon
CustomLog "{tmp}/access.log" kdcommon
LoadModule mpm_prefork_module {mods}/mod_mpm_prefork.so
LoadModule authz_core_module {mods}/mod_authz_core.so
LoadModule authz_host_module {mods}/mod_authz_host.so
LoadModule dir_module {mods}/mod_dir.so
LoadModule mime_module {mods}/mod_mime.so
LoadModule rewrite_module {mods}/mod_rewrite.so
LoadModule headers_module {mods}/mod_headers.so
LoadModule env_module {mods}/mod_env.so
LoadModule ssl_module {mods}/mod_ssl.so
LoadModule socache_shmcb_module {mods}/mod_socache_shmcb.so
LoadModule reqtimeout_module {mods}/mod_reqtimeout.so
LoadModule php_module {mod_php}
# Slow clients (slowloris, red-team R12): the request headers must arrive within 20 s (up to 40 s while at least
# 500 bytes a second keep coming), the body likewise; a bounded worker pool and short keep-alive. LiteSpeed in
# production has its own equivalents (DEPLOY.md, "Slow clients").
RequestReadTimeout header=20-40,MinRate=500 body=20,MinRate=500
Timeout 30
KeepAliveTimeout 5
MaxRequestWorkers 150
User www-data
Group www-data
TypesConfig /etc/mime.types
SSLSessionCache "shmcb:{tmp}/ssl_cache(512000)"
<Directory />
  AllowOverride None
  Require all denied
</Directory>
<Directory "{site}/public_html">
  AllowOverride All
  Require all granted
</Directory>
<FilesMatch "\\.php$">
  SetHandler application/x-httpd-php
</FilesMatch>
<VirtualHost 127.0.0.1:{HTTP_PORT}>
  DocumentRoot "{site}/public_html"
</VirtualHost>
<VirtualHost 127.0.0.1:{HTTPS_PORT}>
  DocumentRoot "{site}/public_html"
  SSLEngine on
  SSLCertificateFile "{tmp}/cert.pem"
  SSLCertificateKeyFile "{tmp}/key.pem"
</VirtualHost>
"""


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    ap.add_argument("--zip", default=str(CRM / "dist" / package.ZIP_NAME))
    ap.add_argument("--keep", action="store_true", help="keep the temp folder and the database")
    args = ap.parse_args()

    apache = shutil.which("apache2") or ""
    mod_php = next(iter(sorted(Path("/usr/lib/apache2/modules").glob("libphp8*.so"))), None) if Path("/usr/lib/apache2/modules").is_dir() else None
    missing = [n for n, ok in [("root", os.geteuid() == 0), ("apache2", apache), ("libapache2-mod-php", mod_php),
                               ("openssl", shutil.which("openssl")), ("unzip", shutil.which("unzip")),
                               ("mariadb", shutil.which("mariadb")), ("php", shutil.which("php"))] if not ok]
    if missing:
        print("SKIP: needs " + ", ".join(missing))
        return 0
    zpath = Path(args.zip).resolve()
    if not zpath.is_file():
        print(f"No zip at {zpath}: run python3 crm/tools/package.py first.")
        return 1

    tmp = Path(tempfile.mkdtemp(prefix="kd-zipcheck-"))
    site = tmp / "domains" / "team.kirkcaldydental.co.uk"
    site.mkdir(parents=True)
    conf = tmp / "httpd.conf"
    started = False
    try:
        print(f"1. Extract {zpath.name} into an empty folder, as hPanel's File Manager would")
        r = sh(["unzip", "-q", str(zpath), "-d", str(site)])
        check("unzip extracts cleanly", r.returncode == 0, r.stderr)
        tops = sorted(p.name for p in site.iterdir())
        check("exactly public_html, app, config, storage side by side", tops == sorted(package.TOP), str(tops))
        files = package.check(site)  # exits on any refusal
        check(f"packaging checks pass on the extracted files ({len(files)} files)", True)
        check("no config/secret.php shipped", not (site / "config" / "secret.php").exists())
        check("config/ and storage/ extract as 700", all(oct((site / d).stat().st_mode & 0o777) == "0o700" for d in ("config", "storage")),
              " ".join(oct((site / d).stat().st_mode & 0o777) for d in ("config", "storage")))
        check("storage/logs exists and is empty", (site / "storage" / "logs").is_dir() and not any((site / "storage" / "logs").iterdir()))
        sh(["chown", "-R", "www-data:www-data", str(tmp)])

        print("2. Apache 2.4 + mod_php + TLS with the real .htaccess")
        sh(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-subj", "/CN=127.0.0.1", "-days", "2",
            "-addext", "subjectAltName=IP:127.0.0.1", "-keyout", str(tmp / "key.pem"), "-out", str(tmp / "cert.pem")])
        cafile = str(tmp / "cert.pem")
        sql(f"DROP DATABASE IF EXISTS {DB['name']}; CREATE DATABASE {DB['name']} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;", None)
        conf.write_text(apache_conf(tmp, site, str(mod_php)))
        r = sh([apache, "-f", str(conf), "-k", "start"])
        started = r.returncode == 0
        if not check("Apache starts", started and wait_port(HTTPS_PORT), r.stdout + r.stderr):
            return 1
        c = Client(BASE, cafile)
        plain = urllib.request.build_opener(NoRedirect)
        try:
            plain.open(f"http://127.0.0.1:{HTTP_PORT}/api/health", timeout=10)
            st, loc = 200, ""
        except urllib.error.HTTPError as e:
            st, loc = e.code, e.headers.get("Location") or ""
        check("http:// redirects to https://", st == 301 and loc.startswith("https://"), f"{st} {loc}")
        st, j = c.json("GET", "/api/health")
        check("GET /api/health → 200", st == 200 and bool(j and j.get("ok")), str(st))
        stamp = (site / "app" / "BUILD").read_text().strip() if (site / "app" / "BUILD").is_file() else ""
        check("health shows this zip's build (app/BUILD), not 'dev'", bool(stamp) and (j or {}).get("build") == stamp, f"{(j or {}).get('build')} vs {stamp}")
        st, j = c.json("GET", "/api/me")
        check("API says not_installed before the installer runs", st == 503 and (j or {}).get("code") == "not_installed", str(st))

        print("3. The web installer (production mode), migrations and cron")
        st, hd, html = c.get("/install/", "text/html")
        check("installer form served", st == 200 and "Set up the Lead Desk" in html, str(st))
        bad = re.findall(r'<li class="bad">([^<]+)', html)
        check("installer environment checks all green", not bad, "; ".join(bad))
        token = (re.search(r'name="form_token" value="([^"]+)"', html) or [None, ""])[1]
        st, hd, html = c.form("/install/", {
            "action": "setup", "form_token": token, "db_host": DB["host"], "db_port": DB["port"], "db_name": DB["name"],
            "db_user": DB["user"], "db_pass": DB["pass"], "app_url": BASE, "owner_name": OWNER["name"],
            "owner_email": OWNER["email"], "owner_password": OWNER["password"], "owner_password2": OWNER["password"]})
        check("installer step 1 → 303 (secret.php written, migrations run, owner made)", st == 303, f"{st} {re.findall(r'class=.error.>(.*?)</', html)[:2]}")
        sec = site / "config" / "secret.php"
        check("config/secret.php written next to public_html, chmod 600", sec.is_file() and oct(sec.stat().st_mode & 0o777) == "0o600")
        php = sh(["php", "-r", f"$s = require '{sec}'; echo json_encode(['env' => $s['env'], 'enc' => strlen($s['keys']['enc']), 'tt' => $s['allow_time_travel'] ?? false]);"])
        cfg = json.loads(php.stdout or "{}")
        check("production env, fresh 32-byte keys, no time travel", cfg.get("env") == "production" and cfg.get("enc") == 51 and not cfg.get("tt"), php.stdout)
        check("nothing secret landed in public_html", not list((site / "public_html").rglob("secret*.php")))
        st, hd, html = c.get("/install/?step=2", "text/html")
        key = re.sub(r"\s+", "", (re.search(r"Type this key instead: <code>([^<]+)</code>", html) or [None, ""])[1])
        token = (re.search(r'name="form_token" value="([^"]+)"', html) or [None, ""])[1]
        check("installer step 2 shows the QR and the key", "data:image/svg+xml" in html and len(key) >= 16)
        step = int(time.time() // 30)
        st, hd, html = c.form("/install/", {"action": "totp", "form_token": token, "code": totp(key, step)})
        claude = (re.search(r'<code class="token">(kd_[A-Za-z0-9_-]+)</code>', html) or [None, ""])[1]
        check("installer step 2: 2-step code accepted, Claude's token shown once, installer locked", claude.startswith("kd_") and "installer is now locked" in html, str(st))
        crons = re.findall(r"<code>(\* \* \* \* \* php [^<]+|30 7 \* \* \* php [^<]+)</code>", html)
        check("the Done page shows the two cron lines with this server's real path", len(crons) == 2 and all(str(site / "app" / "cron.php") in x for x in crons), str(crons))
        st, _, _ = c.get("/install/", "text/html")
        check("installer refuses a second run (403)", st == 403, str(st))
        as_web = ["runuser", "-u", "www-data", "--"]
        r = sh(as_web + ["php", str(site / "app" / "migrate.php")])
        check("php app/migrate.php: schema up to date", r.returncode == 0 and "up to date" in r.stdout, r.stdout + r.stderr)
        migs = sql("SELECT GROUP_CONCAT(CONCAT(version, ':', status) ORDER BY version) FROM schema_migration")
        want = sorted(p.stem for p in (site / "app" / "migrations").glob("[0-9][0-9][0-9][0-9]_*.php"))
        check(f"all {len(want)} migrations in the zip recorded (0003, the optional audit triggers, may be 'skipped' on a host without TRIGGER)",
              [x.split(":")[0] for x in migs.split(",")] == want and all(x.split(":")[1] in ("applied", "skipped") for x in migs.split(",")), migs)
        r = sh(as_web + ["php", str(site / "app" / "cron.php"), "minute", "--print"])
        check("php app/cron.php minute runs", r.returncode == 0 and r.stdout.strip().startswith("{"), r.stderr)
        r = sh(as_web + ["php", str(site / "app" / "cron.php"), "daily", "--print"])
        daily = json.loads(r.stdout or "{}") if r.returncode == 0 else {}
        check("php app/cron.php daily runs; the audit chain verifies", daily.get("audit_ok") is True, r.stdout + r.stderr)
        check("practice patient seeded", sql("SELECT COUNT(*) FROM `lead` WHERE is_practice = 1") == "1")

        print("4. Sign-in, headers and denies through the real .htaccess")
        u = Client(BASE, cafile)
        st, j = u.json("POST", "/api/auth/login", {"email": OWNER["email"], "password": OWNER["password"]})
        check("owner password → 2-step code asked for", st == 200 and (j or {}).get("state") == "mfa_pending", str(st))
        cookie_ok = "__Host-kd" in u.cookies
        st, j = u.json("POST", "/api/auth/totp", {"code": totp(key, step + 1)})
        check("owner code → signed in (owner 2FA works)", st == 200 and (j or {}).get("state") == "active", f"{st} {j}")
        check("session cookie is __Host-kd", cookie_ok, str(list(u.cookies)))
        st, j = u.json("GET", "/api/me")
        check("GET /api/me as the owner", st == 200 and ((j or {}).get("user") or {}).get("role") == "owner", str(st))
        st, hd, body = c.get("/", "text/html")
        csp = hd.get("Content-Security-Policy") or ""
        check("/ serves the app shell with the strict CSP, HSTS and no-cache", st == 200 and "script-src 'self'" in csp and hd.get("Strict-Transport-Security") == "max-age=31536000" and hd.get("Cache-Control") == "no-cache", f"{st} {csp[:60]}")
        js = next((p.name for p in (site / "public_html" / "assets").glob("app-*.js")), "")
        st, hd, _ = c.get(f"/assets/{js}", "*/*")
        check("hashed JS served as JavaScript, immutable", st == 200 and "javascript" in (hd.get("Content-Type") or "") and "immutable" in (hd.get("Cache-Control") or ""))
        st, hd, _ = c.get("/manifest.webmanifest", "*/*")
        check("manifest served as application/manifest+json", st == 200 and "manifest+json" in (hd.get("Content-Type") or ""))
        for p in ["/.htaccess", "/.user.ini", "/api/.htaccess", "/install/index.php/../../app/bootstrap.php"]:
            st, _, body = c.get(p, "*/*")
            check(f"{p} denied", st in (403, 404) and "<?php" not in body, str(st))
        for p in ["/app/bootstrap.php", "/config/secret.php", "/config/secret.example.php", "/storage/", "/../config/secret.php"]:
            st, _, body = c.get(p, "*/*")
            check(f"{p} not reachable (outside the web root)", st in (400, 403, 404) and "keys" not in body, str(st))
        st, _, body = c.get("/robots.txt", "*/*")
        check("robots.txt allowed and disallows all", st == 200 and "Disallow: /" in body)
        st, _, body = c.get("/assets/", "*/*")
        check("no directory listings", st in (403, 404), str(st))

        print("5. tools/import_from_prototype.py with a synthetic prototype export")
        ex = fake_prototype.build()
        exp = tmp / "export.json"
        exp.write_text(json.dumps(ex))
        tool = [sys.executable, "-I", str(TOOLS / "import_from_prototype.py"), str(exp), "--base-url", BASE, "--cafile", cafile]
        env = {**os.environ, "LEAD_DESK_TOKEN": claude}
        st, j = c.json("GET", "/api/v1/ping")
        check("Claude's API refuses a request with no token", st == 401, str(st))

        def run(*extra: str):
            rep = tmp / f"report-{len(list(tmp.glob('report-*')))}.json"
            r = sh(tool + list(extra) + ["--report", str(rep)], env=env)
            out = r.stdout + r.stderr
            leaked = [v for v in fake_prototype.personal_values(ex) if v in out] + ([claude] if claude in out else [])
            check(f"  import {' '.join(extra) or '(real)'}: prints no names, numbers, emails, dates of birth or the token", not leaked, f"{len(leaked)} leaked")
            return r, (json.loads(rep.read_text()) if rep.exists() else {})

        r = sh(tool + ["--offline"], env={k: v for k, v in env.items() if k != "LEAD_DESK_TOKEN"})
        check("import --offline maps all 16 leads without a token or the network", r.returncode == 0 and "Mapped: 16 leads" in r.stdout, r.stdout[-300:])
        live = "SELECT COUNT(*) FROM `lead` WHERE is_practice = 0"
        r, rep = run("--dry-run")
        res = rep.get("results", [])
        check("import --dry-run: every lead checked, nothing saved", r.returncode == 0 and len(res) == 16 and all(x["result"] == "created" for x in res) and sql(live) == "0",
              f"rc {r.returncode} {r.stdout[-400:]}")
        r, rep = run("--batch", "5")
        res = {x["ref"]: x for x in rep.get("results", [])}
        created = [x for x in res.values() if x["result"] == "created"]
        check("import (real, 4 batches of up to 5): 15 created; the second sign-up with the same mobile matched the first",
              r.returncode == 0 and len(created) == 15 and res.get("proto:TEST16", {}).get("warnings") == ["matches_existing_lead"],
              f"rc {r.returncode} {r.stdout[-600:]}")
        check("import: the reception owner email isn't a user yet → warned, not guessed", "owner_unknown" in res.get("proto:TEST03", {}).get("warnings", []))
        check("import: the impossible DOB was held back, never sent", "dob_unreadable:persons.0" in rep.get("notes", {}).get("proto:TEST15", []))
        check("import: the Stop tag carried over as a full Stop", rep.get("stops_applied") == ["proto:TEST08"] and sql("SELECT stop_all FROM `lead` WHERE import_ref = 'proto:TEST08'") == "1")
        check("import: 15 households, people named as sent", sql(live) == "15" and int(sql("SELECT COUNT(*) FROM person p JOIN `lead` l ON l.id = p.lead_id WHERE l.is_practice = 0")) == sum(len(x["persons"]) for x in package_leads(ex) if x["ref"] != "proto:TEST16"))
        q = "SELECT COUNT(*) FROM outbox o JOIN `lead` l ON l.id = o.lead_id WHERE l.import_ref IS NOT NULL"
        check("she already got the opener: no text and no email queued for anyone imported",
              sql(q + " AND o.action IN ('send_text','send_email') AND o.status IN ('queued','claimed')") == "0")
        check("every imported person's one-text slot is taken (done or cancelled)",
              sql("SELECT COUNT(*) FROM `lead` l WHERE l.import_ref IS NOT NULL AND NOT EXISTS (SELECT 1 FROM outbox o WHERE o.lead_id = l.id AND o.action = 'send_text' AND o.status IN ('done','cancelled'))") == "0")
        check("text and first-email times stored as the form sent them (landline: no text)",
              sql("SELECT CONCAT_WS(',', text_sent_at IS NOT NULL, first_email_sent_at IS NOT NULL) FROM `lead` WHERE import_ref = 'proto:TEST01'") == "1,1"
              and sql("SELECT CONCAT_WS(',', text_sent_at IS NULL, first_email_sent_at IS NOT NULL) FROM `lead` WHERE import_ref = 'proto:TEST05'") == "1,1")
        check("details taken in the prototype go to Dentally: 3 push_dentally queued for that household",
              sql(q + " AND l.import_ref = 'proto:TEST10' AND o.action = 'push_dentally' AND o.status = 'queued'") == "3")
        claim = urllib.request.Request(BASE + "/api/v1/outbox/claim", data=json.dumps({"limit": 100, "actions": ["send_email", "send_text"]}).encode(), method="POST",
                                       headers={"Authorization": "Bearer " + claude, "Content-Type": "application/json", "Idempotency-Key": "zipcheck:claim:1"})
        with urllib.request.urlopen(claim, context=ssl.create_default_context(cafile=cafile), timeout=30) as resp:
            items = json.loads(resp.read())
        check("Claude's outbox claim for emails and texts returns nothing", items.get("items") == [], json.dumps(items)[:200])
        r, rep = run()
        res = rep.get("results", [])
        check("import re-run is safe: everyone skipped, nothing new", r.returncode == 0 and len(res) == 16 and all(x["result"] == "skipped" for x in res) and sql(live) == "15",
              f"rc {r.returncode} {r.stdout[-300:]}")
        check("the re-run leaves the Stop as the first run set it (no second Stop)", rep.get("stops_applied") == [] and "--reapply-stops" in r.stdout
              and sql("SELECT COUNT(*) FROM audit a JOIN `lead` l ON l.public_id = a.entity_id WHERE l.import_ref = 'proto:TEST08' AND a.action LIKE '%stop%'") == "1",
              r.stdout[-300:] + " stop audits: " + sql("SELECT GROUP_CONCAT(a.action) FROM audit a JOIN `lead` l ON l.public_id = a.entity_id WHERE l.import_ref = 'proto:TEST08'"))
        r = sh(as_web + ["php", str(site / "app" / "cron.php"), "daily", "--print"])
        check("audit chain still verifies after the import", json.loads(r.stdout or "{}").get("audit_ok") is True, r.stdout + r.stderr)
        n = sql("SELECT COUNT(*) FROM audit WHERE action IN ('import_lead','import_person') AND actor_type = 'claude'")
        check("every imported row is audited as Claude", int(n or 0) >= 15 + 15, n)

        print("6. The Sunday 18:00 go/no-go checks of DEPLOY.md, through the API")
        go_no_go(u, cafile, site)

        print("7. Security hardening on the real stack: plain columns, search, backfill, export and erasure")
        hardening_checks(u, c, tmp, site, ex, {"key": key, "last": step + 1})
    finally:
        if started:
            sh([apache, "-f", str(conf), "-k", "stop"])
            time.sleep(0.5)
        err = (tmp / "error.log").read_text() if (tmp / "error.log").exists() else ""
        if failed and err:
            print("--- apache error.log ---\n" + err[-3000:])
        if not args.keep:
            try:
                sql(f"DROP DATABASE IF EXISTS {DB['name']}", None)
            except SystemExit:
                pass
            shutil.rmtree(tmp, ignore_errors=True)
        else:
            print(f"kept {tmp} and database {DB['name']}")
    print(f"\nZip check: {passed} passed, {failed} failed")
    return 0 if failed == 0 else 1


def go_no_go(u: "Client", cafile: str, site: Path) -> None:
    """Two logins with roles, Stop with owner-only undo, the lock, the calling window, the audit log."""
    def reauth_then(method: str, path: str, body: dict):
        st, j = u.json(method, path, body)
        if st == 403 and (j or {}).get("code") == "reauth_required":
            u.json("POST", "/api/auth/reauth", {"password": OWNER["password"]})
            st, j = u.json(method, path, body)
        return st, j

    st, j = reauth_then("POST", "/api/users", {"name": "Testrecep", "email": "reception-test@example.test", "role": "reception"})
    url = ((j or {}).get("link") or {}).get("url", "")
    check("owner makes a reception invite link (asks for the password again first)", st == 200 and "/invite/" in url, f"{st} {j}")
    r = Client(BASE, cafile)
    st, j = r.json("POST", "/api/invite/" + url.rstrip("/").rsplit("/", 1)[-1], {"password": "seafront-copper-kettle-58"})
    check("the invite link sets a password and signs reception in", st == 200 and (j or {}).get("state") == "active", f"{st} {j}")
    st, j = r.json("GET", "/api/me")
    check("second login works with the Reception role", st == 200 and ((j or {}).get("user") or {}).get("role") == "reception")
    st, _ = r.json("GET", "/api/audit")
    st2, _ = r.json("GET", "/api/users")
    check("reception can't open the audit log or Team & logins (403)", st == 403 and st2 == 403, f"{st} {st2}")
    device_link_checks(u, cafile, reauth_then)
    st, j = u.json("POST", "/api/queue/claim", {"practice": True})
    lead = (((j or {}).get("card") or {}).get("lead") or {})
    check("owner starts the practice run on the Practice Patient", st == 200 and bool(lead.get("id")), f"{st}")
    st, j = r.json("POST", "/api/queue/claim", {"practice": True})
    held = ((j or {}).get("held_by") or {}).get("name") or ""
    check("the lock: reception is told the owner is on this call (409 lock_held)", st == 409 and (j or {}).get("code") == "lock_held" and held == OWNER["name"], f"{st} {j}")
    st, j = r.json("GET", f"/api/leads/{lead.get('id')}")
    ver = ((j or {}).get("lead") or {}).get("version")
    st, j = r.json("POST", f"/api/leads/{lead.get('id')}/stop", {"version": ver, "channels": ["all"], "how": "phone", "note": "go/no-go test"})
    stop = ((j or {}).get("lead") or {}).get("stop") or {}
    check("Stop works on the Practice Patient (reception presses They said stop)", st == 200 and stop.get("all") is True, f"{st} {j}")
    ver = ((j or {}).get("lead") or {}).get("version")
    st, j = r.json("POST", f"/api/leads/{lead.get('id')}/unstop", {"version": ver, "channels": ["all"], "reason": "test"})
    check("reception can't undo a Stop (403)", st == 403, f"{st} {j}")
    st, j = reauth_then("POST", f"/api/leads/{lead.get('id')}/unstop", {"version": ver, "channels": ["all"], "reason": "go/no-go test"})
    check("the owner can undo it (after the password or code)", st == 200 and not (((j or {}).get("lead") or {}).get("stop") or {}).get("all"), f"{st} {j}")
    st, j = u.json("POST", "/api/practice/reset")
    check("the owner resets the Practice Patient", st == 200, f"{st} {j}")
    import datetime as dt
    try:
        from zoneinfo import ZoneInfo
        local = dt.datetime.now(ZoneInfo("Europe/London"))
    except Exception:
        local = dt.datetime.utcnow()
    hm = local.strftime("%H:%M")
    if "08:02" <= hm < "21:00":
        end = (local - dt.timedelta(minutes=1)).strftime("%H:%M")
        st, j = u.json("PATCH", "/api/settings", {"calling_window_end": end})
        check("narrowing 'Calls close' alone is refused while the last call-back is later (DEPLOY says set both)",
              st == 400 and "last_callback_time" in ((j or {}).get("fields") or {}), f"{st} {j}")
        st, j = u.json("PATCH", "/api/settings", {"calling_window_end": end, "last_callback_time": end})
        check(f"owner narrows the calling window to end at {end} (last call-back {end})", st == 200, f"{st} {j}")
    st, j = r.json("POST", "/api/queue/claim", {})
    check("the calling window is enforced: Ring next refuses, 'Calls open at 08:00.'", st == 422 and (j or {}).get("code") == "outside_window" and "08:00" in str((j or {}).get("detail")), f"{st} {j}")
    st, j = u.json("PATCH", "/api/settings", {"calling_window_end": "22:00"})
    check("a window later than 21:00 is refused", st in (400, 422), f"{st}")
    st, j = u.json("PATCH", "/api/settings", {"calling_window_end": "21:00", "last_callback_time": "20:45"})
    s = (j or {}).get("settings") or {}
    check("the window goes back to 08:00-21:00, last call-back 20:45", st == 200 and s.get("calling_window_end") == "21:00" and s.get("last_callback_time") == "20:45", f"{st}")
    st, j = u.json("GET", "/api/audit/verify")
    check("audit log: the chain verifies", st == 200 and (j or {}).get("ok") is True, f"{st} {j}")
    st, j = u.json("GET", "/api/audit?limit=100")
    acts = {x.get("action") for x in (j or {}).get("items", [])}
    check("audit log shows the new login, the lock, the Stop and its undo, and the import",
          st == 200 and {"user_create", "lock_claim", "stop_set"} <= acts and any("stop" in a and a != "stop_set" for a in acts) and "import_lead" in acts,
          f"{sorted(a for a in acts if a)}")


def device_link_checks(u: "Client", cafile: str, reauth_then) -> None:
    """No-password device links (CONTRACT §2.2) on the real Apache stack: a GET never uses the link up, one POST
    signs the device in with a persistent cookie, a used link refuses, re-auth answers ask_owner, the owner signs it out."""
    st, j = reauth_then("POST", "/api/users", {"name": "Testcaller", "email": "caller-test@example.test", "role": "reception", "sign_in_method": "link"})
    link = (j or {}).get("link") or {}
    uid = ((j or {}).get("user") or {}).get("id", "")
    check("owner adds a reception person with a one-tap link (no password)", st == 200 and link.get("purpose") == "device" and "/invite/" in link.get("url", ""), f"{st} {j}")
    token = link.get("url", "").rstrip("/").rsplit("/", 1)[-1]
    d = Client(BASE, cafile)
    st, j = d.json("GET", "/api/invite/" + token)
    check("opening the link (GET) shows who it is for and does not use it up", st == 200 and (j or {}).get("purpose") == "device" and (j or {}).get("name") == "Testcaller", f"{st} {j}")
    st, j = d.json("POST", "/api/invite/" + token, {"sign_in": True})
    me = (j or {}).get("me") or {}
    check("one tap (POST) signs the device in as a device session",
          st == 200 and (j or {}).get("state") == "active" and (me.get("session") or {}).get("kind") == "device" and (me.get("user") or {}).get("sign_in_method") == "link", f"{st} {j}")
    ck = next((c for c in d.set_cookies if c.startswith("__Host-kd=")), "")
    m = re.search(r"Max-Age=(\d+)", ck, re.I)
    flags = ck.lower()
    check("the device cookie is persistent (90 days + 14 spare), HttpOnly, Secure, SameSite=Strict",
          bool(m) and int(m.group(1)) == (90 + 14) * 86400 and "httponly" in flags and "secure" in flags and "samesite=strict" in flags, ck[:20] + "…" + ck.split(";", 1)[-1] if ck else "no cookie")
    st, j = d.json("GET", "/api/me")
    check("the device stays signed in (GET /api/me, reception)", st == 200 and ((j or {}).get("user") or {}).get("role") == "reception", f"{st}")
    st, j = d.json("POST", "/api/auth/reauth", {"password": "anything"})
    check("a re-auth step on a link device answers 'ask the owner' (403 ask_owner)", st == 403 and (j or {}).get("code") == "ask_owner", f"{st} {j}")
    other = Client(BASE, cafile)
    st, j = other.json("POST", "/api/invite/" + token, {"sign_in": True})
    check("the used link refuses on another device (404, 'ask Hamza for a new one')",
          st == 404 and (j or {}).get("code") == "invite_invalid" and "Ask Hamza" in str((j or {}).get("detail")), f"{st} {j}")
    st, j = u.json("GET", f"/api/users/{uid}/sessions")
    devs = [x for x in (j or {}).get("sessions", []) if x.get("kind") == "device"]
    check("the owner sees that person's signed-in device", st == 200 and len(devs) == 1, f"{st} {j}")
    st, j = u.json("POST", f"/api/users/{uid}/sign-out-everywhere")
    st2, j2 = d.json("GET", "/api/me")
    check("owner signs out all their devices: the device is signed out and told to ask for a new link",
          st == 200 and (j or {}).get("signed_out") == 1 and st2 == 401 and (j2 or {}).get("sign_in") == "link", f"{st} {j} {st2} {j2}")


TEXT_TYPES = ("varchar", "char", "text", "tinytext", "mediumtext", "longtext", "json", "enum", "set")
# Postcodes stay plain until the rest of S2 (search and dedupe use them). The same list as test_97's deferred_s2.
# Names are encrypted since 0017/0018 (CONTRACT M40), so a surname found in ANY plain column is a hit.
NAME_COLUMNS = {"lead.postcode", "lead.postcode_key", "person.postcode", "person.postcode_key"}


def iso_dob(v: str) -> list[str]:
    """A DOB as the export typed it, plus its ISO form when it was DD/MM/YYYY."""
    m = re.fullmatch(r"(\d{2})/(\d{2})/(\d{4})", v)
    return [v] + ([f"{m.group(3)}-{m.group(2)}-{m.group(1)}"] if m else [])


def secret_needles(ex: dict) -> dict[str, list[str]]:
    """Every phone, email, DOB, address and note in the synthetic export (never in a plain column), and the surnames
    (plain only in the name columns). Phones are matched on digits after the leading 0, ignoring spaces."""
    phones, other, names = set(), set(), set()
    for l in ex["leads"]:
        if l.get("phone"):
            phones.add(re.sub(r"\D", "", l["phone"]).lstrip("0"))
        if l.get("email"):
            other.add(l["email"])
        if l.get("dob"):
            other.update(iso_dob(l["dob"]))
        if l.get("address"):
            other.add(l["address"].split(",")[0])
        names.add(l["name"].split(" ", 1)[1])
        for m in l.get("members", []):
            names.add(m["name"].split(" ", 1)[1])
            if m.get("dob"):
                other.add(m["dob"])
        pd = l.get("pendingDetails") or {}
        if pd.get("dob"):
            other.update(iso_dob(pd["dob"]))
        if pd.get("address"):
            other.add(pd["address"].split(",")[0])
        for f in pd.get("family", []):
            for d in re.findall(r"\d{2}/\d{2}/\d{4}", f):
                other.update(iso_dob(d))
    for a in ex["activity"]:
        if a.get("text") and a["kind"] in ("call", "sms", "note", "details"):
            other.add(a["text"].split("\n")[0][:24])
    for o in ex["outbox"]:
        other.add(o["body"].split(" ...")[0])
    return {"phone": sorted(phones), "other": sorted(other), "name": sorted(names)}


def plain_hits(needles: dict[str, list[str]]) -> list[str]:
    """Every (table.column ~ needle) where a needle sits in a plain text column of the live database."""
    cols: dict[str, list[str]] = {}
    for line in sql(f"SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
                    f"AND DATA_TYPE IN ({','.join(repr(t) for t in TEXT_TYPES)}) ORDER BY TABLE_NAME, ORDINAL_POSITION").splitlines():
        t, col = line.split("\t")
        cols.setdefault(t, []).append(col)
    hits = set()
    for t, cs in cols.items():
        out = sql("SELECT " + ", ".join(f"`{x}`" for x in cs) + f" FROM `{t}`")
        for row in out.splitlines():
            for col, v in zip(cs, row.split("\t")):
                if v == "NULL" or not v:
                    continue
                flat = re.sub(r"[\s\-]", "", v)
                for n in needles.get("phone", []):
                    if n in flat:
                        hits.add(f"{t}.{col} ~ phone …{n[-3:]}")
                for n in needles.get("other", []):
                    if n in v:
                        hits.add(f"{t}.{col} ~ {n[:3]}…")
                if f"{t}.{col}" not in NAME_COLUMNS:
                    for n in needles.get("name", []):
                        if n in v:
                            hits.add(f"{t}.{col} ~ name {n[:3]}…")
    return sorted(hits)


def db_dump() -> bytes:
    r = subprocess.run(["mariadb-dump", f"-u{DB['user']}", f"-p{DB['pass']}", f"-h{DB['host']}", f"-P{DB['port']}", "--single-transaction",
                        "--skip-triggers", "--skip-lock-tables", "--skip-extended-insert", DB["name"]], capture_output=True)
    if r.returncode != 0:
        raise SystemExit("mariadb-dump: " + r.stderr.decode(errors="replace").strip())
    return r.stdout


def file_texts(*roots: Path) -> bytes:
    out = b""
    for root in roots:
        for f in ([root] if root.is_file() else sorted(root.rglob("*"))):
            if f.is_file():
                out += f.read_bytes()
    return out


def hardening_checks(u: "Client", c: "Client", tmp: Path, site: Path, ex: dict, otp: dict) -> None:
    """B2-B8 on the real Apache stack with the synthetic import loaded (all values invented)."""
    def fresh_code() -> str:
        s = otp["last"] + 1
        while s > int(time.time() // 30) + 1:  # the server takes the step before, now and the step after
            time.sleep(1)
        otp["last"] = s
        return totp(otp["key"], s)

    as_web = ["runuser", "-u", "www-data", "--"]
    cron = as_web + ["php", str(site / "app" / "cron.php")]
    needles = secret_needles(ex)

    # -- Nothing personal in a plain column after install + import (B1, B2, B3, B9) --
    probe = plain_hits({"other": ["KY99"], "phone": ["7700900202"]})
    check("the plain-column scan works: it sees a postcode in lead.postcode and finds no plain mobile", "lead.postcode ~ KY9…" in probe and not any("phone" in h for h in probe), "; ".join(probe))
    hits = plain_hits(needles)
    check(f"after install + import: no phone, email, date of birth, address, note or surname in any plain column (names encrypted, M40) "
          f"({len(needles['phone'])} phones, {len(needles['other'])} other values, {len(needles['name'])} surnames checked)", not hits, "; ".join(hits[:12]))
    check("the sanity side: the imported sign-ups are there with encrypted names and no plain name column (0018 on a fresh install)",
          int(sql("SELECT COUNT(*) FROM `lead` WHERE name_enc IS NOT NULL AND name_hmac IS NOT NULL AND is_practice = 0") or 0) >= 10
          and sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('lead','person') "
                  "AND COLUMN_NAME IN ('name','first_name','last_name','name_norm')") == "0")
    check("no phone_gram table (B3)", sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'phone_gram'") == "0")
    check("the six notes have no plain column (0014 applied on a fresh install)",
          sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'lead' AND COLUMN_NAME IN "
              "('alt_contact_name','next_step_note','callback_said','stop_reason','lost_note')) OR (TABLE_NAME = 'flag' AND COLUMN_NAME = 'resolution_note'))") == "0")
    check("audit rows hold no ip, browser or reason in the chained columns (B1)",
          sql("SELECT COUNT(*) FROM audit WHERE ip IS NOT NULL OR user_agent IS NOT NULL OR reason IS NOT NULL") == "0")

    # -- Search by POST, never in an address (B4) --
    st, j = u.json("POST", "/api/search", {"q": "Testwood"})
    rows = (j or {}).get("rows") or []
    check("POST /api/search {q: surname} finds her (one sign-up: the second one matched the first)", st == 200 and len(rows) == 1 and "Testwood" in json.dumps(rows), f"{st} {len(rows)}")
    st, j = u.json("POST", "/api/search", {"q": "900203"})
    rows = (j or {}).get("rows") or []
    check("POST /api/search with 6 digits of a mobile finds that person (the PHP scan over decrypted numbers, no phone_gram)",
          st == 200 and (j or {}).get("kind") == "digits" and len(rows) == 1 and "Fixture" in json.dumps(rows), f"{st} {j and j.get('kind')} {len(rows)}")
    st, j = u.json("POST", "/api/people", {"q": "Sampleton"})
    check("POST /api/people {q} filters the list", st == 200 and len((j or {}).get("rows") or []) == 1, f"{st}")
    st, _, _ = u.req("GET", "/api/people?q=zipcheckprobe")
    check("GET /api/people?q= is refused (400): search text never goes in an address", st == 400, str(st))
    st, _, _ = u.req("GET", "/api/search?q=zipcheckprobe")
    check("GET /api/search is refused (405)", st == 405, str(st))
    st, j = c.json("POST", "/api/search", {"q": "Testwood"})
    check("POST /api/search with no session is refused (401)", st == 401, str(st))
    st, _, _ = u.req("POST", "/api/search", json.dumps({"q": "Testwood"}).encode(), {"Content-Type": "application/json", "Origin": "https://evil.example"})
    check("POST /api/search from another site's Origin is refused (403)", st == 403, str(st))
    check("no search idempotency row stored", sql("SELECT COUNT(*) FROM idempotency WHERE path LIKE '/api/search%' OR path LIKE '/api/people%'") == "0")

    # -- php app/cron.php backfill on the real stack (B2, the plan's general rules) --
    r = sh(cron + ["backfill", "--print"])
    b = json.loads(r.stdout or "{}") if r.returncode == 0 else {}
    check("php app/cron.php backfill on a fresh install: nothing to do (the plain columns never existed here)", b.get("status") == "nothing_to_do", r.stdout + r.stderr)
    lost = sql("SELECT public_id FROM `lead` WHERE import_ref = 'proto:TEST04'")
    later = sql("SELECT public_id FROM `lead` WHERE import_ref = 'proto:TEST03'")
    note_l, note_n, note_f = "Zipcheck-old-note: moving to Example Town", "Zipcheck-old-next: ring after work", "Zipcheck-old-flag: sorted on the phone"
    sql("ALTER TABLE `lead` ADD COLUMN alt_contact_name VARCHAR(80) NULL, ADD COLUMN next_step_note VARCHAR(255) NULL, ADD COLUMN callback_said VARCHAR(140) NULL, "
        "ADD COLUMN stop_reason VARCHAR(255) NULL, ADD COLUMN lost_note VARCHAR(255) NULL; ALTER TABLE flag ADD COLUMN resolution_note VARCHAR(500) NULL; "
        f"UPDATE `lead` SET stage = 'lost', lost_reason = COALESCE(lost_reason, 'other'), lost_at = COALESCE(lost_at, UTC_TIMESTAMP()), lost_note = '{note_l}', lost_note_enc = NULL "
        f"WHERE public_id = '{lost}'; "
        f"UPDATE `lead` SET next_step_note = '{note_n}', next_step_note_enc = NULL, next_step_type = IF(next_step_type IS NULL OR next_step_type = 'none', 'whatsapp', next_step_type), "
        f"next_step_at = COALESCE(next_step_at, UTC_TIMESTAMP() + INTERVAL 1 DAY) WHERE public_id = '{later}'; "
        f"UPDATE flag SET resolution_note = '{note_f}', resolution_note_enc = NULL ORDER BY id LIMIT 1; "
        "DELETE FROM schema_migration WHERE version = '0014_drop_plain_text';")
    r = sh(as_web + ["php", str(site / "app" / "migrate.php")])
    check("simulated upgrade from before 0013: php app/migrate.php waits at 0014 (exit 3) while 3 notes are plain",
          r.returncode == 3 and "3 saved notes are still in plain text" in (r.stdout + r.stderr), f"rc {r.returncode} {(r.stdout + r.stderr)[-200:]}")
    r = sh(cron + ["backfill", "--print"])
    b = json.loads(r.stdout or "{}") if r.returncode == 0 else {}
    check("php app/cron.php backfill (as the web user) encrypts the 3 notes; 0 left in plain text",
          b.get("status") == "done" and b.get("encrypted") == 3 and b.get("remaining") == 0, r.stdout + r.stderr)
    check("the plain copies are NULL and the encrypted ones are set",
          sql(f"SELECT CONCAT_WS(',', lost_note IS NULL, lost_note_enc IS NOT NULL) FROM `lead` WHERE public_id = '{lost}'") == "1,1"
          and sql(f"SELECT CONCAT_WS(',', next_step_note IS NULL, next_step_note_enc IS NOT NULL) FROM `lead` WHERE public_id = '{later}'") == "1,1"
          and sql("SELECT COUNT(*) FROM flag WHERE resolution_note IS NOT NULL") == "0")
    r = sh(cron + ["backfill", "--print"])
    b = json.loads(r.stdout or "{}") if r.returncode == 0 else {}
    check("a second backfill finds nothing (safe to re-run)", b.get("status") == "done" and b.get("encrypted") == 0 and b.get("remaining") == 0, r.stdout)
    r = sh(cron + ["backfill"])
    check("the plain-English report says what to do next", r.returncode == 0 and "Still in plain text: 0. Now run php app/migrate.php again." in r.stdout, r.stdout + r.stderr)
    r = sh(as_web + ["php", str(site / "app" / "migrate.php")])
    check("php app/migrate.php then drops the plain columns (0014 applied)", r.returncode == 0 and sql("SELECT status FROM schema_migration WHERE version = '0014_drop_plain_text'") == "applied"
          and sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('lost_note','next_step_note','resolution_note')") == "0",
          r.stdout + r.stderr)
    r = sh(cron + ["backfill", "--print"])
    check("the backfill is then idle (nothing_to_do)", json.loads(r.stdout or "{}").get("status") == "nothing_to_do", r.stdout)
    st, j = u.json("GET", f"/api/leads/{lost}")
    ld = (j or {}).get("lead") or {}
    st2, j2 = u.json("GET", f"/api/leads/{later}")
    ld2 = (j2 or {}).get("lead") or {}
    check("the screens read the backfilled notes back (Not going ahead note, next-step note)", st == 200 and ((ld.get("lost") or {}).get("note")) == note_l
          and st2 == 200 and ((ld2.get("next_step") or {}).get("note")) == note_n, f"{st} {st2} {ld2.get('next_step')}")

    # -- Single-person export and erasure (B7) --
    lid = sql("SELECT public_id FROM `lead` WHERE import_ref = 'proto:TEST02'")
    note = "Zipcheck-erase-note: Callum asked about Tuesday"
    st, _ = u.json("POST", f"/api/leads/{lid}/notes", {"text": note})
    check("a note is added to the sign-up that will be erased", st == 200, str(st))
    gone = ["Sampleton", "callum.sampleton@example.test", "7700900202", "7700 900202", "1980-05-04", "2014-02-03", "2016-07-08",
            "12 Example Road", "Zipcheck-erase-note"]
    before = db_dump()
    # Names are encrypted (M40): before the erasure she is there only as ciphertext and a name hash.
    held = sql(f"SELECT CONCAT_WS(',', name_enc IS NOT NULL, name_hmac IS NOT NULL) FROM `lead` WHERE public_id = '{lid}'")
    check("before the erasure the database holds her, encrypted (her name and her note are nowhere in plain)",
          held == "1,1" and b"Sampleton" not in before and note.encode() not in before, held)
    # The sign-in itself counts as a re-auth for 5 minutes; age it, as if he signed in earlier in the day.
    sql("UPDATE session SET reauth_at = NULL WHERE revoked_at IS NULL")
    st, j = u.json("POST", f"/api/leads/{lid}/export", {"reason": "Zipcheck: she asked by email"})
    check("export of one person needs a fresh 2-step code first (403 reauth_required)", st == 403 and (j or {}).get("code") == "reauth_required", f"{st} {j}")
    st, j = u.json("POST", "/api/auth/reauth", {"password": OWNER["password"]})
    check("with the 2-step code on, the password alone is not a re-auth (B5)", st == 400, f"{st} {j}")
    st, j = u.json("POST", "/api/auth/reauth", {"code": fresh_code()})
    check("the owner re-auths with a fresh 2-step code", st == 200 and bool((j or {}).get("reauth_until")), f"{st} {j}")
    st, hd, txt = u.req("POST", f"/api/leads/{lid}/export", json.dumps({"reason": "Zipcheck: she asked by email"}).encode(), {"Content-Type": "application/json"})
    check("the export: 200, Cache-Control no-store, her email and her note decrypted inside",
          st == 200 and (hd.get("Cache-Control") or "") == "no-store" and "callum.sampleton@example.test" in txt and note in txt and "Isla" in txt, f"{st} {hd.get('Cache-Control')}")
    sql("UPDATE session SET reauth_at = NULL WHERE revoked_at IS NULL")
    st, j = u.json("POST", f"/api/leads/{lid}/erase", {"confirm": "Callum Sampleton", "why": "asked"})
    check("erase needs its own fresh re-auth too (403 reauth_required)", st == 403 and (j or {}).get("code") == "reauth_required", f"{st} {j}")
    st, j = u.json("POST", "/api/auth/reauth", {"code": fresh_code()})
    check("a second, newer 2-step code re-auths again", st == 200, f"{st} {j}")
    st, j = u.json("POST", "/api/auth/reauth", {"code": totp(otp["key"], otp["last"])})
    check("the same code a second time is refused (401 bad_code: no replay)", st == 401 and (j or {}).get("code") == "bad_code", f"{st} {j}")
    st, j = u.json("POST", f"/api/leads/{lid}/erase", {"confirm": "Callum", "why": "asked"})
    check("erase refuses a wrong typed name (400)", st == 400, f"{st} {j}")
    st, j = u.json("POST", f"/api/leads/{lid}/erase", {"confirm": "Callum Sampleton", "why": "asked"})
    check("the owner erases the sign-up (her and 2 family members)", st == 200 and (j or {}).get("erased") is True and (j or {}).get("persons") == 3, f"{st} {j}")
    after = db_dump()
    left = [n for n in gone if n.encode() in after]
    check(f"after the erasure none of her {len(gone)} values is anywhere in a full database dump", not left, ", ".join(x[:4] + "…" for x in left))
    # The plain name column is gone (0018, CONTRACT M40): the marker has no encrypted name and no name hash left.
    marker = f"SELECT CONCAT_WS(',', erased_at IS NOT NULL, name_enc IS NULL, first_name_enc IS NULL, name_hmac IS NULL) FROM `lead` WHERE public_id = '{lid}'"
    check("her lead row is kept only as a marker (erased_at set, no encrypted name, no name hash)", sql(marker) == "1,1,1,1", sql(marker))
    st, j = u.json("POST", "/api/search", {"q": "Sampleton"})
    check("search no longer finds her", st == 200 and not (j or {}).get("rows"), f"{st}")
    r = sh(cron + ["daily", "--print"])
    check("the audit chain still verifies after the erasure (daily job)", json.loads(r.stdout or "{}").get("audit_ok") is True, r.stdout + r.stderr)
    st, j = u.json("GET", "/api/audit/verify")
    check("and through the API", st == 200 and (j or {}).get("ok") is True, f"{st} {j}")
    check("the erasure is in the audit log", sql(f"SELECT COUNT(*) FROM audit WHERE action = 'erase' AND entity_id = '{lid}'") == "1")

    # -- Final sweep: the plain columns, the server's own logs and Apache's logs --
    alive = {**needles, "other": needles["other"] + [note_l, note_n, note_f]}
    hits = plain_hits(alive)
    check("at the end: still no phone, email, DOB, address or note in any plain column (the backfilled notes included)", not hits, "; ".join(hits[:12]))
    logs = file_texts(site / "storage")
    vals = [v for v in fake_prototype.personal_values(ex) if len(v) >= 6] + [note, note_l]
    leaked = [v for v in vals if v.encode() in logs]
    check(f"storage/ (logs, locks) holds no name, number, email, DOB, address or note ({len(vals)} values)", not leaked, f"{len(leaked)} found")
    acc = (tmp / "access.log").read_bytes() if (tmp / "access.log").exists() else b""
    surn = [n for n in needles["name"] if n.encode() in acc]
    check("Apache's access log holds no searched name or any surname (search is POST)", bool(acc) and b"Testwood" not in acc and not surn, ", ".join(surn))
    check("the refused GET ?q= probe is the only search text in an address", acc.count(b"zipcheckprobe") == 2 and b"q=Testwood" not in acc)


def package_leads(ex: dict) -> list[dict]:
    import import_from_prototype as imp
    return imp.map_export(ex["leads"], ex["activity"], ex["outbox"], imp.parse_users(ex["users"])).leads


if __name__ == "__main__":
    sys.exit(main())
