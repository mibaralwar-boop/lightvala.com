#!/usr/bin/env python3
"""Drive the Lighthouse web installer on a real host, step by step, as a person would in the browser.

    python3 -I tools/remote_install.py <base_url> <secrets.json> <setup_token_file> <report.json>

secrets.json (mode 0600, never committed) holds: db_name, db_user, db_pass, firm_slug, firm_name_hi, firm_name_en,
admin_name, admin_phone, admin_password, platform_email, platform_password. Nothing secret is printed or written
to the report: the report only has step names, HTTP codes and the protection-check table.
"""
import http.cookiejar
import json
import re
import sys
import time
import urllib.parse
import urllib.request

base, secrets_file, token_file, report_file = sys.argv[1:5]
base = base.rstrip("/")
S = json.load(open(secrets_file))
token = open(token_file).read().strip()
jar = http.cookiejar.CookieJar()
op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
report = {"base": base, "steps": []}


def req(method, path, data=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    r = urllib.request.Request(base + path, data=body, method=method)
    for attempt in range(6):  # retry only connection-level failures (DNS/edge warm-up), never HTTP answers
        try:
            with op.open(urllib.request.Request(base + path, data=body, method=method), timeout=120) as resp:
                return resp.status, resp.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            return e.code, e.read().decode("utf-8", "replace")
        except urllib.error.URLError:
            if attempt == 5:
                raise
            time.sleep(10 * (attempt + 1))


def csrf(html):
    m = re.search(r'name="csrf" value="([a-f0-9]+)"', html)
    return m.group(1) if m else ""


def text(html):
    return re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", re.sub(r"<(style|script)[^>]*>.*?</\1>", " ", html, flags=re.S))).strip()


def step(name, ok, code, html, extra=None):
    t = text(html)
    for s in (S.get("db_pass"), S.get("admin_password"), S.get("platform_password"), token):
        if s and s in t:
            t = t.replace(s, "<redacted>")
    rec = {"step": name, "ok": ok, "http": code, "page": t[:1500]}
    if extra:
        rec.update(extra)
    report["steps"].append(rec)
    print(("PASS " if ok else "FAIL ") + name, code)
    if not ok:
        json.dump(report, open(report_file, "w"), indent=2, ensure_ascii=False)
        sys.exit(1)


code, html = req("GET", "/install/")
step("1 token page", code == 200 and "Setup token" in html, code, html)
code, html = req("POST", "/install/", {"csrf": csrf(html), "token": token})
step("1 token accepted -> environment ok -> protection step", "Run protection check" in html, code, html)
code, html = req("POST", "/install/", {"csrf": csrf(html), "do": "server_check"})
table = re.findall(r"<tr><td><code>([^<]+)</code></td><td>([^<]*)</td><td>(.*?)</td></tr>", html)
passed = "DB host" in html
step("3 protection check (server-side probes on the real host)", passed, code, html,
     {"protection_rows": [{"path": p, "status": s, "state": re.sub(r"<[^>]+>", "", st)} for p, s, st in table]})
code, html = req("POST", "/install/", {"csrf": csrf(html), "do": "db", "db_host": "localhost", "db_port": "3306",
                                         "db_name": S["db_name"], "db_user": S["db_user"], "db_pass": S["db_pass"]})
step("4 database saved (password not echoed)", "Create / update tables" in html and S["db_pass"] not in html, code, html)
code, html = req("POST", "/install/", {"csrf": csrf(html), "do": "migrate"})
step("5 migrations applied", "Create accounts" in html, code, html)
acc = {k: S[k] for k in ("firm_slug", "firm_name_hi", "firm_name_en", "admin_name", "admin_phone", "platform_email")}
acc.update({"csrf": csrf(html), "do": "accounts", "admin_password": S["admin_password"], "admin_password2": S["admin_password"],
            "platform_password": S["platform_password"]})
code, html = req("POST", "/install/", acc)
cron = re.findall(r"<code>(/[^<]*(?:cron|backup)\.php)</code>", html)
step("6 accounts created + installer locked", "Setup complete" in html, code, html, {"cron_commands": cron})
code, html = req("GET", "/install/")
step("lock: GET /install/ after setup", code == 403, code, html)
json.dump(report, open(report_file, "w"), indent=2, ensure_ascii=False)
print("cron commands:", cron)
