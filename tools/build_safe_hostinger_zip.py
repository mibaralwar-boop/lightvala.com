#!/usr/bin/env python3
"""Build the code-only Hostinger File Manager deploy ZIP from a CLEAN git commit (allowlist, deterministic).

    python3 -I tools/build_safe_hostinger_zip.py --version v0.7.0 --out dist [--ref HEAD] [--compare-snapshot DIR]

* The ZIP root is the CONTENT of public_html/ (extract it directly INTO domains/lightvala.com/public_html/).
* Only allowlisted code paths are packaged. Never: app/config/* secrets, installed.lock, setup token, .env, .git,
  .user.ini (host-managed), app/docs, runtime storage (backups/logs/media/releases/locks), tests, mobile, staging copies,
  keystores, SQL dumps, nested ZIPs. Storage folders get ONLY their protective .htaccess/index.html placeholders, which
  never replace runtime data (extraction does not delete anything).
* Writes app/release.json (version, commit, schema) and cache-safe asset URLs in index.html (same as build_release.sh).
* Outputs: LIGHTVALA_PRODUCTION_DEPLOY_ONLY_<version>.zip, RELEASE_MANIFEST.json (sha256 per file),
  LIGHTVALA_DEPLOY_SHA256SUMS.txt and, with --compare-snapshot, CHANGED_FILES.csv against the live code snapshot.
"""
import argparse, csv, hashlib, io, json, os, re, subprocess, sys, tarfile, zipfile

FIXED_TS = (2026, 11, 8, 0, 0, 0)
ALLOW = [
    r'^\.htaccess$', r'^index\.html$', r'^app\.js$', r'^app\.css$', r'^i18n/(hi|en)\.json$',
    r'^api/(\.htaccess|index\.php)$',
    r'^app/(\.htaccess|index\.html|release\.json)$',
    r'^app/src/.+\.(php|html)$', r'^app/src/(.+/)?\.htaccess$',
    r'^app/migrations/(\.htaccess|index\.html|\d{3}_[a-z0-9_]+(\.down)?\.(sql|php))$',
    r'^app/migrations/optional/(\.htaccess|index\.html|[0-9a-z_]+\.sql)$',
    r'^app/bin/(\.htaccess|index\.html|[a-z_]+\.php)$',
    r'^app/config/(\.htaccess|index\.html)$',
    r'^app/storage/(\.htaccess|index\.html)$', r'^app/storage/(backups|logs|media|releases)/(\.htaccess|index\.html)$',
    r'^install/(\.htaccess|index\.php)$',
]
DENY = [r'(^|/)\.env', r'(^|/)\.git', r'\.user\.ini$', r'^app/docs/', r'^app/config/(?!\.htaccess$|index\.html$)', r'installed\.lock',
        r'setup_token', r'initial_credentials', r'staging', r'default\.php$', r'\.(enc|jks|keystore|p12|pem|key|sql\.gz|ndjson(\.gz)?|zip|apk|aab|bak|log)$',
        r'(^|/)(tests?|mobile|node_modules|\.github)/', r'key\.properties$']
SECRET_PATTERNS = [rb'-----BEGIN [A-Z ]*PRIVATE KEY-----', rb'(?i)hostinger_api_token\s*[:=]\s*["\'][A-Za-z0-9]{20,}',
                   rb'(?i)APP_KEY\'?\s*=>\s*\'[0-9a-f]{32,}\'', rb'(?i)DB_PASS\'?\s*=>\s*\'[^\']{4,}\'', rb'staging\.lightvala\.com']


def sh(*a, cwd=None):
    return subprocess.run(a, cwd=cwd, check=True, capture_output=True).stdout


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--version', required=True); ap.add_argument('--out', required=True); ap.add_argument('--ref', default='HEAD')
    ap.add_argument('--compare-snapshot', default=None, help='directory of the CURRENT live public_html code snapshot (read only)')
    a = ap.parse_args()
    if not re.fullmatch(r'v\d+\.\d+\.\d+([-.][0-9A-Za-z.]+)?', a.version): sys.exit('bad --version')
    root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    if sh('git', 'status', '--porcelain', '--', 'public_html', cwd=root).strip() and a.ref == 'HEAD':
        sys.exit('REFUSED: public_html has uncommitted changes; commit first so the package equals a reviewable commit')
    commit = sh('git', 'rev-parse', a.ref + '^{commit}', cwd=root).decode().strip()
    tar = tarfile.open(fileobj=io.BytesIO(sh('git', 'archive', '--format=tar', commit, 'public_html', cwd=root)))
    files = {}
    for m in tar.getmembers():
        if not m.isfile():
            if m.issym() or m.islnk(): sys.exit(f'REFUSED: link in source {m.name}')
            continue
        rel = m.name[len('public_html/'):]
        files[rel] = tar.extractfile(m).read()
    app_php = files['app/src/App.php'].decode()
    schema = re.search(r"SCHEMA_REQUIRED = '([0-9a-z_]+)'", app_php).group(1)
    newest = sorted(f for f in files if re.fullmatch(r'app/migrations/\d{3}_[a-z0-9_]+\.(sql|php)', f))[-1]
    if not newest.split('/')[-1].startswith(schema): sys.exit(f'REFUSED: SCHEMA_REQUIRED {schema} != newest migration {newest}')
    cdate = sh('git', 'show', '-s', '--format=%cI', commit, cwd=root).decode().strip()
    files['app/release.json'] = (json.dumps({'version': a.version, 'commit': commit, 'built_at': cdate, 'schema_required': schema}, separators=(',', ':')) + '\n').encode()
    jsv = hashlib.sha256(files['app.js']).hexdigest()[:12]; cssv = hashlib.sha256(files['app.css']).hexdigest()[:12]
    idx = files['index.html'].decode()
    idx2 = idx.replace('src="/app.js"', f'src="/app.js?v={jsv}"').replace('href="/app.css"', f'href="/app.css?v={cssv}"')
    if f'app.js?v={jsv}' not in idx2 or f'app.css?v={cssv}' not in idx2: sys.exit('REFUSED: asset versioning failed')
    files['index.html'] = idx2.encode()

    picked, skipped = {}, []
    for rel, data in sorted(files.items()):
        if any(re.search(p, rel) for p in DENY) or not any(re.fullmatch(p, rel) for p in ALLOW):
            skipped.append(rel); continue
        for pat in SECRET_PATTERNS:
            if re.search(pat, data): sys.exit(f'REFUSED: secret-like or staging content in {rel}: {pat!r}')
        picked[rel] = data
    for need in ['index.html', 'app.js', 'api/index.php', 'app/src/App.php', 'app/release.json', '.htaccess', 'app/.htaccess', 'app/config/.htaccess', 'app/storage/.htaccess']:
        if need not in picked: sys.exit(f'REFUSED: required file missing {need}')

    os.makedirs(a.out, exist_ok=True)
    name = f'LIGHTVALA_PRODUCTION_DEPLOY_ONLY_{a.version}.zip'
    zpath = os.path.join(a.out, name)
    with zipfile.ZipFile(zpath, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as z:
        dirs = sorted({'/'.join(r.split('/')[:i]) + '/' for r in picked for i in range(1, r.count('/') + 1)})
        for d in dirs:
            zi = zipfile.ZipInfo(d, FIXED_TS); zi.external_attr = (0o40755 << 16) | 0x10; z.writestr(zi, b'')
        for rel in sorted(picked):
            zi = zipfile.ZipInfo(rel, FIXED_TS); zi.external_attr = 0o100644 << 16; zi.compress_type = zipfile.ZIP_DEFLATED
            z.writestr(zi, picked[rel])
    zsha = hashlib.sha256(open(zpath, 'rb').read()).hexdigest()
    manifest = {'package': name, 'version': a.version, 'source_commit': commit, 'schema_required': schema, 'newest_migration': newest,
                'extract_into': 'domains/lightvala.com/public_html/', 'zip_root_is': 'contents of public_html (no nested public_html/ folder)',
                'file_count': len(picked), 'zip_sha256': zsha,
                'files': {r: {'sha256': hashlib.sha256(d).hexdigest(), 'bytes': len(d)} for r, d in sorted(picked.items())},
                'excluded_from_source': skipped}
    json.dump(manifest, open(os.path.join(a.out, 'RELEASE_MANIFEST.json'), 'w'), indent=1, sort_keys=False)
    with open(os.path.join(a.out, 'LIGHTVALA_DEPLOY_SHA256SUMS.txt'), 'w') as f:
        f.write(f'{zsha}  {name}\n')
        f.write(f'# version={a.version}\n# source_commit={commit}\n# schema_required={schema} (no database change versus v0.6.0)\n')
        f.write(f'# files={len(picked)}\n# extract_into=domains/lightvala.com/public_html/  (ZIP root = contents of public_html)\n')
        f.write(f'# manifest_sha256={hashlib.sha256(open(os.path.join(a.out, "RELEASE_MANIFEST.json"), "rb").read()).hexdigest()}  RELEASE_MANIFEST.json\n')
    if a.compare_snapshot:
        rows = []
        snap = a.compare_snapshot
        live = {}
        for dp, dn, fn in os.walk(snap):
            dn[:] = [d for d in dn if d not in ('.git', 'staging-lightvala')]  # allow/deny lists below filter the rest
            for n in fn:
                rel = os.path.relpath(os.path.join(dp, n), snap).replace(os.sep, '/')
                if any(re.fullmatch(p, rel) for p in ALLOW) and not any(re.search(p, rel) for p in DENY):
                    live[rel] = hashlib.sha256(open(os.path.join(dp, n), 'rb').read()).hexdigest()
        for rel in sorted(set(live) | set(picked)):
            new = hashlib.sha256(picked[rel]).hexdigest() if rel in picked else None
            st = 'ADDED' if rel not in live else ('UNCHANGED' if live[rel] == new else 'MODIFIED') if new else 'ONLY_ON_SERVER_KEPT'
            rows.append([rel, st, live.get(rel, ''), new or ''])
        with open(os.path.join(a.out, 'CHANGED_FILES.csv'), 'w', newline='') as f:
            w = csv.writer(f); w.writerow(['path', 'status_vs_live_v0.6.0', 'live_sha256', 'package_sha256']); w.writerows(rows)
        print('changed vs live:', {s: sum(1 for r in rows if r[1] == s) for s in ('ADDED', 'MODIFIED', 'UNCHANGED', 'ONLY_ON_SERVER_KEPT')})
    print(f'{zsha}  {zpath}\nfiles={len(picked)} commit={commit} schema={schema}')


if __name__ == '__main__':
    main()
