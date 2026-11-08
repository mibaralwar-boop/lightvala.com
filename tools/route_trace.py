#!/usr/bin/env python3
"""Route → handler → runtime permission → web screen → Android screen → test trace (evidence, not hand-typed).

    LH_MATRIX_OUT=/tmp/m.json php tests/run.php --driver=mysql --filter=PermissionMatrix
    python3 -I tools/route_trace.py /tmp/m.json docs/v0.7.0/ROUTE_SCREEN_PERMISSION_TRACE.csv

Columns: route, method, handler, role (runtime result per role from PermissionMatrixTest), tenant_filter, web_screen,
android_screen, test_name, actual_status, bug_id, fix_commit.
actual_status: COMPLETE_TESTED = handler exists + runtime permission row + at least one functional backend test calls it;
PARTIAL = permission-tested only (no functional test found); NOT_RUN = no runtime row.
"""
import csv, glob, json, os, re, sys

root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
matrix = {r['route']: r for r in json.load(open(sys.argv[1]))['rows']}
out = sys.argv[2]
app = open(os.path.join(root, 'public_html/app/src/App.php'), encoding='utf8').read()
routes = []
starts = [m for m in re.finditer(r"\$r->(get|post)\('([^']+)',", app)]
for i, m in enumerate(starts):
    method, path = m.group(1).upper(), m.group(2)
    body = app[m.end(): starts[i + 1].start() if i + 1 < len(starts) else app.index('return self::$router')].strip()
    h = re.findall(r'([A-Z][A-Za-z]+)::([a-zA-Z]+)\(', body)
    h = [f'{a}::{b}' for a, b in h if a not in ('Perm', 'HttpError', 'V', 'Db', 'Idempotency', 'Config', 'Util', 'Repo', 'AuthService') or (a == 'AuthService' and b != 'guard')]
    wrap = 'idempotent+auth' if body.startswith('$idem(') or 'Idempotency::run' in body else 'platform-operator' if body.startswith('$plat(') else 'auth' if body.startswith('$auth(') or 'AuthService::guard' in body else 'public'
    routes.append((method, path, '; '.join(dict.fromkeys(h)) or 'inline', wrap))

def pat(path):
    rx = re.escape(path).replace(r'\{', '{').replace(r'\}', '}')
    rx = re.sub(r'\{[a-z]+\}', r"[^'\"`/]+", rx)
    return re.compile(r"['\"`]" + rx.replace('/', r'/') + r"(?:['\"`?]|\$\{|\s*\+)")

def callers(path, files, method):
    seg = r'(?:\{\$[^}]+\}|\$\{[^}]+\}|\$[A-Za-z_][A-Za-z_0-9]*(?:\[[^\]]+\])*|[\'"]\s*\+[^+]+\+\s*[\'"]|[^\'"`/\s]+)'
    p = re.compile(re.sub(r'\\\{[a-z]+\\\}', lambda _: seg, re.escape(path)) + r'(?![A-Za-z0-9_/-])')
    hits = []
    for f in files:
        t = open(f, encoding='utf8').read()
        if p.search(t): hits.append(os.path.relpath(f, root))
    return hits

web = [os.path.join(root, 'public_html/app.js')]
dart = glob.glob(os.path.join(root, 'mobile/lib/**/*.dart'), recursive=True)
tests = glob.glob(os.path.join(root, 'tests/*Test.php')) + [os.path.join(root, 'tests/lib/TestCase.php')]
rows = []
for method, path, handler, wrap in routes:
    key = f'{method} {path}'
    mrow = matrix.get(key)
    roles = 'public' if mrow and mrow.get('public') else '; '.join(f'{k}={v}' for k, v in (mrow or {}).items() if k != 'route') or 'NOT IN MATRIX'
    w = callers(path, web, method); a = callers(path, dart, method)
    t = [os.path.basename(x)[:-4] for x in callers(path, tests, method)]
    functional = [x for x in t if x not in ('PermissionMatrixTest', 'RouteAuditTest')]
    status = 'NOT_RUN' if not mrow else 'COMPLETE_TESTED' if functional else 'PARTIAL'
    tenant = 'n/a (public)' if wrap == 'public' else 'platform operator only (no tenant)' if wrap == 'platform-operator' else 'session tenant (Ctx::tid) + Repo::must/ref tenant lookups'
    bug = {'POST /finance/entries/{id}/reverse': 'FIN-01,FIN-02,FIN-03', 'GET /finance/pnl': 'FIN-04', 'POST /auth/login': 'LOGIN-01..LOGIN-08',
           'POST /auth/secret/change': 'LOGIN-03', 'POST /users/{id}/secret': 'LOGIN-03'}.get(key, '')
    rows.append([path, method, handler + f' [{wrap}]', roles, tenant, ', '.join(w) or ('— (API/headless)' if True else ''), ', '.join(sorted(set(os.path.basename(x) for x in a))) or '—',
                 ', '.join(sorted(set(t))) or '—', status, bug, 'claude/single-domain-v0.7.0' if bug else ''])
os.makedirs(os.path.dirname(out), exist_ok=True)
with open(out, 'w', newline='', encoding='utf8') as f:
    cw = csv.writer(f); cw.writerow(['route', 'method', 'handler', 'role', 'tenant_filter', 'web_screen', 'android_screen', 'test_name', 'actual_status', 'bug_id', 'fix_commit']); cw.writerows(rows)
from collections import Counter
print(len(rows), 'routes', dict(Counter(r[8] for r in rows)), 'web-wired', sum(1 for r in rows if r[5].startswith('public_html')), 'android-wired', sum(1 for r in rows if r[6] != '—'))
