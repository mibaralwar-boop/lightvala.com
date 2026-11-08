#!/usr/bin/env python3
"""Static source inventory; runtime permission evidence is emitted by PermissionMatrixTest.

This does not claim arbitrary source regexes prove authorization or table access.
"""
import csv
import hashlib
import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'docs/audit'
OUT.mkdir(parents=True, exist_ok=True)
paths = sorted(p for p in ROOT.rglob('*') if p.is_file() and '.git' not in p.parts and not any(x in p.parts for x in ['node_modules', '__pycache__']))
inventory = []
for p in paths:
    rel = p.relative_to(ROOT).as_posix()
    if rel.startswith('docs/audit/SOURCE_INVENTORY') or rel.startswith('docs/audit/ROUTE_'): continue
    text = p.read_text(errors='replace') if p.suffix in ('.php', '.dart', '.js', '.json', '.sql', '.md', '.yml', '.html', '.css') else ''
    inventory.append(dict(path=rel, bytes=p.stat().st_size, sha256=hashlib.sha256(p.read_bytes()).hexdigest(), classes=re.findall(r'\bclass\s+(\w+)', text), functions=re.findall(r'\bfunction\s+(\w+)\s*\(', text)))
(OUT / 'SOURCE_INVENTORY.json').write_text(json.dumps(dict(method='Static file metadata and declaration extraction; not runtime verification', files=inventory), indent=2))

app = (ROOT / 'public_html/app/src/App.php').read_text()
matches = list(re.finditer(r"\$r->(get|post)\('([^']+)'", app))
rows = []
for i, m in enumerate(matches):
    snippet = app[m.start():matches[i+1].start() if i+1<len(matches) else app.index('return self::$router', m.start())]
    calls = re.findall(r'\b([A-Z]\w*)::(\w+)\(', snippet)
    modules = sorted({c for c, _ in calls if (ROOT / f'public_html/app/src/Modules/{c}.php').exists()})
    sources = ''.join((ROOT / f'public_html/app/src/Modules/{c}.php').read_text() for c in modules)
    # Module-level tables are deliberately over-approximated, not claimed per-handler accesses.
    tables = sorted(set(re.findall(r'\b(?:FROM|JOIN|INTO|UPDATE)\s+([a-z][a-z_]+)', sources, re.I)))
    methods = sorted(set(re.findall(r'Perm::(\w+)\(', sources)))
    test_prefix = m[2].split('{')[0].rstrip('/')
    tests = sorted(p.name for p in (ROOT/'tests').glob('*Test.php') if test_prefix in p.read_text())
    wrapper = 'platform session' if '$plat(' in snippet else 'firm session' if '$auth(' in snippet or '$idem(' in snippet or 'AuthService::guard' in snippet else 'public or custom guard: inspect'
    rows.append(dict(route=m[1].upper()+' '+m[2], source_line=app[:m.start()].count('\n')+1, guard=wrapper, handler_calls=calls, modules=modules, module_permission_methods=methods, module_tables_overapproximation=tables, test_candidates=tests, evidence_state='STATIC; see route-role-runtime.json from CI for empirical access matrix'))
(OUT/'ROUTE_SOURCE_MATRIX.json').write_text(json.dumps(rows, indent=2))
with (OUT/'ROUTE_SOURCE_MATRIX.csv').open('w', newline='') as f:
    w=csv.writer(f);w.writerow(['route','line','guard','modules','permission_methods_module_level','tables_module_level','test_candidates','evidence_state'])
    for r in rows:w.writerow([r['route'],r['source_line'],r['guard'],';'.join(r['modules']),';'.join(r['module_permission_methods']),';'.join(r['module_tables_overapproximation']),';'.join(r['test_candidates']),r['evidence_state']])
print(json.dumps(dict(files=len(inventory), routes=len(rows))))
