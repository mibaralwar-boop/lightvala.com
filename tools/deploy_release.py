#!/usr/bin/env python3
"""Approved-release deployment for Hostinger shared hosting (no SSH needed): Hostinger API uploads + one-shot cron jobs.

    python3 -I tools/deploy_release.py --zip dist/lightvala_lighthouse_deploy_<tag>.zip --sha256 <hex> \
        --username u245900320 --domain lightvala.com --prefix "" --base https://lightvala.com --approve [--report out.json]

Phases (stops at the first failure; NEW APPLICATION CODE IS ONLY ACTIVATED AFTER A SUCCESSFUL DATABASE UPGRADE):
  0. verify    package SHA-256, release.json, no secrets in the package, live site healthy
  1. toolchain upload ONLY the upgrade toolchain (migrations, release runner, release.json) — not used by web requests
  2. upgrade   write the approved-release marker, run `app/bin/release.php run` once via a one-shot cron job:
               lock → encrypted backup + verify → migrations (logged) → health checks → Admin notification
  3. activate  (only if 2 = SUCCEEDED/NOOP) upload the rest of the package (per file, override, never deletes)
  4. verify    HTTPS health (upgrade_pending must be false), served files = package, server-side health checks
  5. report    JSON report (no secrets) → --report file + stdout

Credentials: none in this script. In this session the network proxy injects the Hostinger token; in GitHub Actions the
HOSTINGER_API_TOKEN secret is passed to curl through a 0600 header file (tools/hostinger_upload.py). The runner is never
an HTTP endpoint: it is a CLI started by a cron job that only the account owner's API token can create.
"""
import argparse
import hashlib
import importlib.util
import json
import os
import re
import subprocess
import shutil
import sys
import tempfile
import time
import zipfile
from urllib.parse import urlparse
from datetime import datetime, timedelta, timezone

HERE = os.path.dirname(os.path.abspath(__file__))
_spec = importlib.util.spec_from_file_location("hostinger_upload", os.path.join(HERE, "hostinger_upload.py"))
H = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(H)
API = H.API
PHP = "/opt/alt/php83/usr/bin/php"
TOOLCHAIN = ("app/migrations/", "app/bin/release.php", "app/src/Core/ReleaseRunner.php", "app/src/Core/SchemaState.php",
             "app/src/Core/Migrator.php", "app/src/Core/Backup.php", "app/src/Core/SqlDialect.php", "app/release.json",
             "app/src/Core/BackupService.php", "app/src/Core/Offsite.php", "app/src/Core/RestoreTest.php",
             "app/storage/releases/")
FORBIDDEN = ("app/config/config.php", "app/config/config.extra.php", "app/config/installed.lock.php", "app/config/setup_token.php", ".env")


def log(msg):
    print(f"[{datetime.now(timezone.utc).strftime('%H:%M:%S')}] {msg}", flush=True)


def https_json(url):
    code, body, _ = H.curl([url])
    try:
        return code, json.loads(body)
    except ValueError:
        return code, None


def fetch_bytes(url):
    """Exact bytes as a browser would get them (no cache-busting, no text decoding)."""
    p = subprocess.run(["curl", "-sS", "--max-time", "60", "-w", "%{http_code}", "-o", "-", url], capture_output=True)
    return int(p.stdout[-3:] or 0), p.stdout[:-3]


def upload_tree(src_dir, files, username, domain, prefix):
    url, ak, rak = H.upload_keys(username, domain)
    errors = []
    for rel in files:
        remote = f"{prefix}/{rel}" if prefix else rel
        e = H.upload(url, ak, rak, os.path.join(src_dir, rel), remote)
        if e:
            errors.append(f"{rel}: {e}")
    return errors


def one_shot(username, command, timeout_s=900):
    """Run `command` once on the server via a cron job scheduled 2 minutes ahead; return its output. Job always deleted."""
    at = datetime.now(timezone.utc) + timedelta(minutes=2)
    sched = f"{at.minute} {at.hour} {at.day} {at.month} *"
    code, body, err = H.curl(["-X", "POST", "-H", "Content-Type: application/json", "-d", json.dumps({"time": sched, "command": command}), f"{API}/accounts/{username}/cron-jobs"])
    if code not in (200, 201):
        raise SystemExit(f"cron create failed: HTTP {code} {body[:200]}")
    uid = json.loads(body)["uid"]
    out, t0 = "", time.time()
    try:
        while time.time() - t0 < timeout_s:
            time.sleep(10)
            c, b, _ = H.curl([f"{API}/accounts/{username}/cron-jobs/{uid}/output"])
            if c == 200:
                try:
                    d = json.loads(b)
                    out = d.get("content") or d.get("output") or ""
                except ValueError:
                    out = b
                if "RESULT:" in out or "now_utc" in out:
                    break
    finally:
        H.curl(["-X", "DELETE", f"{API}/accounts/{username}/cron-jobs/{uid}"])
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--zip", required=True)
    ap.add_argument("--sha256", required=True, help="expected SHA-256 of the deploy ZIP (from SHA256SUMS of the approved build)")
    ap.add_argument("--username", required=True)
    ap.add_argument("--domain", required=True)
    ap.add_argument("--prefix", default="", help='"" = public_html, "staging-lightvala" = staging folder')
    ap.add_argument("--base", required=True, help="https://lightvala.com or https://staging.lightvala.com")
    ap.add_argument("--app-root", default=None, help="absolute server path of the site root (default derived)")
    ap.add_argument("--approve", action="store_true", help="required: this release was approved (GitHub environment / owner)")
    ap.add_argument("--report", default=None)
    a = ap.parse_args()
    rep = {"started_at": datetime.now(timezone.utc).isoformat(), "target": a.base, "phases": {}, "result": "FAILED"}

    def done(result, why=None):
        rep["result"] = result
        if why:
            rep["reason"] = why
        rep["finished_at"] = datetime.now(timezone.utc).isoformat()
        txt = json.dumps(rep, indent=1, ensure_ascii=False)
        if a.report:
            with open(a.report, "w") as f:
                f.write(txt)
        print(txt)
        sys.exit(0 if result == "DEPLOYED" else 1)

    if not a.approve:
        done("REFUSED", "release not approved (--approve missing)")
    root = a.app_root or f"/home/{a.username}/domains/{a.domain}/public_html" + (f"/{a.prefix}" if a.prefix else "")

    # ---- 0. verify the package
    sha = hashlib.sha256(open(a.zip, "rb").read()).hexdigest()
    if sha != a.sha256.lower():
        done("REFUSED", f"package SHA-256 {sha} != approved {a.sha256}")
    work = tempfile.mkdtemp(prefix="lvrel_")
    try:
        with zipfile.ZipFile(a.zip) as z:
            for n in z.namelist():
                if n.startswith("/") or ".." in n.split("/"):
                    done("REFUSED", f"unsafe path in package: {n}")
            z.extractall(work)
        files = sorted(os.path.relpath(os.path.join(dp, f), work) for dp, _, fs in os.walk(work) for f in fs)
        bad = [f for f in files if f in FORBIDDEN or f.endswith((".jks", ".keystore", ".enc")) or (f.startswith("app/storage/") and os.path.basename(f) not in (".htaccess", "index.html"))]
        if bad:
            done("REFUSED", f"secrets/runtime files in package: {bad}")
        rel = json.load(open(os.path.join(work, "app/release.json")))
        rep["release"] = rel
        rep["package_sha256"] = sha
        code, h = https_json(f"{a.base}/api/v1/health")
        rep["phases"]["0_verify"] = {"files": len(files), "live_health_http": code, "live_db": (h or {}).get("data", {}).get("db")}
        if code != 200 or not (h or {}).get("data", {}).get("db"):
            done("STOPPED", "live site not healthy before deploy")
        log(f"package ok: {rel.get('version')} {sha[:12]} · {len(files)} files")

        # ---- 1. upgrade toolchain only (no web-request code)
        tool = [f for f in files if f.startswith(TOOLCHAIN) or f in TOOLCHAIN]
        errs = upload_tree(work, tool, a.username, a.domain, a.prefix)
        rep["phases"]["1_toolchain"] = {"uploaded": len(tool), "errors": errs}
        if errs:
            done("STOPPED", "toolchain upload failed; nothing activated")
        log(f"toolchain uploaded ({len(tool)} files)")

        # ---- 2. approved-release marker + automatic upgrade (backup → migrate → health)
        mdir = tempfile.mkdtemp(prefix="lvmark_")
        os.makedirs(os.path.join(mdir, "app/storage/releases"))
        with open(os.path.join(mdir, "app/storage/releases/pending.json"), "w") as f:
            json.dump({"version": rel.get("version"), "commit": rel.get("commit"), "package_sha256": sha, "approved": True, "requested_at": rep["started_at"]}, f)
        errs = upload_tree(mdir, ["app/storage/releases/pending.json"], a.username, a.domain, a.prefix)
        shutil.rmtree(mdir, ignore_errors=True)
        if errs:
            done("STOPPED", f"marker upload failed: {errs}")
        out = one_shot(a.username, f"{PHP} {root}/app/bin/release.php run --trigger=deploy")
        if "RESULT: LOCKED" in out:
            log("another upgrade run holds the lock (cron fallback); waiting once")
            time.sleep(90)
            out = one_shot(a.username, f"{PHP} {root}/app/bin/release.php run --trigger=deploy")
        res = out.rsplit("RESULT:", 1)[-1].strip().split()[0] if "RESULT:" in out else "UNKNOWN"
        try:
            detail = json.loads(out[out.find("{"):out.rfind("}") + 1])
        except ValueError:
            detail = {"raw": out[-1500:]}
        rep["phases"]["2_upgrade"] = {"result": res, "detail": detail}
        if res not in ("SUCCEEDED", "NOOP"):
            done("STOPPED", f"database upgrade {res}: new application code NOT activated; previous version keeps running (log: {detail.get('log_file')})")
        log(f"database upgrade {res}: {detail.get('from_version')} → {detail.get('to_version')} · backup {(detail.get('backup') or {}).get('name')}")

        # ---- 3. activate the application
        rest = [f for f in files if f not in tool]
        errs = upload_tree(work, rest, a.username, a.domain, a.prefix)
        rep["phases"]["3_activate"] = {"uploaded": len(rest), "errors": errs}
        if errs:
            done("STOPPED", "activation upload incomplete — re-run the deploy (idempotent) or roll back files")
        # CDN purge (correct endpoint; the old /websites/{d}/cdn/purge path returned 404 and left stale app.js on edges).
        # A subdomain (staging.lightvala.com) is its own CDN website: purging the main domain does NOT clear it.
        hosts = list(dict.fromkeys([urlparse(a.base).hostname, a.domain]))
        purge = {}
        for hst in hosts:
            pc, _, _ = H.curl(["-X", "DELETE", f"{API}/accounts/{a.username}/websites/{hst}/cdn/purge"])
            cc, _, _ = H.curl(["-X", "DELETE", f"{API}/accounts/{a.username}/websites/{hst}/cache/clear"])
            purge[hst] = {"cdn_purge_http": pc, "cache_clear_http": cc}
        rep["phases"]["3_activate"]["purge"] = purge
        if any(v["cdn_purge_http"] != 200 for v in purge.values()):
            done("ACTIVATED_WITH_PROBLEMS", f"CDN purge failed {purge}; stale assets may be served")
        log(f"application activated ({len(rest)} files)")

        # ---- 4. verify
        time.sleep(20)  # purge propagation to all edges
        code, h = https_json(f"{a.base}/api/v1/health")
        hd = (h or {}).get("data", {})
        want = {f: hashlib.sha256(open(os.path.join(work, f), "rb").read()).hexdigest() for f in ("index.html", "app.js", "app.css")}
        idx = open(os.path.join(work, "index.html")).read()
        urls = {"index.html": "index.html", "app.js": "app.js", "app.css": "app.css"}
        for f in ("app.js", "app.css"):  # the versioned URL index.html really references (what browsers load)
            m = re.search(r'/(' + re.escape(f) + r'\?v=[0-9a-f]+)"', idx)
            if m:
                urls[f + " (versioned)"] = m.group(1)
        served = {}
        for label, path in urls.items():
            f = label.split(" ")[0]
            got = set()
            for _ in range(12):  # several CDN edges, WITHOUT cache-busting: what a browser really gets
                c, body = fetch_bytes(f"{a.base}/{path}")
                got.add(hashlib.sha256(body).hexdigest()[:12] if c == 200 else f"HTTP{c}")
            served[label] = {"ok": got == {want[f][:12]}, "seen": sorted(got)}
        srv = one_shot(a.username, f"{PHP} {root}/app/bin/release.php health")
        healthy = "RESULT: HEALTHY" in srv
        rep["phases"]["4_verify"] = {"health_http": code, "db": hd.get("db"), "upgrade_pending": hd.get("upgrade_pending"), "served_files": served, "server_health": "HEALTHY" if healthy else srv[-800:]}
        if code != 200 or not hd.get("db") or hd.get("upgrade_pending") or not healthy or not all(v["ok"] for v in served.values()):
            done("ACTIVATED_WITH_PROBLEMS", "post-deploy checks failed: follow docs/implementation/DB_UPGRADE_RECOVERY.md")
        done("DEPLOYED")
    finally:
        shutil.rmtree(work, ignore_errors=True)


if __name__ == "__main__":
    main()
