#!/usr/bin/env python3
"""Real-HTTP role and staff API checks against a live site, using ONLY the temporary verification firm (tools/verify_firm.php).

    python3 -I tests/http/role_api_check.py <base> <secrets.json> [out.json]

Admin: version/health, staff list, onboarding (shift wage, no-phone labour, duplicate phone → 409, same Idempotency-Key →
same employee), profile. Manager and Labour: every Admin operation must be 403. Prints statuses only (no secrets, no tokens).
"""
import json
import secrets
import subprocess
import sys

base, acc_file = sys.argv[1].rstrip("/"), sys.argv[2]
out_file = sys.argv[3] if len(sys.argv) > 3 else None
A = json.load(open(acc_file))
results, fails = [], 0


def api(method, path, body=None, tok=None, key=None):
    cmd = ["curl", "-sS", "--max-time", "60", "-X", method, "-H", "Content-Type: application/json", "-w", "\n%{http_code}"]
    if tok:
        cmd += ["-H", f"Authorization: Bearer {tok}"]
    if key:
        cmd += ["-H", f"Idempotency-Key: {key}"]
    if body is not None:
        cmd += ["--data-binary", "@-"]
    p = subprocess.run(cmd + [f"{base}/api/v1{path}"], input=json.dumps(body).encode() if body is not None else None, capture_output=True)
    txt, _, code = p.stdout.decode("utf-8", "replace").rpartition("\n")
    try:
        return int(code or 0), json.loads(txt)
    except ValueError:
        return int(code or 0), None


def check(name, ok, detail=""):
    global fails
    results.append({"check": name, "pass": bool(ok), "detail": detail})
    fails += 0 if ok else 1
    print(f"  {'PASS' if ok else 'FAIL'}  {name}" + (f"  ({detail})" if detail else ""), flush=True)


def login(k):
    c, d = api("POST", "/auth/login", {"phone": A[k]["phone"], "secret": A[k]["password"], "client": "web"})
    return c, ((d or {}).get("data") or {})


c, h = api("GET", "/health")
hd = (h or {}).get("data") or {}
check("health 200, db ok, no upgrade pending", c == 200 and hd.get("db") and not hd.get("upgrade_pending"), json.dumps({k: hd.get(k) for k in ("version", "schema", "db", "upgrade_pending") if k in hd}, ensure_ascii=False))
tok = {}
for k in ("admin", "manager", "labour"):
    c, d = login(k)
    tok[k] = d.get("token")
    check(f"{k} web login", c == 200 and tok[k] and (d.get("user") or {}).get("role") == k.upper(), f"HTTP {c}, role {(d.get('user') or {}).get('role')}")
if not tok.get("admin"):
    sys.exit(1)

c, sy = api("GET", "/admin/system", None, tok["admin"])
syd = (sy or {}).get("data") or {}
live = {k: syd.get(k) for k in ("app_version", "app_commit", "db_version", "schema_required", "pending", "problems")}
check("Admin: live version / schema reported by the server (no pending upgrade)", c == 200 and syd.get("app_version") and not syd.get("pending"), json.dumps(live))

u = secrets.token_hex(3)
ph = "6" + "".join(str(secrets.randbelow(10)) for _ in range(9))
body = {"name_hi": "एपीआई लेबर " + u, "phone": ph, "phone_type": "SMARTPHONE", "staff_type": "ELECTRICIAN", "rate_paise": 90000, "shift_rates": {"DAY": 90000, "NIGHT": 100000},
        "login": {"enabled": True, "role": "LABOUR", "secret": str(400000 + secrets.randbelow(500000))}}
c1, r1 = api("POST", "/staff/onboard", body, tok["admin"], "api-" + u)
c2, r2 = api("POST", "/staff/onboard", body, tok["admin"], "api-" + u)
w1, w2 = ((r1 or {}).get("data") or {}).get("worker") or {}, ((r2 or {}).get("data") or {}).get("worker") or {}
check("Admin: add Labour with phone + PIN login (onboard 200, code LB-…)", c1 == 200 and str(w1.get("code", "")).startswith("LB-"), f"HTTP {c1} {w1.get('code')}")
check("Admin: same Idempotency-Key (double click) → same employee, no duplicate", c2 == 200 and w1.get("id") and w1.get("id") == w2.get("id"))
c3, r3 = api("POST", "/staff/onboard", body, tok["admin"], "api-x" + u)
check("Admin: same phone again → 409 phone_in_use (duplicate prevented)", c3 == 409 and ((r3 or {}).get("error") or {}).get("code") == "phone_in_use", f"HTTP {c3} {((r3 or {}).get('error') or {}).get('code')}")
c4, r4 = api("POST", "/staff/onboard", {"name_hi": "बिना फोन " + u, "rate_paise": 70000}, tok["admin"], "api-np" + u)
w4 = ((r4 or {}).get("data") or {}).get("worker") or {}
check("Admin: no-phone Labour saved without login", c4 == 200 and w4.get("id") and not ((r4 or {}).get("data") or {}).get("user"), f"HTTP {c4} {w4.get('code')}")
if w1.get("id"):
    c5, r5 = api("GET", f"/staff/workers/{w1['id']}", None, tok["admin"])
    prof = (r5 or {}).get("data") or {}
    check("Admin: profile opens (rate / login visible)", c5 == 200 and json.dumps(prof).find("90000") >= 0, f"HTTP {c5}")
c6, r6 = api("GET", "/staff", None, tok["admin"])
names = json.dumps((r6 or {}).get("data") or {}, ensure_ascii=False)
check("Admin: directory lists the new profiles", c6 == 200 and ("एपीआई लेबर " + u) in names and ("बिना फोन " + u) in names)

admin_ops = [("POST", "/staff/onboard", {"name_hi": "x", "login": {"enabled": True, "role": "ADMIN", "secret": "Admin12345x"}}),
             ("POST", "/staff", {"role": "ADMIN", "name": "x", "phone": ph, "password": "Admin12345x"}),
             ("POST", "/workers", {"name_hi": "x"}), ("POST", "/admin/settings", {"day_shift_start": "07:00"}),
             ("GET", "/payroll/preview", None), ("GET", "/finance/cashbook", None)]
if w1.get("id"):
    admin_ops += [("POST", f"/staff/workers/{w1['id']}/status", {"status": "INACTIVE"}), ("POST", f"/workers/{w1['id']}/rate", {"rate_paise": 1, "effective_from": "2026-11-01"})]
for role in ("manager", "labour"):
    if not tok.get(role):
        continue
    st = {}
    for m, p, b in admin_ops:
        st[f"{m} " + "/".join("{id}" if len(x) > 30 else x for x in p.split("/"))] = api(m, p, b, tok[role], "deny-" + secrets.token_hex(4))[0]
    check(f"{role.capitalize()}: every Admin operation refused (403)", all(v == 403 for v in st.values()), json.dumps(st))
if w1.get("id"):
    c7, r7 = api("GET", f"/staff/workers/{w1['id']}", None, tok["admin"])
    check("employee unchanged after denied Manager/Labour attempts (still ACTIVE)", c7 == 200 and '"ACTIVE"' in json.dumps((r7 or {}).get("data") or {}))

print(f"\n{len(results)} checks, {fails} fail")
if out_file:
    json.dump({"base": base, "checks": results, "fail": fails}, open(out_file, "w"), indent=1, ensure_ascii=False)
sys.exit(1 if fails else 0)
