#!/usr/bin/env python3
"""
Build the Hostinger upload: crm/dist/kd-team-upload.zip (DESIGN.md §13).

    python3 crm/tools/package.py             # build the front end, stage, check, zip
    python3 crm/tools/package.py --no-build  # reuse web/dist as it is

The zip holds exactly the four folders that go into
domains/team.kirkcaldydental.co.uk/ on Hostinger, side by side:

    public_html/   the web root: built front end + api/index.php, d/index.php, install/,
                   .htaccess, .user.ini, robots.txt
    app/           PHP source, migrate.php, cron.php (deny-all .htaccess)
    config/        secret.example.php only (deny-all .htaccess). The installer writes
                   secret.php on the server.
    storage/       logs/ (empty), deny-all .htaccess

Staging is done by web/scripts/stage.mjs (the same script the acceptance test uses). This
script then refuses to zip if it finds a secret, a log, node_modules, tests, dev tools,
source maps, JSON in the web root, a real-looking key, or synthetic test data.

Nothing here contacts the network except `npm run build` (local only, no install).
"""
from __future__ import annotations

import argparse
import hashlib
import os
import re
import shutil
import stat
import subprocess
import sys
import tempfile
import time
import zipfile
from pathlib import Path

CRM = Path(__file__).resolve().parent.parent
WEB = CRM / "web"
API = CRM / "api"
OUT_DIR = CRM / "dist"
ZIP_NAME = "kd-team-upload.zip"

TOP = ["public_html", "app", "config", "storage"]

REQUIRED = [
    "public_html/index.html",
    "public_html/.htaccess",
    "public_html/.user.ini",
    "public_html/robots.txt",
    "public_html/sw.js",
    "public_html/manifest.webmanifest",
    "public_html/favicon.svg",
    "public_html/api/index.php",
    "public_html/api/.htaccess",
    "public_html/d/index.php",
    "public_html/install/index.php",
    "public_html/install/install.css",
    "app/.htaccess",
    "app/bootstrap.php",
    "app/routes.php",
    "app/migrate.php",
    "app/cron.php",
    "app/reset-2fa.php",
    "app/data/common-passwords.txt",
    "app/BUILD",
    "config/.htaccess",
    "config/secret.example.php",
    "storage/.htaccess",
]

# Folders that are kept even when empty (written as directory entries).
EMPTY_DIRS = ["storage/logs"]

# Paths that must never be in the upload.
FORBIDDEN_PATH = [
    (re.compile(r"(^|/)secret\.php$"), "a real secret.php"),
    (re.compile(r"(^|/)keys?\.enc$"), "a key file"),
    (re.compile(r"\.(log|sqlite3?|db|sql|bak|orig|swp|tmp|pem|key|crt|p12|env|lock)$", re.I), "a log, database, key or temp file"),
    (re.compile(r"(^|/)\.(git|svn|DS_Store|env|idea|vscode)(/|$)"), "VCS or editor files"),
    (re.compile(r"(^|/)node_modules(/|$)"), "node_modules"),
    (re.compile(r"(^|/)(tests?|dev|screenshots|release)(/|$)"), "tests, dev tools or screenshots"),
    (re.compile(r"(^|/)\.gitkeep$"), "a .gitkeep"),
    (re.compile(r"\.map$"), "a source map"),
    (re.compile(r"\.(ts|tsx|mjs|py)$"), "source that never runs on the server"),
]
# public_html denies .json/.md/.txt (except robots.txt); none should be shipped there.
FORBIDDEN_IN_WEBROOT = re.compile(r"\.(json|md|txt|ini|php)$")
ALLOWED_IN_WEBROOT = {
    "public_html/robots.txt",
    "public_html/.user.ini",
    "public_html/api/index.php",
    "public_html/d/index.php",
    "public_html/install/index.php",
}

# Content that must never be in the upload: real-looking keys and tokens, test fixtures.
FORBIDDEN_CONTENT = [
    (re.compile(rb"base64:[A-Za-z0-9+/]{42,44}={0,2}"), "a real-looking key (base64:...)"),
    (re.compile(rb"\bkd_[A-Za-z0-9_-]{30,}"), "a Claude API token"),
    (re.compile(rb"@example\.test\b"), "synthetic test emails"),
    (re.compile(rb"\bkd_test(_[a-z]+)?\b"), "the local test database"),
    (re.compile(rb"\b(Testwood|Sampleton|Mockridge|Dummett|Specimen|Fakeham|Testerson)\b"), "synthetic test households"),
    (re.compile(rb"-----BEGIN [A-Z ]*PRIVATE KEY-----"), "a private key"),
]
# The one exception: secret.example.php carries placeholders, checked separately below.
CONTENT_SKIP = {"app/data/common-passwords.txt"}


def die(msg: str) -> None:
    print(f"REFUSED: {msg}", file=sys.stderr)
    sys.exit(1)


def run(cmd: list[str], cwd: Path) -> None:
    print("$ " + " ".join(cmd))
    r = subprocess.run(cmd, cwd=str(cwd))
    if r.returncode != 0:
        die(f"{' '.join(cmd)} failed (exit {r.returncode})")


def walk(root: Path) -> tuple[list[str], list[str]]:
    files, dirs = [], []
    for dirpath, dirnames, filenames in os.walk(root):
        dirnames.sort()
        rel_dir = Path(dirpath).relative_to(root).as_posix()
        if rel_dir != ".":
            dirs.append(rel_dir)
        for f in sorted(filenames):
            files.append((Path(dirpath) / f).relative_to(root).as_posix())
    return sorted(files), sorted(dirs)


def check(stage: Path) -> list[str]:
    files, dirs = walk(stage)
    top = sorted({f.split("/", 1)[0] for f in files} | {d.split("/", 1)[0] for d in dirs})
    if top != sorted(TOP):
        die(f"top level must be exactly {TOP}, found {top}")
    missing = [f for f in REQUIRED if f not in files]
    if missing:
        die("missing: " + ", ".join(missing))
    for f in files:
        for rx, why in FORBIDDEN_PATH:
            if rx.search(f):
                die(f"{f}: {why}")
        if f.startswith("public_html/") and FORBIDDEN_IN_WEBROOT.search(f) and f not in ALLOWED_IN_WEBROOT:
            die(f"{f}: this file type is denied in public_html and must not be shipped there")
        if f.startswith("config/") and f not in ("config/.htaccess", "config/secret.example.php"):
            die(f"{f}: config/ may only hold secret.example.php and its .htaccess")
        if f.startswith("storage/") and f != "storage/.htaccess":
            die(f"{f}: storage/ must be empty apart from its .htaccess")
        if f in CONTENT_SKIP:
            continue
        data = (stage / f).read_bytes()
        for rx, why in FORBIDDEN_CONTENT:
            if rx.search(data):
                die(f"{f}: contains {why}")
    # Deny-all in every folder that must never be served.
    for d in ("app", "config", "storage"):
        ht = (stage / d / ".htaccess").read_text()
        if "Require all denied" not in ht or "Deny from all" not in ht:
            die(f"{d}/.htaccess is not a deny-all")
    ex = (stage / "config" / "secret.example.php").read_text()
    if "CHANGE-ME" not in ex or "REPLACE_WITH" not in ex:
        die("config/secret.example.php no longer looks like the placeholder example")
    # The installer locks itself, the API front controller is there, and PHP runs nothing else.
    ht = (stage / "public_html" / ".htaccess").read_text()
    for needle in ("RewriteRule ^ https://", "Require all denied", "Content-Security-Policy", "Options -Indexes"):
        if needle not in ht:
            die(f"public_html/.htaccess lost: {needle}")
    return files


def stamp_build(stage: Path) -> str:
    """Write app/BUILD: a sha256 of every staged file (paths and contents) plus the git commit, shown by /api/health.

    The same sources give the same stamp, so after an update `GET /api/health` must show exactly this `build`
    (DEPLOY "Updating later"); anything else means an old or half-unpacked copy is answering.
    """
    h = hashlib.sha256()
    files, _ = walk(stage)
    for f in files:
        h.update(f.encode() + b"\0" + (stage / f).read_bytes() + b"\0")
    commit = ""
    try:
        r = subprocess.run(["git", "rev-parse", "--short=12", "HEAD"], cwd=str(CRM), capture_output=True, text=True)
        if r.returncode == 0 and re.fullmatch(r"[0-9a-f]{7,40}", r.stdout.strip()):
            commit = r.stdout.strip()
            d = subprocess.run(["git", "status", "--porcelain", "--", "api/app", "api/public_html", "web/src"], cwd=str(CRM), capture_output=True, text=True)
            if d.returncode == 0 and d.stdout.strip():
                commit += "-dirty"
    except OSError:
        pass
    build = h.hexdigest()[:16] + (" " + commit if commit else "")
    (stage / "app" / "BUILD").write_text(build + "\n")
    return build


def zip_stage(stage: Path, files: list[str], out: Path) -> None:
    # Reproducible: sorted entries, one timestamp (the newest source file), fixed permissions.
    sources = [API / d for d in TOP] + [WEB / "dist"]
    newest = max(p.stat().st_mtime for d in sources for p in d.rglob("*") if p.is_file())
    stamp = time.gmtime(newest)[:6]
    private = ("config", "storage", "storage/logs")
    dirs = sorted({str(Path(f).parent.as_posix()) for f in files if "/" in f} | set(EMPTY_DIRS) | set(TOP))
    # Every parent of every dir as well.
    all_dirs = set()
    for d in dirs:
        parts = d.split("/")
        for i in range(1, len(parts) + 1):
            all_dirs.add("/".join(parts[:i]))
    tmp = out.with_suffix(".zip.tmp")
    with zipfile.ZipFile(tmp, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as z:
        for d in sorted(all_dirs):
            zi = zipfile.ZipInfo(d + "/", date_time=stamp)
            mode = 0o700 if d in private else 0o755
            zi.external_attr = ((stat.S_IFDIR | mode) << 16) | 0x10
            zi.create_system = 3
            z.writestr(zi, b"")
        for f in files:
            zi = zipfile.ZipInfo(f, date_time=stamp)
            zi.external_attr = (stat.S_IFREG | 0o644) << 16
            zi.create_system = 3
            zi.compress_type = zipfile.ZIP_DEFLATED
            z.writestr(zi, (stage / f).read_bytes())
    tmp.replace(out)


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--no-build", action="store_true", help="reuse web/dist instead of running npm run build")
    ap.add_argument("--out", default=str(OUT_DIR / ZIP_NAME), help=f"where to write the zip (default crm/dist/{ZIP_NAME})")
    args = ap.parse_args()

    if not args.no_build:
        if not (WEB / "node_modules").is_dir():
            run(["npm", "ci"], WEB)
        run(["npm", "run", "build"], WEB)
    if not (WEB / "dist" / "index.html").is_file():
        die("web/dist is empty: run without --no-build")

    out = Path(args.out).resolve()
    out.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix="kd-package-") as t:
        stage = Path(t) / "team"
        run(["node", str(WEB / "scripts" / "stage.mjs"), str(stage)], CRM)
        # .gitkeep only exists so git keeps the empty folder; the zip has a directory entry instead.
        for p in stage.rglob(".gitkeep"):
            p.unlink()
        build = stamp_build(stage)
        files = check(stage)
        zip_stage(stage, files, out)

    # Read the zip back and check it again exactly as it will be extracted.
    with zipfile.ZipFile(out) as z:
        bad = z.testzip()
        if bad:
            die(f"zip is corrupt at {bad}")
        names = z.namelist()
        with tempfile.TemporaryDirectory(prefix="kd-package-check-") as t:
            z.extractall(t)
            again, _ = walk(Path(t))
            if again != files:
                die("the zip does not match the staged files")
            check(Path(t))
    digest = hashlib.sha256(out.read_bytes()).hexdigest()
    (out.parent / (out.name + ".sha256")).write_text(f"{digest}  {out.name}\n")
    size = out.stat().st_size
    print(f"\n{out}  ({size / 1024:.0f} KB, {len(files)} files, {len(names) - len(files)} folders)")
    print(f"sha256 {digest}")
    print(f"build  {build}   (GET /api/health must show this \"build\" after the update)")
    for top in TOP:
        n = sum(1 for f in files if f.startswith(top + "/"))
        print(f"  {top + '/':13} {n:3} files")
    print("Upload it to domains/team.kirkcaldydental.co.uk/ and extract it there (crm/DEPLOY.md).")


if __name__ == "__main__":
    main()
